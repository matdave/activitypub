<?php

namespace MatDave\ActivityPub\Api;

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\HttpFactory;
use MatDave\ActivityPub\Api\Exceptions\RestfulException;
use MatDave\ActivityPub\Model\Activity;
use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Model\Follower;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Utils\ActivityBuilder;
use MatDave\ActivityPub\Utils\Audience;
use MatDave\ActivityPub\Utils\Signatures\MessageVerifier;
use MODX\Revolution\modX;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The access control of the ActivityPub content endpoints.
 *
 * The audience of a post is a per-resource history, not a per-row fact: a
 * save appends an Update row, so the request may fetch an old public Create
 * row of a post that has since turned followers-only. effectiveAudience()
 * therefore resolves the newest Create/Update/Delete row of the
 * (resource, actor) pair, and only that row decides. On any ambiguity the
 * audience is public: the gate must never hide genuinely public data.
 *
 * This class lives in the API layer, not Utils: it consumes a PSR-7
 * request, fetches remote keys and returns HTTP decisions and headers.
 * Utils holds the renderers; this holds the request policy.
 */
final class AccessControl
{
    /** The request is allowed to continue. */
    public const ALLOW = 'allow';

    /** Unsigned or unverifiable: answer 401 with a challenge. */
    public const DENY_UNAUTHORIZED = 'deny401';

    /** Signed and verified, but not entitled: answer 404, hiding existence. */
    public const DENY_NOT_FOUND = 'deny404';

    /** The key-fetch rate cap stopped the verification: answer 401 with Retry-After. */
    public const DENY_THROTTLED = 'deny401-throttled';

    /** The challenge remote servers can answer with an HTTP signature. */
    public const CHALLENGE = 'Signature realm="ActivityPub",headers="(request-target) host date",algorithm="rsa-sha256"';

    /** Cache headers of every denied response. */
    private const DENY_CACHE = [
        'Cache-Control' => 'private, no-store, must-revalidate',
        'Pragma' => 'no-cache',
    ];

    private modX $modx;
    private ?ClientInterface $client;
    private ?RequestFactoryInterface $requestFactory;
    private ?MessageVerifier $verifier = null;
    private ?ActivityBuilder $builder = null;
    private ?Audience $audience = null;

    /** verified actor URI (or null) memoized per request object; WeakMap avoids spl_object_id reuse */
    private \WeakMap $verified;

    public function __construct(modX $modx, ?ClientInterface $client = null, ?RequestFactoryInterface $requestFactory = null)
    {
        $this->modx = $modx;
        $this->client = $client;
        $this->requestFactory = $requestFactory;
        $this->verified = new \WeakMap();
    }

    /**
     * The effective audience of the post an activity row belongs to:
     * public, unlisted or followers, from the newest Create/Update/Delete
     * row of the (resource, actor) pair. A Delete is not restricted (a
     * tombstone carries no content) and a missing history falls back to the
     * resource's stored audience, then to public.
     */
    public function effectiveAudience(Activity $row): string
    {
        return $this->audience()->effectiveAudience($row);
    }

    /**
     * The audience carried by one row's addressing, without a history
     * lookup. The public flag is the reliable marker: a followers-only row
     * carries public=0 even on a placeholder base, where to is empty.
     */
    public function audienceOfRow(Activity $row): string
    {
        return $this->audience()->audienceOfRow($row);
    }

    /** Is the post's effective audience followers-only? */
    public function isAudienceRestricted(Activity $row): bool
    {
        return $this->effectiveAudience($row) === Service::AUDIENCE_FOLLOWERS;
    }

    /** Does this deployment require signed requests for content endpoints? */
    public function requiresSignedRequests(): bool
    {
        return filter_var(
            $this->modx->getOption('activitypub.require_signed_requests', null, false),
            FILTER_VALIDATE_BOOLEAN,
        );
    }

    /** Is the post restricted for this deployment (followers-only or secure mode)? */
    public function isRestricted(Activity $row): bool
    {
        return $this->requiresSignedRequests() || $this->isAudienceRestricted($row);
    }

    /**
     * Decide a content request. $row is null for collections that are not
     * about one post (followers, liked); then only secure mode can gate it.
     */
    public function authorize(ServerRequestInterface $request, ?Activity $row, ?Actor $owner): string
    {
        $audienceRestricted = $row !== null && $this->isAudienceRestricted($row);
        $secure = $this->requiresSignedRequests();
        if (!$audienceRestricted && !$secure) {
            return self::ALLOW;
        }
        if ($this->isManager()) {
            return self::ALLOW;
        }
        $keyId = $this->signedKeyId($request);
        if ($keyId === null) {
            return self::DENY_UNAUTHORIZED;
        }
        if ($audienceRestricted && !$this->claimIsEntitled($row, $owner, $keyId)) {
            // gates whether we spend work verifying, never whether access is
            // granted: an entitled-looking spoof still fails verification below
            return self::DENY_NOT_FOUND;
        }
        // secure mode has no small entitlement set to pre-screen against, so
        // only the fetch caps bound it
        $actorUri = $this->verifiedActor($request, $owner);
        if ($actorUri === null) {
            return $this->verifier()->rateLimited() ? self::DENY_THROTTLED : self::DENY_UNAUTHORIZED;
        }
        if (!$audienceRestricted) {
            // secure mode was the only reason to sign: any verified actor is enough
            return self::ALLOW;
        }
        if ($owner !== null && $this->sameUri($actorUri, $this->ownerUri($owner))) {
            return self::ALLOW;
        }
        if ($owner !== null && $this->isApprovedFollower($owner, $actorUri)) {
            return self::ALLOW;
        }
        if ($row !== null && $this->isAddressed($row, $owner, $actorUri)) {
            return self::ALLOW;
        }
        return self::DENY_NOT_FOUND;
    }

    /**
     * Can this requester see followers-only posts in a listing? True only
     * in secure mode, for a local manager or a verified actor.
     */
    public function canSeeRestricted(ServerRequestInterface $request, ?Actor $owner): bool
    {
        if (!$this->requiresSignedRequests()) {
            return false;
        }
        return $this->isManager() || $this->verifiedActor($request, $owner) !== null;
    }

    /** The REST error for a decision, carrying the no-store headers and the 401 challenge. */
    public function exception(string $decision): RestfulException
    {
        $headers = self::DENY_CACHE + ['Expires' => gmdate('D, d M Y H:i:s \G\M\T', time() - 3600)];
        if ($decision === self::DENY_NOT_FOUND) {
            return RestfulException::notFound([], $headers);
        }
        $headers['WWW-Authenticate'] = self::CHALLENGE;
        if ($decision === self::DENY_THROTTLED) {
            $headers['Retry-After'] = (string)max(1, 60 - (time() % 60));
        }
        return RestfulException::unauthorized([], $headers);
    }

    /** Force the private cache headers onto an allowed restricted response. */
    public function privateResponse(ResponseInterface $response): ResponseInterface
    {
        return $response
            ->withHeader('Cache-Control', 'private, no-store, must-revalidate')
            ->withHeader('Expires', gmdate('D, d M Y H:i:s \G\M\T', time() - 3600))
            ->withHeader('Pragma', 'no-cache');
    }

    /**
     * Decide an inbox GET. Upstream unchecked installs keep the anonymous
     * listing. In secure mode a personal inbox is the actor's own delivery
     * log, so only its owner or a manager may read it; the shared inbox is
     * a public collection once its rows are filtered, so any verified actor
     * may.
     */
    public function authorizeInbox(ServerRequestInterface $request, ?Actor $owner): string
    {
        if ($this->isManager()) {
            return self::ALLOW;
        }
        if (!$this->requiresSignedRequests()) {
            return self::ALLOW;
        }
        $actorUri = $this->verifiedActor($request, $owner);
        if ($actorUri === null) {
            return $this->verifier()->rateLimited() ? self::DENY_THROTTLED : self::DENY_UNAUTHORIZED;
        }
        if ($owner === null) {
            return self::ALLOW;
        }
        return $this->sameUri($actorUri, $this->ownerUri($owner)) ? self::ALLOW : self::DENY_NOT_FOUND;
    }

    /** The local manager check: an authenticated MODX manager user. */
    public function isManager(): bool
    {
        try {
            $user = $this->modx->user;
            return $user !== null && $user->isAuthenticated('mgr');
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * The keyId of a signature that carries the mandatory headers: signature,
     * Date, and a signed-header list covering (request-target) and date.
     * Null means "unsigned or unverifiable", which the caller answers with 401.
     */
    private function signedKeyId(ServerRequestInterface $request): ?string
    {
        if (!$request->hasHeader('signature') || !$request->hasHeader('date')) {
            return null;
        }
        $keyId = $this->verifier()->getKeyId($request);
        if ($keyId === '') {
            return null;
        }
        $signed = $this->verifier()->signedHeaders($request);
        if (!in_array('(request-target)', $signed, true) || !in_array('date', $signed, true)) {
            return null;
        }
        return $keyId;
    }

    /**
     * Is the actor a keyId claims one of the followers-only entitled actors?
     * The claim is the keyId with the fragment stripped. This is a work gate
     * only: the fetched key's owner and the signature are still verified.
     */
    private function claimIsEntitled(?Activity $row, ?Actor $owner, string $keyId): bool
    {
        $claim = explode('#', $keyId)[0];
        if ($claim === '') {
            return false;
        }
        if ($owner !== null && $this->sameUri($claim, $this->ownerUri($owner))) {
            return true;
        }
        if ($owner !== null && $this->isApprovedFollower($owner, $claim)) {
            return true;
        }
        return $row !== null && $this->isAddressed($row, $owner, $claim);
    }

    /**
     * Verify the request's HTTP signature and return the actor that owns
     * the key, or null. The Date header and a signature over
     * (request-target) and date are mandatory; a signed request without
     * them cannot be replayed safely.
     */
    private function verifiedActor(ServerRequestInterface $request, ?Actor $owner): ?string
    {
        if ($this->verified->offsetExists($request)) {
            return $this->verified[$request];
        }

        $verifier = $this->verifier();
        $keyId = $this->signedKeyId($request);
        if ($keyId === null) {
            return $this->verified[$request] = null;
        }
        $keyDoc = $verifier->fetchKey(
            $this->requestFactory(),
            $this->client(),
            $keyId,
            $this->signingCredentials($owner),
        );
        if ($keyDoc === null || !$verifier->verify($request, $keyDoc['pem'])) {
            return $this->verified[$request] = null;
        }
        $actorUri = $keyDoc['owner'] ?? null;
        if (!is_string($actorUri) || $actorUri === '' || !$this->sameOrigin($keyId, $actorUri)) {
            // a key document may claim any owner; only its own origin may vouch for it
            return $this->verified[$request] = null;
        }
        return $this->verified[$request] = $actorUri;
    }

    private function isApprovedFollower(Actor $owner, string $actorUri): bool
    {
        return $this->modx->getCount(Follower::class, [
            'actor' => (int)$owner->get('id'),
            'user' => $actorUri,
            'approved' => 1,
        ]) > 0;
    }

    /**
     * Is the verified actor in the rendered document's to/cc? Mentions are
     * merged into the cc at render time, so the stored column alone would
     * miss a mentioned actor of a followers-only post.
     */
    private function isAddressed(Activity $row, ?Actor $owner, string $actorUri): bool
    {
        if ($owner === null) {
            return false;
        }
        $document = $this->builder()->buildActivity($row, $this->ownerUri($owner));
        foreach (['to', 'cc'] as $field) {
            foreach ((array)($document[$field] ?? []) as $target) {
                if (is_string($target) && $this->sameUri($target, $actorUri)) {
                    return true;
                }
            }
        }
        return false;
    }

    private function ownerUri(Actor $actor): string
    {
        return Service::ownerUriFor($this->modx, (string)$actor->get('username'));
    }

    private function sameUri(string $a, string $b): bool
    {
        return rtrim($a, '/') === rtrim($b, '/');
    }

    /** Scheme, host and port of two URIs match (the keyId origin and its claimed owner). */
    private function sameOrigin(string $a, string $b): bool
    {
        $left = parse_url(explode('#', $a)[0]);
        $right = parse_url(explode('#', $b)[0]);
        if (!is_array($left) || !is_array($right)) {
            return false;
        }
        return strtolower((string)($left['scheme'] ?? '')) === strtolower((string)($right['scheme'] ?? ''))
            && strtolower((string)($left['host'] ?? '')) === strtolower((string)($right['host'] ?? ''))
            && (int)($left['port'] ?? 0) === (int)($right['port'] ?? 0);
    }

    /**
     * The credentials that sign the key fetch: the owning local actor's key,
     * exactly like Delivery::signingCredentials(). A broken or absent key
     * makes the fetch unsigned, never fatal.
     *
     * @return array{keyId: string, privateKey: string}|null
     */
    private function signingCredentials(?Actor $actor): ?array
    {
        if ($actor === null) {
            return null;
        }
        try {
            $actor->getPublicKey();
        } catch (\Throwable $e) {
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub: unable to ensure the keypair for actor ' . $actor->get('username') . ', key fetch stays unsigned: ' . $e->getMessage());
            return null;
        }
        $privateKey = (string)$actor->get('privatekey');
        if ($privateKey === '') {
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub: actor ' . $actor->get('username') . ' has no private key, key fetch stays unsigned.');
            return null;
        }
        return [
            'keyId' => $this->ownerUri($actor) . '#main-key',
            'privateKey' => $privateKey,
        ];
    }

    private function verifier(): MessageVerifier
    {
        return $this->verifier ??= new MessageVerifier($this->modx);
    }

    private function builder(): ActivityBuilder
    {
        return $this->builder ??= new ActivityBuilder($this->modx);
    }

    private function audience(): Audience
    {
        return $this->audience ??= new Audience($this->modx);
    }

    private function client(): ClientInterface
    {
        return $this->client ??= new Client(['timeout' => 10]);
    }

    private function requestFactory(): RequestFactoryInterface
    {
        if ($this->requestFactory !== null) {
            return $this->requestFactory;
        }
        $factory = $this->modx->services?->get(RequestFactoryInterface::class);
        return $this->requestFactory = $factory instanceof RequestFactoryInterface ? $factory : new HttpFactory();
    }
}

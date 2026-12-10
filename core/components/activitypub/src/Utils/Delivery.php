<?php

namespace MatDave\ActivityPub\Utils;

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Request;
use MatDave\ActivityPub\Model\Activity;
use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Model\Follower;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Utils\Signatures\MessageSigner;
use MODX\Revolution\modX;
use Throwable;
use xPDO\xPDO;

/**
 * Signs and POSTs activities to the inboxes of a saved activity's audience,
 * and fetches remote actor documents for delivery and inbox handling.
 */
class Delivery
{
    /** Whole-batch time budget in seconds before remaining inboxes are skipped */
    private const DEFAULT_BUDGET = 5.0;

    /** Per-request timeout in seconds for the lazily created Guzzle client */
    private const DEFAULT_TIMEOUT = 10;

    /** Seconds a fetched remote actor document stays in the MODX cache */
    private const ACTOR_CACHE_TTL = 300;

    /** MODX cache provider namespace shared with MessageVerifier */
    private const CACHE_PROVIDER = 'activitypub';

    private modX $modx;
    private ?Client $client;
    private array $config;
    private ?ActivityBuilder $builder = null;
    private ?Blocklist $blocklist = null;

    /** signingCredentials() results, memoized per actor id (one request) */
    private array $credentials = [];

    public function __construct(modX $modx, ?Client $client = null, array $config = [])
    {
        $this->modx = $modx;
        $this->client = $client;
        $this->config = $config;
    }

    /**
     * Deliver a saved activity to the inboxes of its audience.
     *
     * $activityDoc overrides the JSON-LD built from the row; $recipients
     * overrides the audience taken from the document's to/cc.
     *
     * @return array [inboxUrl => ['ok' => bool, 'status' => int|null, 'error' => string|null]]
     */
    public function deliver(Activity $activity, Actor $actor, ?array $activityDoc = null, ?array $recipients = null): array
    {
        $owner = $this->ownerUri($actor);
        $doc = $activityDoc ?? $this->getBuilder()->buildActivity($activity, $owner);

        $privateKey = $this->resolvePrivateKey($actor);
        if ($privateKey === null) {
            // nothing can be signed or sent; one failure entry for the whole delivery
            return [$owner => ['ok' => false, 'status' => null, 'error' => 'actor private key unavailable']];
        }

        $audiences = $recipients ?? array_merge(
            array_values((array)($doc['to'] ?? [])),
            array_values((array)($doc['cc'] ?? [])),
        );
        $inboxes = $this->resolveInboxes($actor, $owner, $audiences);
        if ($inboxes === []) {
            return [];
        }

        $keyId = $owner . '#main-key';
        $budget = microtime(true) + $this->budget();
        $results = [];
        $skipped = 0;
        foreach ($inboxes as $inbox) {
            if (microtime(true) > $budget) {
                $skipped++;
                $results[$inbox] = ['ok' => false, 'status' => null, 'error' => 'delivery budget exceeded'];
                continue;
            }
            $results[$inbox] = $this->postSigned($inbox, $doc, $keyId, $privateKey);
        }
        if ($skipped > 0) {
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub Delivery: delivery budget exceeded, ' . $skipped . ' inbox(es) not attempted for activity ' . $activity->get('id') . '.');
        }
        return $results;
    }

    /**
     * Sign and POST one document to one inbox; the shared signing path for
     * batch delivery and replies such as Accept.
     *
     * @return array ['ok' => bool, 'status' => int|null, 'error' => string|null]
     */
    public function deliverToInbox(string $inbox, array $doc, Actor $actor): array
    {
        $privateKey = $this->resolvePrivateKey($actor);
        if ($privateKey === null) {
            return ['ok' => false, 'status' => null, 'error' => 'actor private key unavailable'];
        }
        return $this->postSigned($inbox, $doc, $this->ownerUri($actor) . '#main-key', $privateKey);
    }

    /**
     * Signed GET of a remote actor document (secure-mode remotes refuse
     * unsigned fetches), served from the MODX cache (TTL 300s) once fetched.
     * $signer is the local actor the HTTP signature is made with; without
     * one (or without a usable key) the GET goes out unsigned, as before.
     */
    public function fetchActor(string $url, ?Actor $signer = null): ?array
    {
        $cacheKey = 'actors/' . md5($url);
        $cached = $this->cacheGet($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }
        $request = new Request('GET', $url, [
            'Accept' => 'application/activity+json',
        ]);
        $credentials = $this->signingCredentials($signer);
        if ($credentials !== null) {
            try {
                $request = (new MessageSigner())->sign($request, $credentials['keyId'], $credentials['privateKey']);
            } catch (Throwable $e) {
                $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub Delivery: unable to sign the fetch of ' . $url . ', continuing unsigned: ' . $e->getMessage());
            }
        }
        try {
            $response = $this->getClient()->send($request);
            if ($response->getStatusCode() !== 200) {
                $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub Delivery: fetch of remote actor ' . $url . ' returned status ' . $response->getStatusCode() . '.');
                return null;
            }
            $doc = json_decode((string)$response->getBody(), true);
        } catch (Throwable $e) {
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub Delivery: unable to fetch remote actor ' . $url . ': ' . $e->getMessage());
            return null;
        }
        if (!is_array($doc)) {
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub Delivery: remote actor ' . $url . ' returned invalid JSON.');
            return null;
        }
        $this->cacheSet($cacheKey, $doc, self::ACTOR_CACHE_TTL);
        return $doc;
    }

    /**
     * The credentials a remote GET is signed with: the given actor's key id
     * and private PEM, exactly what the POST delivery signs with. Null when
     * the actor carries none, with one warning per actor per instance — the
     * GET then goes out unsigned, the behavior before the signature.
     *
     * @return array{keyId: string, privateKey: string}|null
     */
    public function signingCredentials(?Actor $actor): ?array
    {
        if ($actor === null) {
            return null;
        }
        $memo = (string)$actor->get('id');
        if (array_key_exists($memo, $this->credentials)) {
            return $this->credentials[$memo];
        }
        try {
            $actor->getPublicKey();
        } catch (Throwable $e) {
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub Delivery: unable to ensure the keypair for actor ' . $actor->get('username') . ', remote fetches stay unsigned: ' . $e->getMessage());
            return $this->credentials[$memo] = null;
        }
        $privateKey = (string)$actor->get('privatekey');
        if ($privateKey === '') {
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub Delivery: actor ' . $actor->get('username') . ' has no private key, remote fetches stay unsigned.');
            return $this->credentials[$memo] = null;
        }
        return $this->credentials[$memo] = [
            'keyId' => $this->ownerUri($actor) . '#main-key',
            'privateKey' => $privateKey,
        ];
    }

    /**
     * Ensure the keypair exists (getPublicKey generates and persists it) and
     * return the private PEM, or null after logging why signing is impossible.
     */
    private function resolvePrivateKey(Actor $actor): ?string
    {
        try {
            $actor->getPublicKey();
        } catch (Throwable $e) {
            $this->modx->log(modX::LOG_LEVEL_ERROR, 'ActivityPub Delivery: unable to ensure the keypair for actor ' . $actor->get('username') . ': ' . $e->getMessage());
            return null;
        }
        $privateKey = (string)$actor->get('privatekey');
        if ($privateKey === '') {
            $this->modx->log(modX::LOG_LEVEL_ERROR, 'ActivityPub Delivery: actor ' . $actor->get('username') . ' has no private key, cannot sign deliveries.');
            return null;
        }
        return $privateKey;
    }

    /**
     * @return array ['ok' => bool, 'status' => int|null, 'error' => string|null]
     */
    private function postSigned(string $inbox, array $doc, string $keyId, string $privateKey): array
    {
        $json = json_encode($doc);
        if ($json === false) {
            $this->modx->log(modX::LOG_LEVEL_ERROR, 'ActivityPub Delivery: could not encode the activity for ' . $inbox . ': ' . json_last_error_msg());
            return ['ok' => false, 'status' => null, 'error' => 'json encode failed: ' . json_last_error_msg()];
        }

        $request = new Request('POST', $inbox, [
            'Content-Type' => 'application/activity+json',
        ], $json);
        try {
            $request = (new MessageSigner())->sign($request, $keyId, $privateKey);
        } catch (Throwable $e) {
            $this->modx->log(modX::LOG_LEVEL_ERROR, 'ActivityPub Delivery: signing failed for ' . $inbox . ': ' . $e->getMessage());
            return ['ok' => false, 'status' => null, 'error' => 'signing failed: ' . $e->getMessage()];
        }

        try {
            $response = $this->getClient()->send($request);
        } catch (Throwable $e) {
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub Delivery: unable to POST to ' . $inbox . ': ' . $e->getMessage());
            return ['ok' => false, 'status' => null, 'error' => $e->getMessage()];
        }

        $status = $response->getStatusCode();
        $ok = $status >= 200 && $status < 300;
        if (!$ok) {
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub Delivery: POST to ' . $inbox . ' returned status ' . $status . '.');
        }
        return ['ok' => $ok, 'status' => $status, 'error' => $ok ? null : 'HTTP status ' . $status];
    }

    /**
     * Expand the audience into a deduped list of inbox URLs. Shared inboxes
     * win over personal ones so a server is POSTed once per batch. Recipients
     * on blocklisted hosts are skipped, and a batch that is blocked entirely
     * produces no inbox at all.
     *
     * @param string[] $audiences
     * @return string[]
     */
    private function resolveInboxes(Actor $actor, string $owner, array $audiences): array
    {
        $inboxes = [];
        $blocked = 0;
        foreach ($audiences as $audience) {
            if (!is_string($audience) || !str_starts_with($audience, 'http')) {
                continue;
            }
            if ($audience === ActivityBuilder::PUBLIC_AUDIENCE) {
                continue;
            }
            if ($this->getBlocklist()->isBlocked($audience)) {
                $blocked += $this->skipBlocked($audience);
                continue;
            }
            if ($audience === $owner . '/followers') {
                foreach ($this->approvedFollowers($actor) as $followerUri) {
                    if ($this->getBlocklist()->isBlocked($followerUri)) {
                        $blocked += $this->skipBlocked($followerUri);
                        continue;
                    }
                    $this->collectInbox($this->fetchActor($followerUri, $actor), $inboxes);
                }
                continue;
            }
            $this->collectInbox($this->fetchActor($audience, $actor), $inboxes);
        }
        if ($blocked > 0) {
            $this->modx->log(modX::LOG_LEVEL_INFO, 'ActivityPub Delivery: ' . $blocked . ' blocked recipient(s) skipped for actor ' . $actor->get('username') . '.');
        }
        return array_keys($inboxes);
    }

    private function skipBlocked(string $uri): int
    {
        $this->modx->log(modX::LOG_LEVEL_INFO, 'ActivityPub Delivery: skipping ' . $uri . ', its host is on the blocklist.');
        return 1;
    }

    /**
     * @return string[] remote actor URIs of the actor's approved followers
     */
    private function approvedFollowers(Actor $actor): array
    {
        $uris = [];
        try {
            $iterator = $this->modx->getIterator(Follower::class, ['actor' => $actor->get('id'), 'approved' => 1]);
            foreach ($iterator as $follower) {
                $uri = $follower->get('user');
                if (is_string($uri) && $uri !== '') {
                    $uris[] = $uri;
                }
            }
        } catch (Throwable $e) {
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub Delivery: unable to read the followers of actor ' . $actor->get('username') . ': ' . $e->getMessage());
        }
        return $uris;
    }

    private function collectInbox(?array $remoteActor, array &$inboxes): void
    {
        if ($remoteActor === null) {
            return;
        }
        // the shared inbox wins; a blocked host falls through to the personal one
        $candidates = [
            $remoteActor['endpoints']['sharedInbox'] ?? null,
            $remoteActor['inbox'] ?? null,
        ];
        foreach ($candidates as $inbox) {
            if (!is_string($inbox) || $inbox === '') {
                continue;
            }
            if ($this->getBlocklist()->isBlocked($inbox)) {
                $this->modx->log(modX::LOG_LEVEL_INFO, 'ActivityPub Delivery: skipping inbox ' . $inbox . ', its host is on the blocklist.');
                continue;
            }
            $inboxes[$inbox] = true;
            return;
        }
    }

    private function getBlocklist(): Blocklist
    {
        return $this->blocklist ??= new Blocklist($this->modx);
    }

    private function getClient(): Client
    {
        return $this->client ??= new Client(['timeout' => $this->config['timeout'] ?? self::DEFAULT_TIMEOUT]);
    }

    private function cacheGet(string $cacheKey): mixed
    {
        if ($this->modx->cacheManager === null) {
            return null;
        }
        try {
            return $this->modx->cacheManager->get($cacheKey, [xPDO::OPT_CACHE_KEY => self::CACHE_PROVIDER]);
        } catch (Throwable) {
            // a broken cache must never break delivery
            return null;
        }
    }

    private function cacheSet(string $cacheKey, array $value, int $lifetime): void
    {
        try {
            $this->modx->cacheManager?->set($cacheKey, $value, $lifetime, [xPDO::OPT_CACHE_KEY => self::CACHE_PROVIDER]);
        } catch (Throwable) {
            // a broken cache must never break delivery
        }
    }

    private function getBuilder(): ActivityBuilder
    {
        return $this->builder ??= new ActivityBuilder($this->modx);
    }

    private function budget(): float
    {
        return (float)($this->config['budget'] ?? self::DEFAULT_BUDGET);
    }

    /**
     * The owner URI comes from Service::ownerUriFor() — the one formula of
     * this extra, so a changed activitypub.base_path moves actor URIs, the
     * signed keyIds and the inbox owner derivation together.
     */
    private function ownerUri(Actor $actor): string
    {
        return Service::ownerUriFor($this->modx, (string)$actor->get('username'));
    }
}

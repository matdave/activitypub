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
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;
use xPDO\xPDO;

/**
 * Signs and POSTs activities to the inboxes of a saved activity's audience,
 * and fetches remote actor documents for delivery and inbox handling.
 */
class Delivery
{
    /*
     * Delivery timing, all code-level defaults for a later settings task.
     *
     * The whole publish runs against DEFAULT_BUDGET. Resolving recipients may
     * consume at most RESOLUTION_SHARE of it, reserving the rest (2 s of the
     * default 5 s) for the POSTs: a cold or dead follower list must not starve
     * the inboxes that did resolve. Each request is clamped to the remaining
     * budget, never above DEFAULT_TIMEOUT, with MIN_REQUEST_TIMEOUT as the
     * smallest slice handed to the socket.
     */
    private const DEFAULT_BUDGET = 5.0;

    /** Actor fetches may use at most this share of the budget (60%) */
    private const RESOLUTION_SHARE = 0.6;

    /** Per-request timeout ceiling in seconds, also the config default */
    private const DEFAULT_TIMEOUT = 10.0;

    /** Per-request connect timeout ceiling in seconds */
    private const CONNECT_TIMEOUT = 3.0;

    /** Smallest timeout asked of the socket, bounding deadline overshoot */
    private const MIN_REQUEST_TIMEOUT = 0.1;

    /** Seconds a fetched remote actor document stays in the MODX cache */
    private const ACTOR_CACHE_TTL = 300;

    /** Seconds a failed remote actor fetch is remembered (negative cache) */
    private const ACTOR_MISS_TTL = 300;

    /** MODX cache provider namespace shared with MessageVerifier */
    private const CACHE_PROVIDER = 'activitypub';

    /** Rows one publish drain or worker batch may claim */
    private const QUEUE_BATCH = 50;

    private modX $modx;
    private ?Client $client;
    private array $config;
    private ?ActivityBuilder $builder = null;
    private ?Blocklist $blocklist = null;
    private ?DeliveryQueue $queue = null;

    /** signingCredentials() results, memoized per actor id (one request) */
    private array $credentials = [];

    public function __construct(modX $modx, ?Client $client = null, array $config = [])
    {
        $this->modx = $modx;
        $this->client = $client;
        $this->config = $config;
    }

    /**
     * Test seam: inject the delivery queue (or null to fall back to the lazily
     * created one). A queue whose store is not installed leaves delivery on
     * the synchronous path, so a pre-install site keeps today's behaviour.
     */
    public function setQueue(?DeliveryQueue $queue): void
    {
        $this->queue = $queue;
    }

    /**
     * Deliver a saved activity to the inboxes of its audience.
     *
     * $activityDoc overrides the JSON-LD built from the row; $recipients
     * overrides the audience taken from the document's to/cc.
     *
     * The result map is keyed by inbox URL for attempted deliveries. A
     * recipient no inbox could be resolved for (fetch failed, budget spent)
     * appears under its actor URI instead, so skips stay visible without
     * changing the value shape callers already read.
     *
     * When the delivery queue is installed the frozen document is enqueued
     * for every resolved inbox and drained inside the same budget, so a
     * failed or budget-skipped POST is retained for the cron worker. A
     * pre-install site (or a queue failure at enqueue time) keeps the
     * synchronous path.
     *
     * @return array [inbox or recipient uri => ['ok' => bool, 'status' => int|null, 'error' => string|null]]
     */
    public function deliver(Activity $activity, Actor $actor, ?array $activityDoc = null, ?array $recipients = null): array
    {
        $approval = new OutboundApproval($this->modx);
        if ($approval->enabled() && OutboundApproval::gated($activity)) {
            if (!$approval->publishable($activity)) {
                $this->modx->log(modX::LOG_LEVEL_INFO, 'ActivityPub Delivery: activity ' . $activity->get('id') . ' is waiting for outbound approval, nothing is delivered.');
                return [];
            }
            // the approved snapshot is the only document a held post may
            // federate; a caller-built document could carry live content
            $activityDoc = null;
            $this->getBuilder()->forgetApprovals();
        }
        $budget = $this->budget();
        $deadline = microtime(true) + $budget;
        // resolution gets at most RESOLUTION_SHARE, never past the batch deadline
        $resolutionDeadline = min($deadline, microtime(true) + $budget * self::RESOLUTION_SHARE);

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
        $resolved = $this->resolveInboxes($actor, $owner, $audiences, $resolutionDeadline);
        $inboxes = $resolved['inboxes'];
        $results = $resolved['results'];
        if ($inboxes === [] && $results === []) {
            return [];
        }

        $keyId = $owner . '#main-key';
        $skipped = $resolved['budgetSkipped'];
        $activityId = (int)$activity->get('id') ?: null;

        if ($this->queueEnabled()) {
            try {
                // recover rows a crashed publish left leased, so this drain sees them
                $this->getQueue()->releaseStale(DeliveryQueue::LEASE_TIMEOUT);
                $queued = $this->getQueue()->enqueueWithIds((int)$actor->get('id'), $doc, $inboxes, $activityId);
            } catch (Throwable $e) {
                $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub Delivery: unable to enqueue the activity for retry, falling back to a direct send: ' . $e->getMessage());
                $queued = null;
            }
            if ($queued !== null) {
                return $this->drainQueued($queued, $results, $skipped, $deadline);
            }
        }

        foreach (array_keys($inboxes) as $inbox) {
            if (microtime(true) >= $deadline) {
                $skipped++;
                $results[$inbox] = $this->skipResult('delivery budget exceeded');
                continue;
            }
            $results[$inbox] = $this->postSigned($inbox, $doc, $keyId, $privateKey, $deadline);
        }
        if ($skipped > 0) {
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub Delivery: delivery budget exceeded, ' . $skipped . ' recipient(s) not attempted for activity ' . $activity->get('id') . '.');
        }
        return $results;
    }

    /**
     * Sign and POST one document to one inbox; the shared signing path for
     * replies such as Accept.
     *
     * With the queue installed the document is enqueued with a null activity
     * id and drained immediately, so a failed interaction is retried by the
     * worker while the caller still gets today's ['ok','status','error'].
     *
     * @return array ['ok' => bool, 'status' => int|null, 'error' => string|null]
     */
    public function deliverToInbox(string $inbox, array $doc, Actor $actor): array
    {
        return $this->deliverToInboxFor($inbox, $inbox, $doc, $actor);
    }

    /**
     * deliverToInbox() with the remote actor URI the inbox belongs to. The
     * queue row keeps it as the recipient; the POST still goes to $inbox.
     *
     * @return array ['ok' => bool, 'status' => int|null, 'error' => string|null]
     */
    public function deliverToInboxFor(string $inbox, string $recipient, array $doc, Actor $actor): array
    {
        if ($this->queueEnabled()) {
            try {
                $queued = $this->getQueue()->enqueueWithIds((int)$actor->get('id'), $doc, [$inbox => $recipient]);
            } catch (Throwable $e) {
                $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub Delivery: unable to enqueue the inbox delivery, falling back to a direct send: ' . $e->getMessage());
                $queued = null;
            }
            if (is_array($queued) && $queued !== []) {
                $id = (int)array_key_first($queued);
                $outcomes = $this->getQueue()->drain(1, null, fn(array $row): array => $this->sendQueuedRow($row), [$id]);
                if (isset($outcomes[$id])) {
                    return [
                        'ok' => (bool)$outcomes[$id]['ok'],
                        'status' => $outcomes[$id]['status'],
                        'error' => $outcomes[$id]['ok'] ? null : $outcomes[$id]['error'],
                    ];
                }
                return $this->skipResult('queued for retry');
            }
        }
        $privateKey = $this->resolvePrivateKey($actor);
        if ($privateKey === null) {
            return ['ok' => false, 'status' => null, 'error' => 'actor private key unavailable'];
        }
        return $this->postSigned($inbox, $doc, $this->ownerUri($actor) . '#main-key', $privateKey);
    }

    /**
     * The publish-side drain: send the freshly enqueued rows first, then any
     * backlog that is already due, and map the outcomes back to today's
     * result shape. Rows the budget could not reach stay pending and are
     * reported as skipped; the cron worker retries them.
     *
     * @param array<int, array> $queued enqueueWithIds() rows
     * @param array<string, array> $results resolution results to keep
     * @return array<string, array>
     */
    private function drainQueued(array $queued, array $results, int $skipped, float $deadline): array
    {
        $ids = array_map('intval', array_keys($queued));
        $outcomes = $this->getQueue()->drain(self::QUEUE_BATCH, $deadline, fn(array $row): array => $this->sendQueuedRow($row, $deadline), $ids, $this->heldFilter());

        foreach ($ids as $id) {
            $inbox = (string)($queued[$id]['inbox'] ?? '');
            if ($inbox === '') {
                continue;
            }
            if (isset($outcomes[$id])) {
                $results[$inbox] = [
                    'ok' => (bool)$outcomes[$id]['ok'],
                    'status' => $outcomes[$id]['status'],
                    'error' => $outcomes[$id]['ok'] ? null : $outcomes[$id]['error'],
                ];
                continue;
            }
            $results[$inbox] = $this->skipResult('delivery budget exceeded');
            $skipped++;
        }
        if ($skipped > 0) {
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub Delivery: delivery budget exceeded, ' . $skipped . ' recipient(s) queued for retry.');
        }
        return $results;
    }

    /**
     * Send one claimed queue row: the actor row is read at send time for the
     * private key, so a deleted actor is a permanent failure, not a retry.
     *
     * @param array<string, mixed> $row
     * @return array ['ok' => bool, 'status' => int|null, 'error' => string|null, 'dead' => bool]
     */
    public function sendQueuedRow(array $row, ?float $deadline = null): array
    {
        $actorId = (int)($row['actor'] ?? 0);
        $actor = $actorId > 0 ? $this->modx->getObject(Actor::class, $actorId) : null;
        if (!$actor instanceof Actor) {
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub Delivery: queued delivery ' . ($row['id'] ?? '?') . ' has no actor, marking it dead.');
            return ['ok' => false, 'status' => null, 'error' => 'actor missing', 'dead' => true];
        }
        $payload = (string)($row['payload'] ?? '');
        if ($payload === '') {
            $this->modx->log(modX::LOG_LEVEL_ERROR, 'ActivityPub Delivery: queued delivery ' . ($row['id'] ?? '?') . ' carries no payload, marking it dead.');
            return ['ok' => false, 'status' => null, 'error' => 'empty payload', 'dead' => true];
        }
        $result = $this->sendFrozen((string)($row['inbox'] ?? ''), $payload, $actor, $deadline);
        $result['dead'] = false;
        return $result;
    }

    /**
     * Sign and POST a frozen payload with an actor's current key. Shared by
     * the publish drain and the cron worker through sendQueuedRow().
     *
     * @return array ['ok' => bool, 'status' => int|null, 'error' => string|null]
     */
    public function sendFrozen(string $inbox, string $json, Actor $actor, ?float $deadline = null): array
    {
        $privateKey = $this->resolvePrivateKey($actor);
        if ($privateKey === null) {
            return ['ok' => false, 'status' => null, 'error' => 'actor private key unavailable'];
        }
        return $this->postSignedBody($inbox, $json, $this->ownerUri($actor) . '#main-key', $privateKey, $deadline);
    }

    /**
     * Retry the queue: release expired worker leases, claim a batch and send
     * it. The CLI worker and the in-process harness share this method.
     *
     * @return array{installed: bool, released: int, claimed: int, sent: int, failed: int, dead: int, skipped: int}
     */
    public function processQueue(int $limit = self::QUEUE_BATCH, ?float $budget = null): array
    {
        $summary = ['installed' => false, 'released' => 0, 'claimed' => 0, 'sent' => 0, 'failed' => 0, 'dead' => 0, 'skipped' => 0];
        $queue = $this->getQueue();
        if (!$queue->isInstalled()) {
            return $summary;
        }
        $summary['installed'] = true;
        $summary['released'] = $queue->releaseStale(DeliveryQueue::LEASE_TIMEOUT);
        $deadline = $budget === null ? null : microtime(true) + $budget;
        $outcomes = $queue->drain($limit, $deadline, fn(array $row): array => $this->sendQueuedRow($row), [], $this->heldFilter());
        $summary['claimed'] = count($outcomes);
        foreach ($outcomes as $outcome) {
            match ($outcome['state'] ?? '') {
                'sent' => $summary['sent']++,
                'dead' => $summary['dead']++,
                'skipped' => $summary['skipped']++,
                default => $summary['failed']++,
            };
        }
        return $summary;
    }

    /**
     * In approval mode, the queue filter that holds a frozen post delivery
     * until its document matches an approved snapshot. A row queued before
     * approval mode was switched on (or built from content nobody approved)
     * stays pending, untouched, instead of federating unreviewed content.
     * Rows that are not post deliveries (actor updates, follows, boosts)
     * are never held.
     */
    private function heldFilter(): ?callable
    {
        $approval = new OutboundApproval($this->modx);
        if (!$approval->enabled()) {
            return null;
        }
        return function (array $row) use ($approval): bool {
            $activityId = (int)($row['activity'] ?? 0);
            if ($activityId <= 0) {
                return true;
            }
            $activity = $this->modx->getObject(Activity::class, ['id' => $activityId]);
            if (!$activity instanceof Activity || !OutboundApproval::gated($activity)) {
                return true;
            }
            if (!$approval->publishable($activity)) {
                return false;
            }
            $doc = json_decode((string)($row['payload'] ?? ''), true);
            $object = is_array($doc) && is_array($doc['object'] ?? null) ? self::contentFingerprint($doc['object']) : null;
            if ($object === null) {
                return false;
            }
            foreach ([$activity, $approval->newestApproved($activity)] as $approved) {
                $snapshot = $approved !== null ? $approval->snapshot($approved) : null;
                if ($snapshot !== null && self::contentFingerprint($snapshot['activity']['object']) === $object) {
                    return true;
                }
            }
            return false;
        };
    }

    /** The reviewed part of a post object: everything but addressing and live counts. */
    private static function contentFingerprint(array $object): string
    {
        unset($object['to'], $object['cc'], $object['replies'], $object['likes'], $object['shares']);
        ksort($object);
        return md5((string)json_encode($object));
    }

    private function getQueue(): DeliveryQueue
    {
        return $this->queue ??= new DeliveryQueue($this->modx);
    }

    /**
     * The queue is used only when its table exists (the install creates it);
     * a pre-install site keeps the synchronous delivery. A broken probe never
     * breaks publishing.
     */
    private function queueEnabled(): bool
    {
        try {
            return $this->getQueue()->isInstalled();
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Signed GET of a remote actor document (secure-mode remotes refuse
     * unsigned fetches), served from the MODX cache (TTL 300s) once fetched.
     * $signer is the local actor the HTTP signature is made with; without
     * one (or without a usable key) the GET goes out unsigned, as before.
     *
     * A failed fetch is tombstoned for ACTOR_MISS_TTL so a dead follower does
     * not cost a fresh timeout on every publish.
     */
    public function fetchActor(string $url, ?Actor $signer = null): ?array
    {
        return $this->fetchActorWithin($url, $signer, null);
    }

    /**
     * fetchActor() with a deadline-aware per-request timeout. Kept private so
     * the public two-argument seam subclasses override stays compatible.
     */
    private function fetchActorWithin(string $url, ?Actor $signer, ?float $deadline): ?array
    {
        $cacheKey = 'actors/' . md5($url);
        $cached = $this->cacheGet($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }
        if ($this->cacheGet($this->missKey($url)) !== null) {
            return null;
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
            $response = $this->send($request, $deadline);
            if ($response->getStatusCode() !== 200) {
                $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub Delivery: fetch of remote actor ' . $url . ' returned status ' . $response->getStatusCode() . '.');
                $this->rememberMiss($url);
                return null;
            }
            $doc = json_decode((string)$response->getBody(), true);
        } catch (Throwable $e) {
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub Delivery: unable to fetch remote actor ' . $url . ': ' . $e->getMessage());
            $this->rememberMiss($url);
            return null;
        }
        if (!is_array($doc)) {
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub Delivery: remote actor ' . $url . ' returned invalid JSON.');
            $this->rememberMiss($url);
            return null;
        }
        // the positive key wins on lookup, so a later success outlives the tombstone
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
    private function postSigned(string $inbox, array $doc, string $keyId, string $privateKey, ?float $deadline = null): array
    {
        $json = json_encode($doc);
        if ($json === false) {
            $this->modx->log(modX::LOG_LEVEL_ERROR, 'ActivityPub Delivery: could not encode the activity for ' . $inbox . ': ' . json_last_error_msg());
            return ['ok' => false, 'status' => null, 'error' => 'json encode failed: ' . json_last_error_msg()];
        }
        return $this->postSignedBody($inbox, $json, $keyId, $privateKey, $deadline);
    }

    /**
     * POST an already serialized document, so a queued retry sends the exact
     * bytes frozen at enqueue time rather than a re-encoding.
     *
     * @return array ['ok' => bool, 'status' => int|null, 'error' => string|null]
     */
    private function postSignedBody(string $inbox, string $json, string $keyId, string $privateKey, ?float $deadline = null): array
    {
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
            $response = $this->send($request, $deadline);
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
     * Actor fetches stop at $deadline; every recipient still unfetched is
     * returned as a budget skip so the caller can report it. Fetch failures
     * are returned under the recipient URI with 'actor unreachable'.
     *
     * @param string[] $audiences
     * @return array{inboxes: array<string, string>, results: array<string, array>, budgetSkipped: int}
     */
    private function resolveInboxes(Actor $actor, string $owner, array $audiences, float $deadline): array
    {
        $inboxes = [];
        $results = [];
        $budgetSkipped = 0;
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
                    if (microtime(true) >= $deadline) {
                        $results[$followerUri] = $this->skipResult('delivery budget exceeded');
                        $budgetSkipped++;
                        continue;
                    }
                    $remote = $this->fetchActorWithin($followerUri, $actor, $deadline);
                    if ($remote === null) {
                        $results[$followerUri] = $this->skipResult('actor unreachable');
                        continue;
                    }
                    $this->collectInbox($remote, $inboxes, $followerUri);
                }
                continue;
            }
            if (microtime(true) >= $deadline) {
                $results[$audience] = $this->skipResult('delivery budget exceeded');
                $budgetSkipped++;
                continue;
            }
            $remote = $this->fetchActorWithin($audience, $actor, $deadline);
            if ($remote === null) {
                $results[$audience] = $this->skipResult('actor unreachable');
                continue;
            }
            $this->collectInbox($remote, $inboxes, $audience);
        }
        if ($blocked > 0) {
            $this->modx->log(modX::LOG_LEVEL_INFO, 'ActivityPub Delivery: ' . $blocked . ' blocked recipient(s) skipped for actor ' . $actor->get('username') . '.');
        }
        return ['inboxes' => $inboxes, 'results' => $results, 'budgetSkipped' => $budgetSkipped];
    }

    /** A result entry for a recipient no inbox could be resolved for. */
    private function skipResult(string $error): array
    {
        return ['ok' => false, 'status' => null, 'error' => $error];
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

    private function collectInbox(?array $remoteActor, array &$inboxes, string $recipient): void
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
            // first recipient wins for a shared inbox; all get the same payload
            $inboxes[$inbox] ??= $recipient;
            return;
        }
    }

    private function getBlocklist(): Blocklist
    {
        return $this->blocklist ??= new Blocklist($this->modx);
    }

    private function getClient(): Client
    {
        // Fallback defaults only: send() applies the delivery options to every
        // request, so an injected client (config/dependencies.php) and this
        // lazily built one behave identically.
        return $this->client ??= PublicAddressGuard::client(['timeout' => (float)($this->config['timeout'] ?? self::DEFAULT_TIMEOUT)]);
    }

    /**
     * One place for the delivery transport policy: no redirects (an inbox must
     * not move the POST elsewhere), non-2xx returned as responses, and both
     * timeouts clamped to what is left of the budget.
     *
     * http_errors is read per request by Guzzle 7's http_errors middleware. The
     * test handler stack omits that middleware, where the option is inert.
     */
    private function send(RequestInterface $request, ?float $deadline = null): ResponseInterface
    {
        return $this->getClient()->send($request, $this->requestOptions($deadline));
    }

    /** @return array{timeout: float, connect_timeout: float, allow_redirects: false, http_errors: false} */
    private function requestOptions(?float $deadline): array
    {
        $ceiling = max(0.001, (float)($this->config['timeout'] ?? self::DEFAULT_TIMEOUT));
        $remaining = $deadline === null ? $ceiling : $deadline - microtime(true);
        $timeout = max(self::MIN_REQUEST_TIMEOUT, min($ceiling, $remaining));
        return [
            'timeout' => $timeout,
            'connect_timeout' => max(self::MIN_REQUEST_TIMEOUT, min(self::CONNECT_TIMEOUT, $timeout)),
            'allow_redirects' => false,
            'http_errors' => false,
        ];
    }

    private function missKey(string $url): string
    {
        return 'actors/miss/' . md5($url);
    }

    private function rememberMiss(string $url): void
    {
        $this->cacheSet($this->missKey($url), ['miss' => true], self::ACTOR_MISS_TTL);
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

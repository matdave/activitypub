<?php

namespace MatDave\ActivityPub\Utils;

use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Service;
use MODX\Revolution\modX;
use Throwable;

/**
 * The durable outbound delivery queue.
 *
 * One row per inbox holds the JSON document frozen at enqueue time. A publish
 * enqueues, then drains inside its existing budget; the cron worker claims
 * whatever is left. Retries back off 1, 5, 15 and 60 minutes and the fifth
 * failed attempt turns the row dead (about 81 minutes of waiting in total).
 *
 * The private key is never stored: a row is signed with the key of its actor
 * row at send time, so a row whose actor disappeared is marked dead instead
 * of retried forever.
 */
class DeliveryQueue
{
    /** How many due rows per claimable slot are read when some may be held */
    public const HELD_WINDOW = 10;

    /** Attempts before a row is dead (the fifth failure is the last) */
    public const MAX_ATTEMPTS = 5;

    /** Largest JSON payload the mediumtext column holds (bytes) */
    public const MAX_QUEUED_PAYLOAD_BYTES = 16777215;

    /** Waiting time after failed attempt N (seconds): ~1, 5, 15, 60 minutes */
    public const RETRY_DELAYS = [1 => 60, 2 => 300, 3 => 900, 4 => 3600];

    /** Seconds a claimed row stays leased to its worker (covers a full 50-row batch of 10 s sends) */
    public const LEASE_TIMEOUT = 900;

    /** Resolution retention used when activitypub.delivery_retention_days is absent */
    public const DEFAULT_RETENTION_DAYS = 30;

    /** Delete bound used when activitypub.delivery_prune_batch is absent or unusable */
    public const DEFAULT_PRUNE_BATCH = 500;

    private modX $modx;
    private DeliveryQueueStore $store;

    public function __construct(modX $modx, ?DeliveryQueueStore $store = null)
    {
        $this->modx = $modx;
        $this->store = $store ?? new XpdoDeliveryQueueStore($modx);
    }

    public function store(): DeliveryQueueStore
    {
        return $this->store;
    }

    public function isInstalled(): bool
    {
        return $this->store->isInstalled();
    }

    /**
     * Enqueue one row per inbox. $targets is an inbox URL => recipient URI
     * map; a blank recipient falls back to the inbox URL. Returns the number
     * of rows inserted (a re-enqueue of the same activity/inbox inserts none).
     *
     * $ownerUri and $keyId describe the expected signer at enqueue time. The
     * key itself is not persisted: send time derives the keyId from the actor
     * row, so a moved base path or rotated key is honoured. A mismatch is
     * logged, not stored.
     *
     * @param array<string, mixed> $document
     * @param array<string, string> $targets
     */
    public function enqueue(int $actorId, string $ownerUri, string $keyId, array $document, array $targets, ?int $activityId = null): int
    {
        $actor = $this->modx->getObject(Actor::class, $actorId);
        if (!$actor instanceof Actor) {
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub Delivery queue: actor ' . $actorId . ' does not exist, nothing enqueued.');
            return 0;
        }
        $currentOwner = Service::ownerUriFor($this->modx, (string)$actor->get('username'));
        if ($ownerUri !== '' && $currentOwner !== '' && rtrim($ownerUri, '/') !== rtrim($currentOwner, '/')) {
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub Delivery queue: the enqueue owner ' . $ownerUri . ' differs from the actor URI ' . $currentOwner . '; the row will be signed with the actor key.');
        }
        if ($keyId !== '' && $currentOwner !== '' && $keyId !== $currentOwner . '#main-key') {
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub Delivery queue: the enqueue keyId ' . $keyId . ' differs from the actor key id ' . $currentOwner . '#main-key; the row will be signed with the actor key.');
        }
        $rows = $this->enqueueWithIds($actorId, $document, $targets, $activityId);
        return $rows === null ? 0 : count($rows);
    }

    /**
     * enqueue() without the signer sanity check, returning the inserted rows
     * keyed by id. The publish path needs the ids to map its result map.
     *
     * Null means the queue could not accept the batch (encode or insert
     * failure) and the caller should fall back to the synchronous send; an
     * empty array means every row was already queued.
     *
     * @param array<string, mixed> $document
     * @param array<string, string> $targets
     * @return array<int, array<string, mixed>>|null inserted rows, id => row
     */
    public function enqueueWithIds(int $actorId, array $document, array $targets, ?int $activityId = null): ?array
    {
        $payload = json_encode($document);
        if ($payload === false) {
            $this->modx->log(modX::LOG_LEVEL_ERROR, 'ActivityPub Delivery queue: could not encode the activity: ' . json_last_error_msg());
            return null;
        }
        $payloadBytes = strlen($payload);
        if ($payloadBytes > static::MAX_QUEUED_PAYLOAD_BYTES) {
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub Delivery queue: the encoded activity is ' . $payloadBytes . ' bytes, larger than the ' . static::MAX_QUEUED_PAYLOAD_BYTES . '-byte queue limit; falling back to a direct send.');
            return null;
        }
        $now = time();
        $rows = [];
        foreach ($targets as $inbox => $recipient) {
            $inbox = is_string($inbox) ? trim($inbox) : '';
            if ($inbox === '' || !str_starts_with($inbox, 'http')) {
                continue;
            }
            $recipient = is_string($recipient) ? trim($recipient) : '';
            if ($recipient === '') {
                $recipient = $inbox;
            }
            if ($activityId !== null && $this->store->findByActivity($activityId, $inbox, $recipient) !== null) {
                continue;
            }
            $row = [
                'activity' => $activityId,
                'actor' => $actorId,
                'recipient' => $recipient,
                'inbox' => $inbox,
                'payload' => $payload,
                'status' => 'pending',
                'attempts' => 0,
                'nextattempt' => $now,
                'lockeduntil' => null,
                'laststatus' => null,
                'lasterror' => null,
                'createdon' => $now,
            ];
            $id = $this->store->insert($row);
            if ($id !== null) {
                $rows[$id] = $row + ['id' => $id];
                continue;
            }
            // a unique-key race is a duplicate; any other failure is a queue problem
            if ($activityId !== null && $this->store->findByActivity($activityId, $inbox, $recipient) !== null) {
                continue;
            }
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub Delivery queue: unable to enqueue the delivery to ' . $inbox . '.');
            return null;
        }
        return $rows;
    }

    /**
     * Claim up to $limit due rows. The store's guarded update is the lock:
     * a row another worker already claimed is not returned.
     *
     * @param int[] $onlyIds
     * @param int[] $excludeIds
     * @return array<int, array<string, mixed>>
     */
    public function claimDue(int $limit, int $now, array $onlyIds = [], array $excludeIds = [], ?callable $eligible = null): array
    {
        if ($limit <= 0) {
            return [];
        }
        $claimed = [];
        $leaseUntil = $now + self::LEASE_TIMEOUT;
        // a held row is skipped, never claimed: it keeps its status and
        // attempts. A wider window keeps held rows from starving the rest.
        $window = $eligible === null ? max(1, $limit) : max(1, $limit) * self::HELD_WINDOW;
        foreach ($this->store->due($now, $window, $onlyIds, $excludeIds) as $row) {
            if (count($claimed) >= $limit) {
                break;
            }
            if ($eligible !== null && !$eligible($row)) {
                continue;
            }
            $id = (int)($row['id'] ?? 0);
            if ($id <= 0 || !$this->store->claim($id, $now, $leaseUntil)) {
                continue;
            }
            $row['status'] = 'sending';
            $row['lockeduntil'] = $leaseUntil;
            $claimed[] = $row;
        }
        return $claimed;
    }

    public function markSent(int $id, ?int $status): void
    {
        $this->store->update($id, [
            'status' => 'sent',
            'laststatus' => $status,
            'lasterror' => null,
            'lockeduntil' => null,
        ]);
    }

    /**
     * Record a failed attempt. $attempts is the count including this failure;
     * the fifth one makes the row dead, the earlier ones schedule the next
     * attempt from RETRY_DELAYS.
     */
    public function markFailed(int $id, int $attempts, ?int $status, string $error, ?int $now = null): void
    {
        $attempts = max(1, $attempts);
        $now ??= time();
        if ($attempts >= self::MAX_ATTEMPTS) {
            $this->store->update($id, [
                'status' => 'dead',
                'attempts' => $attempts,
                'nextattempt' => 0,
                'laststatus' => $status,
                'lasterror' => $error,
                'lockeduntil' => null,
            ]);
            return;
        }
        $delay = self::RETRY_DELAYS[$attempts] ?? max(self::RETRY_DELAYS);
        $this->store->update($id, [
            'status' => 'pending',
            'attempts' => $attempts,
            'nextattempt' => $now + $delay,
            'laststatus' => $status,
            'lasterror' => $error,
            'lockeduntil' => null,
        ]);
    }

    /**
     * Requeue sending rows whose lease expired (a worker crashed, or a
     * publish drain was cut off). $leaseTimeout is the lease the rows were
     * claimed with; lockeduntil holds the expiry, so a row is stale once that
     * timestamp is in the past.
     */
    public function releaseStale(int $leaseTimeout, ?int $now = null): int
    {
        $leaseTimeout = $leaseTimeout > 0 ? $leaseTimeout : self::LEASE_TIMEOUT;
        $now ??= time();
        return $this->store->releaseStale($now);
    }

    /**
     * Delete resolved rows older than the retention window: sent and dead
     * rows whose createdon predates now - activitypub.delivery_retention_days
     * days. Pending and sending rows are never touched (a stuck sending row
     * belongs to releaseStale). At most activitypub.delivery_prune_batch rows
     * leave per call, so a first run on a large backlog stays a short delete.
     *
     * A blank or absent activitypub.delivery_retention_days falls back to
     * DEFAULT_RETENTION_DAYS; an explicit 0 (or less) keeps resolved rows
     * forever. A blank or non-positive activitypub.delivery_prune_batch falls
     * back to DEFAULT_PRUNE_BATCH. A missing table deletes nothing.
     */
    public function prune(?int $now = null): int
    {
        $rawDays = $this->modx->getOption('activitypub.delivery_retention_days', null, null);
        $days = ($rawDays === null || $rawDays === '') ? self::DEFAULT_RETENTION_DAYS : (int)$rawDays;
        if ($days <= 0) {
            return 0;
        }
        $batch = (int)$this->modx->getOption('activitypub.delivery_prune_batch', null, self::DEFAULT_PRUNE_BATCH);
        if ($batch <= 0) {
            $batch = self::DEFAULT_PRUNE_BATCH;
        }
        if (!$this->store->isInstalled()) {
            return 0;
        }
        $now ??= time();
        return $this->store->prune($now - $days * 86400, $batch);
    }

    /**
     * Claim, send and settle up to $limit rows. A null $deadline sends
     * everything (the worker); a deadline stops before the next send, and
     * the rows still an arm's length away are released back to pending with
     * their nextattempt untouched.
     *
     * The send callback receives the row and returns ['ok','status','error'];
     * 'dead' => true makes the row permanently dead (actor missing).
     *
     * @param int[] $onlyIds claim these rows first (the publish fast path)
     * @return array<int, array{ok: bool, status: int|null, error: string|null, state: string}>
     */
    public function drain(int $limit, ?float $deadline = null, ?callable $send = null, array $onlyIds = [], ?callable $eligible = null): array
    {
        if ($limit <= 0 || ($deadline !== null && microtime(true) >= $deadline)) {
            return [];
        }
        $now = time();
        $rows = $this->claimDue($limit, $now, $onlyIds, [], $eligible);
        if ($onlyIds !== [] && count($rows) < $limit) {
            $exclude = array_map(static fn(array $row): int => (int)$row['id'], $rows);
            $rows = array_merge($rows, $this->claimDue($limit - count($rows), $now, [], $exclude, $eligible));
        }

        $outcomes = [];
        foreach ($rows as $index => $row) {
            if ($deadline !== null && microtime(true) >= $deadline) {
                foreach (array_slice($rows, $index) as $rest) {
                    $id = (int)$rest['id'];
                    $this->store->release($id);
                    $outcomes[$id] = ['ok' => false, 'status' => null, 'error' => 'delivery budget exceeded', 'state' => 'skipped'];
                }
                break;
            }
            $id = (int)$row['id'];
            try {
                $result = $send !== null ? $send($row) : ['ok' => false, 'status' => null, 'error' => 'no sender'];
            } catch (Throwable $e) {
                $result = ['ok' => false, 'status' => null, 'error' => $e->getMessage()];
            }
            if (!is_array($result)) {
                $result = ['ok' => false, 'status' => null, 'error' => 'invalid sender result'];
            }
            $status = isset($result['status']) && is_numeric($result['status']) ? (int)$result['status'] : null;
            $error = isset($result['error']) && is_string($result['error']) ? $result['error'] : null;

            if (!empty($result['dead'])) {
                $this->markFailed($id, self::MAX_ATTEMPTS, $status, $error ?? 'permanent failure', $now);
                $outcomes[$id] = ['ok' => false, 'status' => $status, 'error' => $error, 'state' => 'dead'];
                continue;
            }
            if (!empty($result['ok'])) {
                $this->markSent($id, $status);
                $outcomes[$id] = ['ok' => true, 'status' => $status, 'error' => null, 'state' => 'sent'];
                continue;
            }
            $attempts = (int)($row['attempts'] ?? 0) + 1;
            $this->markFailed($id, $attempts, $status, (string)($error ?? 'delivery failed'), $now);
            $outcomes[$id] = [
                'ok' => false,
                'status' => $status,
                'error' => $error,
                'state' => $attempts >= self::MAX_ATTEMPTS ? 'dead' : 'failed',
            ];
        }
        return $outcomes;
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->store->find($id);
    }
}

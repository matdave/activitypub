<?php

namespace MatDave\ActivityPub\Utils;

use MatDave\ActivityPub\Model\Actor;
use MODX\Revolution\modX;

/**
 * The durable cross-post queue.
 *
 * One row per (actor, service, kind, target) holds the operation that still
 * has to reach the linked Mastodon account: create, update or delete. A
 * publish enqueues, then drains inside its existing budget; the cron worker
 * claims whatever is left. Retries use the delivery queue's ladder (1, 5, 15
 * and 60 minutes) and the fifth failed attempt turns the row dead.
 *
 * The unique key is the idempotency guard: a second Create for the same
 * target finds the row and inserts nothing, and an Update edits the row that
 * already holds the Mastodon status id. A dead row is never retried by the
 * worker; an explicit later edit can revive an update that still has a
 * remote id.
 *
 * No token is stored in a row. The sender resolves and decrypts the
 * credential at send time and never logs it.
 */
class CrosspostQueue
{
    /** How many due rows per claimable slot are read when some may be held */
    public const HELD_WINDOW = 10;

    public const SERVICE_MASTODON = 'mastodon';

    public const KIND_RESOURCE = 'resource';
    public const KIND_STATUS = 'status';

    public const ACTION_CREATE = 'create';
    public const ACTION_UPDATE = 'update';
    public const ACTION_DELETE = 'delete';

    public const STATE_PENDING = 'pending';
    public const STATE_SENT = 'sent';
    public const STATE_FAILED = 'failed';
    public const STATE_DEAD = 'dead';

    /** Attempts before a row is dead (the fifth failure is the last) */
    public const MAX_ATTEMPTS = 5;

    /** Waiting time after failed attempt N (seconds): ~1, 5, 15, 60 minutes */
    public const RETRY_DELAYS = [1 => 60, 2 => 300, 3 => 900, 4 => 3600];

    /** Seconds a claimed row stays leased to its worker */
    public const LEASE_TIMEOUT = 900;

    /** How long a sent row keeps its Mastodon id when activitypub.crosspost_retention_days is absent */
    public const DEFAULT_SENT_RETENTION_DAYS = 365;

    /** How long a dead row is kept when activitypub.crosspost_dead_retention_days is absent */
    public const DEFAULT_DEAD_RETENTION_DAYS = 30;

    /** Delete bound per category used when activitypub.crosspost_prune_batch is absent or unusable */
    public const DEFAULT_PRUNE_BATCH = 500;

    public const REASON_NO_REMOTE = 'no_remote';
    public const REASON_TOKEN_INVALID = 'token_invalid';
    public const REASON_SECRET_UNREADABLE = 'secret_unreadable';
    public const REASON_CREDENTIAL_MISSING = 'credential_missing';
    public const REASON_DISABLED = 'disabled';
    public const REASON_REJECTED = 'rejected';
    public const REASON_GONE = 'gone';
    public const REASON_MISSING = 'missing';
    public const REASON_INVALID_INSTANCE = 'invalid_instance';
    public const REASON_DELETED = 'deleted';
    public const REASON_BUDGET = 'budget_exceeded';

    private modX $modx;
    private CrosspostStore $store;

    public function __construct(modX $modx, ?CrosspostStore $store = null)
    {
        $this->modx = $modx;
        $this->store = $store ?? new XpdoCrosspostStore($modx);
    }

    public function store(): CrosspostStore
    {
        return $this->store;
    }

    public function isInstalled(): bool
    {
        return $this->store->isInstalled();
    }

    /**
     * Enqueue the operation a publish implies. Returns the id of the row
     * that now carries the work, or null when nothing was queued (a duplicate
     * Create, an Update/Delete without a remote status, or a Delete of a
     * post that was never cross-posted).
     */
    public function enqueue(Actor $actor, string $kind, int $target, string $action): ?int
    {
        $action = strtolower(trim($action));
        if (!in_array($kind, [self::KIND_RESOURCE, self::KIND_STATUS], true)
            || !in_array($action, [self::ACTION_CREATE, self::ACTION_UPDATE, self::ACTION_DELETE], true)
            || $target <= 0
        ) {
            return null;
        }
        $actorId = (int)$actor->get('id');
        if ($actorId <= 0) {
            return null;
        }
        $existing = $this->store->findByTarget($actorId, self::SERVICE_MASTODON, $kind, $target);
        $now = time();

        if ($action === self::ACTION_CREATE) {
            if ($existing !== null) {
                $id = (int)($existing['id'] ?? 0);
                // a completed delete frees the target for a fresh create
                if ($this->isDeletedRow($existing)) {
                    $this->store->update($id, [
                        'action' => self::ACTION_CREATE,
                        'state' => self::STATE_PENDING,
                        'attempts' => 0,
                        'nextattempt' => $now,
                        'lasterror' => null,
                        'lockeduntil' => null,
                    ]);
                    return $id;
                }
                // a sent row, or a live retry, is the one row for this target
                return null;
            }
            return $this->store->insert([
                'actor' => $actorId,
                'service' => self::SERVICE_MASTODON,
                'kind' => $kind,
                'target' => $target,
                'action' => self::ACTION_CREATE,
                'remoteid' => null,
                'remoteurl' => null,
                'state' => self::STATE_PENDING,
                'attempts' => 0,
                'nextattempt' => $now,
                'lockeduntil' => null,
                'laststatus' => null,
                'lasterror' => null,
                'createdon' => $now,
            ]);
        }

        if ($action === self::ACTION_UPDATE) {
            if ($existing === null) {
                return $this->store->insert([
                    'actor' => $actorId,
                    'service' => self::SERVICE_MASTODON,
                    'kind' => $kind,
                    'target' => $target,
                    'action' => self::ACTION_UPDATE,
                    'remoteid' => null,
                    'remoteurl' => null,
                    'state' => self::STATE_DEAD,
                    'attempts' => 0,
                    'nextattempt' => 0,
                    'lockeduntil' => null,
                    'laststatus' => null,
                    'lasterror' => self::REASON_NO_REMOTE,
                    'createdon' => $now,
                ]);
            }
            $id = (int)($existing['id'] ?? 0);
            if ($id <= 0) {
                return null;
            }
            if (trim((string)($existing['remoteid'] ?? '')) === '') {
                $this->markDead($id, null, self::REASON_NO_REMOTE);
                return $id;
            }
            $this->store->update($id, [
                'action' => self::ACTION_UPDATE,
                'state' => self::STATE_PENDING,
                'attempts' => 0,
                'nextattempt' => $now,
                'lasterror' => null,
                'lockeduntil' => null,
            ]);
            return $id;
        }

        // Delete: nothing to retract when the post was never cross-posted
        if ($existing === null) {
            return null;
        }
        $id = (int)($existing['id'] ?? 0);
        if ($id <= 0) {
            return null;
        }
        if (trim((string)($existing['remoteid'] ?? '')) === '') {
            if (in_array((string)($existing['state'] ?? ''), [self::STATE_PENDING, self::STATE_FAILED], true)) {
                $this->markDead($id, null, self::REASON_NO_REMOTE);
                return $id;
            }
            // a dead create, or an already deleted row, has no status to remove
            return null;
        }
        $this->store->update($id, [
            'action' => self::ACTION_DELETE,
            'state' => self::STATE_PENDING,
            'attempts' => 0,
            'nextattempt' => $now,
            'lasterror' => null,
            'lockeduntil' => null,
        ]);
        return $id;
    }

    /**
     * Claim up to $limit due rows. The store's guarded update is the lock: a
     * row another worker already claimed is not returned.
     *
     * @return array<int, array<string, mixed>>
     */
    public function claimDue(int $limit, int $now, ?callable $eligible = null): array
    {
        if ($limit <= 0) {
            return [];
        }
        $claimed = [];
        $leaseUntil = $now + self::LEASE_TIMEOUT;
        // a held row is skipped, never claimed: it keeps its state and
        // attempts. A wider window keeps held rows from starving the rest.
        $window = $eligible === null ? max(1, $limit) : max(1, $limit) * self::HELD_WINDOW;
        foreach ($this->store->due($now, $window) as $row) {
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
            $row['lockeduntil'] = $leaseUntil;
            $claimed[] = $row;
        }
        return $claimed;
    }

    public function markSent(int $id, ?string $remoteId, ?string $remoteUrl, ?int $status): void
    {
        $this->store->update($id, [
            'state' => self::STATE_SENT,
            'remoteid' => $remoteId,
            'remoteurl' => $remoteUrl,
            'nextattempt' => 0,
            'laststatus' => $status,
            'lasterror' => null,
            'lockeduntil' => null,
        ]);
    }

    /** A Delete succeeded: the remote status is gone, the row is resolved. */
    public function markDeleted(int $id, ?int $status): void
    {
        $this->store->update($id, [
            'state' => self::STATE_SENT,
            'remoteid' => '',
            'remoteurl' => null,
            'nextattempt' => 0,
            'laststatus' => $status,
            'lasterror' => self::REASON_DELETED,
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
                'state' => self::STATE_DEAD,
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
            'state' => self::STATE_FAILED,
            'attempts' => $attempts,
            'nextattempt' => $now + $delay,
            'laststatus' => $status,
            'lasterror' => $error,
            'lockeduntil' => null,
        ]);
    }

    /** A permanent failure: never retried, the reason is the audit. */
    public function markDead(int $id, ?int $status, string $reason): void
    {
        $this->store->update($id, [
            'state' => self::STATE_DEAD,
            'nextattempt' => 0,
            'laststatus' => $status,
            'lasterror' => $reason,
            'lockeduntil' => null,
        ]);
    }

    /** A 429: schedule from Retry-After without spending a retry attempt. */
    public function markRateLimited(int $id, ?int $status, int $seconds, ?int $now = null): void
    {
        $now ??= time();
        $this->store->update($id, [
            'state' => self::STATE_FAILED,
            'nextattempt' => $now + max(1, $seconds),
            'laststatus' => $status,
            'lasterror' => 'rate_limited',
            'lockeduntil' => null,
        ]);
    }

    /**
     * Clear expired leases (a crashed worker or a cut-off publish drain).
     * lockeduntil holds the expiry, so a row is stale once it is in the past.
     */
    public function releaseStale(int $leaseTimeout, ?int $now = null): int
    {
        $leaseTimeout = $leaseTimeout > 0 ? $leaseTimeout : self::LEASE_TIMEOUT;
        $now ??= time();
        return $this->store->releaseStale($now);
    }

    /**
     * Delete resolved rows past their retention window.
     *
     * Sent rows carry the Mastodon status id (remoteid), so deleting one
     * means a later local edit or delete of that post can no longer reach
     * the remote status: the edit goes dead with reason no_remote, the delete
     * writes nothing. The sent window therefore controls how long edit/delete
     * propagation stays possible, not just disk usage. Dead rows are only the
     * audit of a failure and use a shorter window.
     *
     * Settings: activitypub.crosspost_retention_days (sent, default
     * DEFAULT_SENT_RETENTION_DAYS) and activitypub.crosspost_dead_retention_days
     * (dead, default DEFAULT_DEAD_RETENTION_DAYS). A blank or absent value
     * falls back to its default; an explicit 0 (or less) keeps that category
     * forever. activitypub.crosspost_prune_batch bounds each category's
     * DELETE (default DEFAULT_PRUNE_BATCH, non-positive falls back). Pending
     * and failed rows are never touched; a missing table deletes nothing.
     */
    public function prune(?int $now = null): int
    {
        $sentDays = $this->retentionDays('activitypub.crosspost_retention_days', self::DEFAULT_SENT_RETENTION_DAYS);
        $deadDays = $this->retentionDays('activitypub.crosspost_dead_retention_days', self::DEFAULT_DEAD_RETENTION_DAYS);
        if ($sentDays <= 0 && $deadDays <= 0) {
            return 0;
        }
        $batch = (int)$this->modx->getOption('activitypub.crosspost_prune_batch', null, self::DEFAULT_PRUNE_BATCH);
        if ($batch <= 0) {
            $batch = self::DEFAULT_PRUNE_BATCH;
        }
        if (!$this->store->isInstalled()) {
            return 0;
        }
        $now ??= time();
        $pruned = 0;
        if ($sentDays > 0) {
            $pruned += $this->store->pruneSent($now - $sentDays * 86400, $batch);
        }
        if ($deadDays > 0) {
            $pruned += $this->store->pruneDead($now - $deadDays * 86400, $batch);
        }
        return $pruned;
    }

    private function retentionDays(string $key, int $default): int
    {
        $raw = $this->modx->getOption($key, null, null);
        return ($raw === null || $raw === '') ? $default : (int)$raw;
    }

    /**
     * Claim, send and settle up to $limit rows. A null $deadline sends
     * everything (the worker); a deadline stops before the next send and
     * releases the rows it did not reach without counting an attempt.
     *
     * The send callback returns ['ok', 'status', 'error', 'dead',
     * 'retry_after', 'remoteid', 'remoteurl'].
     *
     * @return array<int, array{ok: bool, status: int|null, error: string|null, state: string}>
     */
    public function drain(int $limit, ?float $deadline = null, ?callable $send = null, ?callable $eligible = null): array
    {
        if ($limit <= 0 || ($deadline !== null && microtime(true) >= $deadline)) {
            return [];
        }
        $now = time();
        $rows = $this->claimDue($limit, $now, $eligible);
        $outcomes = [];
        foreach ($rows as $index => $row) {
            if ($deadline !== null && microtime(true) >= $deadline) {
                foreach (array_slice($rows, $index) as $rest) {
                    $id = (int)$rest['id'];
                    $this->store->release($id);
                    $outcomes[$id] = ['ok' => false, 'status' => null, 'error' => 'cross-post budget exceeded', 'state' => 'skipped'];
                }
                break;
            }
            $id = (int)$row['id'];
            $action = (string)($row['action'] ?? self::ACTION_CREATE);
            try {
                $result = $send !== null ? $send($row) : ['ok' => false, 'status' => null, 'error' => 'no sender'];
            } catch (\Throwable $e) {
                $result = ['ok' => false, 'status' => null, 'error' => $e->getMessage()];
            }
            if (!is_array($result)) {
                $result = ['ok' => false, 'status' => null, 'error' => 'invalid sender result'];
            }
            $status = isset($result['status']) && is_numeric($result['status']) ? (int)$result['status'] : null;
            $error = isset($result['error']) && is_string($result['error']) ? $result['error'] : null;

            if (!empty($result['ok'])) {
                if ($action === self::ACTION_DELETE) {
                    $this->markDeleted($id, $status);
                } else {
                    $remoteId = isset($result['remoteid']) && is_string($result['remoteid']) && $result['remoteid'] !== ''
                        ? $result['remoteid']
                        : (string)($row['remoteid'] ?? '');
                    $remoteUrl = isset($result['remoteurl']) && is_string($result['remoteurl'])
                        ? $result['remoteurl']
                        : (string)($row['remoteurl'] ?? '');
                    $this->markSent($id, $remoteId === '' ? null : $remoteId, $remoteUrl === '' ? null : $remoteUrl, $status);
                }
                $outcomes[$id] = ['ok' => true, 'status' => $status, 'error' => null, 'state' => 'sent'];
                continue;
            }

            if (isset($result['retry_after']) && is_numeric($result['retry_after'])) {
                $this->markRateLimited($id, $status, (int)$result['retry_after'], $now);
                $outcomes[$id] = ['ok' => false, 'status' => $status, 'error' => $error, 'state' => 'failed'];
                continue;
            }
            if (!empty($result['dead'])) {
                $this->markDead($id, $status, (string)($error ?? 'permanent failure'));
                $outcomes[$id] = ['ok' => false, 'status' => $status, 'error' => $error, 'state' => 'dead'];
                continue;
            }
            $attempts = (int)($row['attempts'] ?? 0) + 1;
            $this->markFailed($id, $attempts, $status, (string)($error ?? 'cross-post failed'), $now);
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

    /** @param array<string, mixed> $row */
    private function isDeletedRow(array $row): bool
    {
        return (string)($row['state'] ?? '') === self::STATE_SENT
            && trim((string)($row['remoteid'] ?? '')) === ''
            && (string)($row['lasterror'] ?? '') === self::REASON_DELETED;
    }
}

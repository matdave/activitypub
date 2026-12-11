<?php

namespace MatDave\ActivityPub\Utils;

/**
 * The persistence primitives of the delivery queue. DeliveryQueue owns the
 * policy (dedupe, claiming, backoff); a store owns the SQL. The split keeps
 * the scheduling rules testable without a database.
 *
 * Rows are plain arrays with the ap_delivery columns:
 * id, activity, actor, recipient, inbox, payload, status, attempts,
 * nextattempt, lockeduntil, laststatus, lasterror, createdon.
 */
interface DeliveryQueueStore
{
    /** Is the ap_delivery table present (the install has run)? */
    public function isInstalled(): bool;

    /**
     * Insert one row. Null means the insert failed or the activity/inbox/
     * recipient unique key already exists.
     *
     * @param array<string, mixed> $row
     */
    public function insert(array $row): ?int;

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array;

    /** @return array<string, mixed>|null */
    public function findByActivity(int $activityId, string $inbox, string $recipient): ?array;

    /**
     * Rows due at $now, ordered by nextattempt then id. $onlyIds restricts the
     * scan to the given rows (the publish fast path); $excludeIds removes
     * rows already claimed in this drain.
     *
     * @param int[] $onlyIds
     * @param int[] $excludeIds
     * @return array<int, array<string, mixed>>
     */
    public function due(int $now, int $limit, array $onlyIds = [], array $excludeIds = []): array;

    /**
     * Atomically claim a pending row. True only for the caller whose update
     * affected the row; a concurrent worker gets false. $leaseUntil is the
     * epoch the lock expires at.
     */
    public function claim(int $id, int $now, int $leaseUntil): bool;

    /**
     * @param array<string, mixed> $fields
     */
    public function update(int $id, array $fields): void;

    /** Put a claimed row back to pending without counting an attempt. */
    public function release(int $id): void;

    /** Requeue sending rows whose lease expired at or before $cutoff. Returns affected rows. */
    public function releaseStale(int $cutoff): int;

    /**
     * Delete at most $limit resolved rows (status sent or dead) whose
     * createdon is before $cutoff. Returns the affected row count; never
     * touches pending or sending rows.
     */
    public function prune(int $cutoff, int $limit): int;
}

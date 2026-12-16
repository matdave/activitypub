<?php

namespace MatDave\ActivityPub\Utils;

/**
 * The persistence primitives of the cross-post queue. CrosspostQueue owns
 * the policy (idempotent enqueue, backoff, claiming); a store owns the SQL,
 * which keeps the scheduling rules testable without a database.
 *
 * Rows are plain arrays with the ap_crosspost columns:
 * id, actor, service, kind, target, action, remoteid, remoteurl, state,
 * attempts, nextattempt, lockeduntil, laststatus, lasterror, createdon.
 */
interface CrosspostStore
{
    /** Is the ap_crosspost table present (the install has run)? */
    public function isInstalled(): bool;

    /**
     * Insert one row. Null means the insert failed or the actor/service/kind/
     * target unique key already exists.
     *
     * @param array<string, mixed> $row
     */
    public function insert(array $row): ?int;

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array;

    /** @return array<string, mixed>|null */
    public function findByTarget(int $actor, string $service, string $kind, int $target): ?array;

    /**
     * Rows due at $now, ordered by nextattempt then id. Only pending and
     * failed rows are due; a live lease (lockeduntil in the future) hides a
     * row until releaseStale() or the claim expires.
     *
     * @return array<int, array<string, mixed>>
     */
    public function due(int $now, int $limit): array;

    /**
     * Atomically claim a due row by stamping its lease. True only for the
     * caller whose update affected the row.
     */
    public function claim(int $id, int $now, int $leaseUntil): bool;

    /** @param array<string, mixed> $fields */
    public function update(int $id, array $fields): void;

    /** Put a claimed row back without counting an attempt. */
    public function release(int $id): void;

    /** Clear expired leases. Returns the affected row count. */
    public function releaseStale(int $cutoff): int;

    /**
     * Delete at most $limit sent rows whose createdon is before $cutoff.
     * Returns the affected row count; never touches pending, failed or dead
     * rows.
     */
    public function pruneSent(int $cutoff, int $limit): int;

    /**
     * Delete at most $limit dead rows whose createdon is before $cutoff.
     * Returns the affected row count; never touches pending, failed or sent
     * rows.
     */
    public function pruneDead(int $cutoff, int $limit): int;
}

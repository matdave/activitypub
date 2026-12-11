<?php

namespace MatDave\ActivityPub\Tests\Support;

use MatDave\ActivityPub\Utils\DeliveryQueueStore;

/**
 * The in-memory delivery queue store of the suite. It mirrors the semantics
 * that matter to DeliveryQueue: the unique activity/inbox/recipient key,
 * the due scan order, the guarded claim (only a pending, due row changes)
 * and lease-based stale release.
 *
 * $claimFails makes claim() answer false without touching the row, so a test
 * can prove claimDue() honours the store's verdict.
 */
final class MemoryDeliveryQueueStore implements DeliveryQueueStore
{
    /** @var array<int, array<string, mixed>> id => row */
    public array $rows = [];
    public int $nextId = 1;
    public bool $installed = true;
    public bool $claimFails = false;
    public bool $insertFails = false;
    /** @var array<int, array{int, int}> every claim attempt as [id, now] */
    public array $claims = [];

    public function isInstalled(): bool
    {
        return $this->installed;
    }

    public function insert(array $row): ?int
    {
        if ($this->insertFails) {
            return null;
        }
        if (($row['activity'] ?? null) !== null && $this->findByActivity((int)$row['activity'], (string)$row['inbox'], (string)$row['recipient']) !== null) {
            return null;
        }
        $id = $this->nextId++;
        $this->rows[$id] = $row + [
            'id' => $id,
            'activity' => null,
            'actor' => 0,
            'recipient' => '',
            'inbox' => '',
            'payload' => '',
            'status' => 'pending',
            'attempts' => 0,
            'nextattempt' => 0,
            'lockeduntil' => null,
            'laststatus' => null,
            'lasterror' => null,
            'createdon' => 0,
        ];
        $this->rows[$id]['id'] = $id;
        return $id;
    }

    public function find(int $id): ?array
    {
        return $this->rows[$id] ?? null;
    }

    public function findByActivity(int $activityId, string $inbox, string $recipient): ?array
    {
        foreach ($this->rows as $row) {
            if ((int)($row['activity'] ?? 0) === $activityId
                && (string)$row['inbox'] === $inbox
                && (string)$row['recipient'] === $recipient
            ) {
                return $row;
            }
        }
        return null;
    }

    public function due(int $now, int $limit, array $onlyIds = [], array $excludeIds = []): array
    {
        $rows = array_values(array_filter($this->rows, function (array $row) use ($now, $onlyIds, $excludeIds): bool {
            if ((string)$row['status'] !== 'pending' || (int)$row['nextattempt'] > $now) {
                return false;
            }
            if ($onlyIds !== [] && !in_array((int)$row['id'], array_map('intval', $onlyIds), true)) {
                return false;
            }
            return !in_array((int)$row['id'], array_map('intval', $excludeIds), true);
        }));
        usort($rows, static function (array $a, array $b): int {
            return [(int)$a['nextattempt'], (int)$a['id']] <=> [(int)$b['nextattempt'], (int)$b['id']];
        });
        return array_slice($rows, 0, max(1, $limit));
    }

    public function claim(int $id, int $now, int $leaseUntil): bool
    {
        $this->claims[] = [$id, $now];
        $row = $this->rows[$id] ?? null;
        if ($this->claimFails || $row === null || (string)$row['status'] !== 'pending' || (int)$row['nextattempt'] > $now) {
            return false;
        }
        $this->rows[$id]['status'] = 'sending';
        $this->rows[$id]['lockeduntil'] = $leaseUntil;
        return true;
    }

    public function update(int $id, array $fields): void
    {
        if (isset($this->rows[$id])) {
            $this->rows[$id] = array_merge($this->rows[$id], $fields);
        }
    }

    public function release(int $id): void
    {
        if (isset($this->rows[$id]) && (string)$this->rows[$id]['status'] === 'sending') {
            $this->rows[$id]['status'] = 'pending';
            $this->rows[$id]['lockeduntil'] = null;
        }
    }

    public function releaseStale(int $cutoff): int
    {
        $released = 0;
        foreach ($this->rows as $id => $row) {
            if ((string)$row['status'] === 'sending' && $row['lockeduntil'] !== null && (int)$row['lockeduntil'] <= $cutoff) {
                $this->rows[$id]['status'] = 'pending';
                $this->rows[$id]['lockeduntil'] = null;
                $released++;
            }
        }
        return $released;
    }

    public function prune(int $cutoff, int $limit): int
    {
        if ($limit <= 0) {
            return 0;
        }
        $deleted = 0;
        foreach ($this->rows as $id => $row) {
            if ($deleted >= $limit) {
                break;
            }
            if (!in_array((string)$row['status'], ['sent', 'dead'], true)) {
                continue;
            }
            if ((int)$row['createdon'] >= $cutoff) {
                continue;
            }
            unset($this->rows[$id]);
            $deleted++;
        }
        return $deleted;
    }
}

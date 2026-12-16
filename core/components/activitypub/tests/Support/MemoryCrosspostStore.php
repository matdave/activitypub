<?php

namespace MatDave\ActivityPub\Tests\Support;

use MatDave\ActivityPub\Utils\CrosspostStore;

/**
 * The in-memory cross-post queue store of the suite. It mirrors the semantics
 * that matter to CrosspostQueue: the unique actor/service/kind/target key,
 * the due scan order, the guarded claim and lease-based stale release.
 */
final class MemoryCrosspostStore implements CrosspostStore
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
        if ($this->findByTarget((int)$row['actor'], (string)$row['service'], (string)$row['kind'], (int)$row['target']) !== null) {
            return null;
        }
        $id = $this->nextId++;
        $this->rows[$id] = $row + [
            'id' => $id,
            'actor' => 0,
            'service' => '',
            'kind' => '',
            'target' => 0,
            'action' => 'create',
            'remoteid' => null,
            'remoteurl' => null,
            'state' => 'pending',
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

    public function findByTarget(int $actor, string $service, string $kind, int $target): ?array
    {
        foreach ($this->rows as $row) {
            if ((int)$row['actor'] === $actor
                && (string)$row['service'] === $service
                && (string)$row['kind'] === $kind
                && (int)$row['target'] === $target
            ) {
                return $row;
            }
        }
        return null;
    }

    public function due(int $now, int $limit): array
    {
        $rows = array_values(array_filter($this->rows, static function (array $row) use ($now): bool {
            if (!in_array((string)$row['state'], ['pending', 'failed'], true) || (int)$row['nextattempt'] > $now) {
                return false;
            }
            return $row['lockeduntil'] === null || (int)$row['lockeduntil'] <= $now;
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
        if ($this->claimFails
            || $row === null
            || !in_array((string)$row['state'], ['pending', 'failed'], true)
            || (int)$row['nextattempt'] > $now
            || ($row['lockeduntil'] !== null && (int)$row['lockeduntil'] > $now)
        ) {
            return false;
        }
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
        if (isset($this->rows[$id])) {
            $this->rows[$id]['lockeduntil'] = null;
        }
    }

    public function releaseStale(int $cutoff): int
    {
        $released = 0;
        foreach ($this->rows as $id => $row) {
            if ($row['lockeduntil'] !== null && (int)$row['lockeduntil'] <= $cutoff) {
                $this->rows[$id]['lockeduntil'] = null;
                $released++;
            }
        }
        return $released;
    }

    public function pruneSent(int $cutoff, int $limit): int
    {
        return $this->pruneState('sent', $cutoff, $limit);
    }

    public function pruneDead(int $cutoff, int $limit): int
    {
        return $this->pruneState('dead', $cutoff, $limit);
    }

    private function pruneState(string $state, int $cutoff, int $limit): int
    {
        if ($limit <= 0) {
            return 0;
        }
        $deleted = 0;
        foreach ($this->rows as $id => $row) {
            if ($deleted >= $limit) {
                break;
            }
            if ((string)$row['state'] !== $state) {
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

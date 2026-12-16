<?php

namespace MatDave\ActivityPub\Utils;

use MatDave\ActivityPub\Model\Crosspost as CrosspostRow;
use MODX\Revolution\modX;
use Throwable;
use xPDO\Om\xPDOQuery;

/**
 * The xPDO implementation of the cross-post queue store.
 *
 * The claim is the one concurrency-critical statement: a guarded UPDATE that
 * only stamps a row still due and not leased, so exactly one worker sees 1.
 * State stays pending/failed while a row is leased (the published state enum
 * has no "sending"), and lockeduntil is what hides it from the due scan.
 */
final class XpdoCrosspostStore implements CrosspostStore
{
    private modX $modx;

    public function __construct(modX $modx)
    {
        $this->modx = $modx;
    }

    public function isInstalled(): bool
    {
        try {
            $pdo = $this->modx->pdo ?? null;
            if (!$pdo) {
                $this->modx->connect();
                $pdo = $this->modx->pdo ?? null;
            }
            if (!$pdo) {
                return false;
            }
            $table = $this->modx->getTableName(CrosspostRow::class);
            if (!is_string($table) || $table === '') {
                return false;
            }
            if ($table[0] !== '`') {
                $table = '`' . trim($table, '`') . '`';
            }
            return (bool)@$pdo->query("SELECT 1 FROM {$table} LIMIT 1");
        } catch (Throwable) {
            return false;
        }
    }

    public function insert(array $row): ?int
    {
        try {
            $object = $this->modx->newObject(CrosspostRow::class);
            if (!$object) {
                return null;
            }
            foreach ($row as $key => $value) {
                $object->set($key, $value);
            }
            if (!$object->save()) {
                return null;
            }
            $id = (int)$object->get('id');
            return $id > 0 ? $id : null;
        } catch (Throwable $e) {
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub cross-post queue: unable to insert a row: ' . $e->getMessage());
            return null;
        }
    }

    public function find(int $id): ?array
    {
        return $this->row($this->modx->getObject(CrosspostRow::class, ['id' => $id]));
    }

    public function findByTarget(int $actor, string $service, string $kind, int $target): ?array
    {
        return $this->row($this->modx->getObject(CrosspostRow::class, [
            'actor' => $actor,
            'service' => $service,
            'kind' => $kind,
            'target' => $target,
        ]));
    }

    public function due(int $now, int $limit): array
    {
        $query = $this->modx->newQuery(CrosspostRow::class);
        $query->where([
            'state:IN' => ['pending', 'failed'],
            'nextattempt:<=' => $now,
        ]);
        // an unleased row (NULL) or one whose lease expired is due
        $query->andCondition(['lockeduntil' => null], null, 1);
        $query->orCondition(['lockeduntil:<=' => $now], null, 1);
        $query->sortby('nextattempt', 'ASC');
        $query->sortby('id', 'ASC');
        $query->limit(max(1, $limit));

        $rows = [];
        foreach ($this->modx->getIterator(CrosspostRow::class, $query) as $object) {
            $row = $this->row($object);
            if ($row !== null) {
                $rows[] = $row;
            }
        }
        return $rows;
    }

    public function claim(int $id, int $now, int $leaseUntil): bool
    {
        $table = $this->table();
        if ($table === null) {
            return false;
        }
        $sql = "UPDATE {$table} SET `lockeduntil` = " . (int)$leaseUntil
            . ' WHERE `id` = ' . (int)$id
            . " AND `state` IN ('pending', 'failed')"
            . ' AND `nextattempt` <= ' . (int)$now
            . ' AND (`lockeduntil` IS NULL OR `lockeduntil` <= ' . (int)$now . ')';
        try {
            return $this->modx->exec($sql) === 1;
        } catch (Throwable $e) {
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub cross-post queue: unable to claim row ' . $id . ': ' . $e->getMessage());
            return false;
        }
    }

    public function update(int $id, array $fields): void
    {
        $object = $this->modx->getObject(CrosspostRow::class, ['id' => $id]);
        if (!$object) {
            return;
        }
        foreach ($fields as $key => $value) {
            $object->set($key, $value);
        }
        if (!$object->save()) {
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub cross-post queue: unable to update row ' . $id . '.');
        }
    }

    public function release(int $id): void
    {
        $table = $this->table();
        if ($table === null) {
            return;
        }
        try {
            $this->modx->exec("UPDATE {$table} SET `lockeduntil` = NULL WHERE `id` = " . (int)$id);
        } catch (Throwable $e) {
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub cross-post queue: unable to release row ' . $id . ': ' . $e->getMessage());
        }
    }

    public function releaseStale(int $cutoff): int
    {
        $table = $this->table();
        if ($table === null) {
            return 0;
        }
        try {
            return (int)$this->modx->exec(
                "UPDATE {$table} SET `lockeduntil` = NULL"
                . " WHERE `lockeduntil` IS NOT NULL AND `lockeduntil` <= " . (int)$cutoff
            );
        } catch (Throwable $e) {
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub cross-post queue: unable to release stale rows: ' . $e->getMessage());
            return 0;
        }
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
        $table = $this->table();
        if ($table === null || $limit <= 0) {
            return 0;
        }
        try {
            return max(0, (int)$this->modx->exec(
                "DELETE FROM {$table}"
                . " WHERE `state` = '{$state}' AND `createdon` < " . (int)$cutoff
                . ' ORDER BY `createdon` ASC LIMIT ' . (int)$limit
            ));
        } catch (Throwable $e) {
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub cross-post queue: unable to prune ' . $state . ' rows: ' . $e->getMessage());
            return 0;
        }
    }

    /** @return array<string, mixed>|null */
    private function row(mixed $object): ?array
    {
        return is_object($object) && method_exists($object, 'toArray') ? (array)$object->toArray() : null;
    }

    private function table(): ?string
    {
        $table = $this->modx->getTableName(CrosspostRow::class);
        if (!is_string($table) || $table === '') {
            return null;
        }
        return $table[0] === '`' ? $table : '`' . trim($table, '`') . '`';
    }
}

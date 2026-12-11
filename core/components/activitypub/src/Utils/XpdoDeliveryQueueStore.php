<?php

namespace MatDave\ActivityPub\Utils;

use MatDave\ActivityPub\Model\Delivery as DeliveryRow;
use MODX\Revolution\modX;
use Throwable;

/**
 * The xPDO implementation of the delivery queue store.
 *
 * The claim is the one concurrency-critical statement: a guarded UPDATE that
 * only touches a row still pending and due, and xPDO::exec() returns the
 * affected row count, so exactly one worker sees 1. The queue never sends a
 * row it did not claim.
 */
final class XpdoDeliveryQueueStore implements DeliveryQueueStore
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
            $table = $this->modx->getTableName(DeliveryRow::class);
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
            $object = $this->modx->newObject(DeliveryRow::class);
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
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub Delivery queue: unable to insert a delivery row: ' . $e->getMessage());
            return null;
        }
    }

    public function find(int $id): ?array
    {
        return $this->row($this->modx->getObject(DeliveryRow::class, ['id' => $id]));
    }

    public function findByActivity(int $activityId, string $inbox, string $recipient): ?array
    {
        return $this->row($this->modx->getObject(DeliveryRow::class, [
            'activity' => $activityId,
            'inbox' => $inbox,
            'recipient' => $recipient,
        ]));
    }

    public function due(int $now, int $limit, array $onlyIds = [], array $excludeIds = []): array
    {
        $query = $this->modx->newQuery(DeliveryRow::class);
        $query->where([
            'status' => 'pending',
            'nextattempt:<=' => $now,
        ]);
        if ($onlyIds !== []) {
            $query->where(['id:IN' => array_map('intval', $onlyIds)]);
        }
        if ($excludeIds !== []) {
            $query->where(['id:NOT IN' => array_map('intval', $excludeIds)]);
        }
        $query->sortby('nextattempt', 'ASC');
        $query->sortby('id', 'ASC');
        $query->limit(max(1, $limit));

        $rows = [];
        foreach ($this->modx->getIterator(DeliveryRow::class, $query) as $object) {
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
        $sql = "UPDATE {$table} SET `status` = 'sending', `lockeduntil` = " . (int)$leaseUntil
            . ' WHERE `id` = ' . (int)$id
            . " AND `status` = 'pending'"
            . ' AND `nextattempt` <= ' . (int)$now;
        try {
            return $this->modx->exec($sql) === 1;
        } catch (Throwable $e) {
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub Delivery queue: unable to claim row ' . $id . ': ' . $e->getMessage());
            return false;
        }
    }

    public function update(int $id, array $fields): void
    {
        $object = $this->modx->getObject(DeliveryRow::class, ['id' => $id]);
        if (!$object) {
            return;
        }
        foreach ($fields as $key => $value) {
            $object->set($key, $value);
        }
        if (!$object->save()) {
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub Delivery queue: unable to update row ' . $id . '.');
        }
    }

    public function release(int $id): void
    {
        $table = $this->table();
        if ($table === null) {
            return;
        }
        try {
            $this->modx->exec("UPDATE {$table} SET `status` = 'pending', `lockeduntil` = NULL WHERE `id` = " . (int)$id . " AND `status` = 'sending'");
        } catch (Throwable $e) {
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub Delivery queue: unable to release row ' . $id . ': ' . $e->getMessage());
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
                "UPDATE {$table} SET `status` = 'pending', `lockeduntil` = NULL"
                . " WHERE `status` = 'sending' AND `lockeduntil` <= " . (int)$cutoff
            );
        } catch (Throwable $e) {
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub Delivery queue: unable to release stale rows: ' . $e->getMessage());
            return 0;
        }
    }

    public function prune(int $cutoff, int $limit): int
    {
        $table = $this->table();
        if ($table === null || $limit <= 0) {
            return 0;
        }
        try {
            return max(0, (int)$this->modx->exec(
                "DELETE FROM {$table}"
                . " WHERE `status` IN ('sent', 'dead') AND `createdon` < " . (int)$cutoff
                . ' ORDER BY `createdon` ASC LIMIT ' . (int)$limit
            ));
        } catch (Throwable $e) {
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub Delivery queue: unable to prune resolved rows: ' . $e->getMessage());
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
        $table = $this->modx->getTableName(DeliveryRow::class);
        if (!is_string($table) || $table === '') {
            return null;
        }
        return $table[0] === '`' ? $table : '`' . trim($table, '`') . '`';
    }
}

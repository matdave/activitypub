<?php

namespace MatDave\ActivityPub\Utils;

use InvalidArgumentException;
use MatDave\ActivityPub\Model\Inbound;
use MatDave\ActivityPub\Model\Notification as NotificationRow;
use MODX\Revolution\modX;
use Throwable;

/**
 * The ap_notification table: the single place that writes, counts and
 * deletes the review-box rows. Every method is a no-op returning 0 (or zero
 * counts) when the table is not installed yet, so ingest, the summary and
 * the removal paths stay quiet between deploying the files and running the
 * package upgrade.
 */
final class Notifications
{
    public const TYPES = AccountState::TYPES;

    /** The inbound activity that triggers each notification type */
    public const INBOUND_TYPES = [
        'Create' => 'reply',
        'Like' => 'like',
        'Announce' => 'share',
    ];

    private modX $modx;

    /** null until probed; memoized per instance */
    private ?bool $ready = null;

    public function __construct(modX $modx)
    {
        $this->modx = $modx;
    }

    /** Map an inbound activity type to its notification type, null for others. */
    public static function typeForInbound(string $inboundType): ?string
    {
        return self::INBOUND_TYPES[$inboundType] ?? null;
    }

    /** Is the ap_notification table present (the install has run)? */
    public function isReady(): bool
    {
        if ($this->ready !== null) {
            return $this->ready;
        }
        $this->ready = false;
        try {
            $pdo = $this->modx->pdo ?? null;
            if (!$pdo) {
                $this->modx->connect();
                $pdo = $this->modx->pdo ?? null;
            }
            if (!$pdo) {
                return false;
            }
            $table = $this->modx->getTableName(NotificationRow::class);
            if (!is_string($table) || $table === '') {
                return false;
            }
            if ($table[0] !== '`') {
                $table = '`' . trim($table, '`') . '`';
            }
            $this->ready = (bool)@$pdo->query("SELECT 1 FROM {$table} LIMIT 1");
        } catch (Throwable) {
            // fail-safe: an unreadable probe means "not installed yet"
        }
        return $this->ready;
    }

    /**
     * Insert one notification row. Returns its id, or 0 when the table is
     * missing, the input is unusable or the save failed.
     */
    public function record(int $actorId, string $type, string $source, string $target = '', ?int $inbound = null, ?int $createdon = null): int
    {
        if ($actorId <= 0 || !in_array($type, self::TYPES, true) || !$this->isReady()) {
            return 0;
        }
        try {
            $row = $this->modx->newObject(NotificationRow::class);
            if (!$row) {
                return 0;
            }
            $row->set('actor', $actorId);
            $row->set('type', $type);
            $row->set('source', $source);
            $row->set('target', $target);
            $row->set('inbound', $inbound);
            $row->set('createdon', $createdon ?? time());
            if (!$row->save()) {
                $this->modx->log(modX::LOG_LEVEL_WARN, "ActivityPub: unable to record the {$type} notification of actor {$actorId}.");
                return 0;
            }
            return (int)$row->get('id');
        } catch (Throwable $e) {
            $this->modx->log(modX::LOG_LEVEL_WARN, "ActivityPub: unable to record the {$type} notification of actor {$actorId}: " . $e->getMessage());
            return 0;
        }
    }

    /**
     * The notification counts of one actor, keyed by every known type.
     *
     * @return array<string, int>
     */
    public function counts(int $actorId): array
    {
        $counts = array_fill_keys(self::TYPES, 0);
        if ($actorId <= 0 || !$this->isReady()) {
            return $counts;
        }
        try {
            $linked = [];
            foreach ($this->modx->getIterator(NotificationRow::class, ['actor' => $actorId]) as $row) {
                $type = (string)$row->get('type');
                if (!array_key_exists($type, $counts)) {
                    continue;
                }
                $inboundId = (int)$row->get('inbound');
                if ($inboundId > 0) {
                    $linked[$inboundId][] = $type;
                } else {
                    $counts[$type]++;
                }
            }
            if ($linked === []) {
                return $counts;
            }
            $moderation = new InboundModeration($this->modx);
            if (!$moderation->isReady()) {
                return $counts;
            }
            $query = $this->modx->newQuery(Inbound::class);
            $query->where(['id:IN' => array_keys($linked)]);
            $inbounds = [];
            $resources = [];
            $statuses = [];
            foreach ($this->modx->getIterator(Inbound::class, $query) as $inbound) {
                $inbounds[] = $inbound;
                $resources[] = (int)$inbound->get('resource');
                $statuses[] = (int)$inbound->get('status');
            }
            $moderation->preloadOwners($resources, $statuses);
            foreach ($inbounds as $inbound) {
                if ($moderation->visible($inbound, $actorId)) {
                    foreach ($linked[(int)$inbound->get('id')] ?? [] as $type) {
                        $counts[$type]++;
                    }
                }
            }
        } catch (Throwable $e) {
            $this->modx->log(modX::LOG_LEVEL_WARN, "ActivityPub: unable to count the notifications of actor {$actorId}: " . $e->getMessage());
        }
        return $counts;
    }

    /**
     * Delete every notification of an actor, or only the given types.
     * Unknown type names are refused; an empty list means every type.
     *
     * @param string[] $types
     */
    public function deleteForActor(int $actorId, array $types = []): int
    {
        $types = array_values(array_unique(array_map('strval', $types)));
        foreach ($types as $type) {
            if (!in_array($type, self::TYPES, true)) {
                throw new InvalidArgumentException('unknown notification type: ' . $type);
            }
        }
        if ($actorId <= 0 || !$this->isReady()) {
            return 0;
        }
        try {
            $rows = [];
            foreach ($this->modx->getIterator(NotificationRow::class, ['actor' => $actorId]) as $row) {
                if ($types !== [] && !in_array((string)$row->get('type'), $types, true)) {
                    continue;
                }
                $rows[] = $row;
            }
            return $this->removeRows($rows);
        } catch (Throwable $e) {
            $this->modx->log(modX::LOG_LEVEL_WARN, "ActivityPub: unable to delete the notifications of actor {$actorId}: " . $e->getMessage());
            return 0;
        }
    }

    /** Delete the notification that references one stored inbound row. */
    public function deleteByInbound(int $inboundId): int
    {
        if ($inboundId <= 0 || !$this->isReady()) {
            return 0;
        }
        try {
            $rows = [];
            foreach ($this->modx->getIterator(NotificationRow::class, ['inbound' => $inboundId]) as $row) {
                $rows[] = $row;
            }
            return $this->removeRows($rows);
        } catch (Throwable $e) {
            $this->modx->log(modX::LOG_LEVEL_WARN, "ActivityPub: unable to delete the notifications of inbound {$inboundId}: " . $e->getMessage());
            return 0;
        }
    }

    /** Delete the follow notification of a remote follower (one actor or all). */
    public function deleteByFollowSource(string $source, ?int $actorId = null): int
    {
        if ($source === '' || !$this->isReady()) {
            return 0;
        }
        $criteria = ['source' => $source, 'type' => 'follow'];
        if ($actorId !== null && $actorId > 0) {
            $criteria['actor'] = $actorId;
        }
        try {
            $rows = [];
            foreach ($this->modx->getIterator(NotificationRow::class, $criteria) as $row) {
                $rows[] = $row;
            }
            return $this->removeRows($rows);
        } catch (Throwable $e) {
            $this->modx->log(modX::LOG_LEVEL_WARN, "ActivityPub: unable to delete the follow notifications of {$source}: " . $e->getMessage());
            return 0;
        }
    }

    /** Delete every notification triggered by a remote actor (all local actors). */
    public function deleteBySource(string $source): int
    {
        if ($source === '' || !$this->isReady()) {
            return 0;
        }
        try {
            $rows = [];
            foreach ($this->modx->getIterator(NotificationRow::class, ['source' => $source]) as $row) {
                $rows[] = $row;
            }
            return $this->removeRows($rows);
        } catch (Throwable $e) {
            $this->modx->log(modX::LOG_LEVEL_WARN, "ActivityPub: unable to delete the notifications of source {$source}: " . $e->getMessage());
            return 0;
        }
    }

    /** @param object[] $rows */
    private function removeRows(array $rows): int
    {
        $removed = 0;
        foreach ($rows as $row) {
            try {
                if ($row->remove()) {
                    $removed++;
                }
            } catch (Throwable) {
                // one failed row delete must not stop the rest
            }
        }
        return $removed;
    }
}

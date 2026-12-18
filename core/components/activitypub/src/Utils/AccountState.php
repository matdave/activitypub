<?php

namespace MatDave\ActivityPub\Utils;

use InvalidArgumentException;
use MatDave\ActivityPub\Model\Actor;
use MODX\Revolution\modUserSetting;
use MODX\Revolution\modX;

/**
 * The per-user notification preferences of the My ActivityPub page: which
 * types are on. One modUserSetting row in the activitypub namespace holds the
 * document; old rows that still carry a `seen` map load without breaking (the
 * map is ignored: reading now deletes ap_notification rows instead of
 * stamping timestamps).
 *
 * The row is user input: a malformed value falls back to the defaults instead
 * of breaking the page, and unknown type keys are refused rather than stored.
 */
final class AccountState
{
    public const NAMESPACE = 'activitypub';
    public const KEY = 'notifications';
    public const AREA = 'account';

    /** The notification types, in the order the page shows them */
    public const TYPES = ['like', 'reply', 'share', 'follow'];

    private modX $modx;

    public function __construct(modX $modx)
    {
        $this->modx = $modx;
    }

    /** @return array{types: array<string,bool>} */
    public static function defaults(): array
    {
        return [
            'types' => array_fill_keys(self::TYPES, true),
        ];
    }

    /** @return array{types: array<string,bool>} */
    public function load(int $userId): array
    {
        if ($userId <= 0) {
            return self::defaults();
        }

        $row = $this->modx->getObject(modUserSetting::class, [
            'user' => $userId,
            'key' => self::KEY,
            'namespace' => self::NAMESPACE,
        ]);
        if (!$row) {
            return self::defaults();
        }

        return self::normalize($row->get('value'));
    }

    /**
     * Coerce a stored value into the fixed shape. Any unusable input (a
     * broken JSON string, a scalar, a missing half) falls back per key, so one
     * bad field never erases the rest of the user's preferences. Older
     * `seen` maps are accepted and ignored.
     *
     * @return array{types: array<string,bool>}
     */
    public static function normalize(mixed $value): array
    {
        if (is_string($value)) {
            $value = json_decode($value, true);
        }
        if (!is_array($value)) {
            return self::defaults();
        }

        $types = is_array($value['types'] ?? null) ? $value['types'] : [];
        $prefs = self::defaults();
        foreach (self::TYPES as $type) {
            if (array_key_exists($type, $types)) {
                $prefs['types'][$type] = self::asBool($types[$type]);
            }
        }

        return $prefs;
    }

    /** @param array<string, mixed> $types */
    public static function validateTypes(array $types, bool $keysOnly = false): void
    {
        $names = $keysOnly ? array_keys($types) : array_values($types);
        foreach ($names as $type) {
            if (!is_string($type) && !is_numeric($type)) {
                throw new InvalidArgumentException('unknown notification type');
            }
            if (!in_array((string)$type, self::TYPES, true)) {
                throw new InvalidArgumentException('unknown notification type: ' . $type);
            }
        }
    }

    /**
     * Store the on/off flags of the given types. Only known type keys are
     * accepted; anything else is a refused request, not a silently dropped
     * field.
     *
     * @param array<string, mixed> $types
     * @return array{types: array<string,bool>}
     */
    public function saveTypes(int $userId, array $types): array
    {
        self::validateTypes($types, true);

        $prefs = $this->load($userId);
        foreach (self::TYPES as $type) {
            if (array_key_exists($type, $types)) {
                $prefs['types'][$type] = self::asBool($types[$type]);
            }
        }

        return $this->store($userId, $prefs);
    }

    /**
     * Thin compatibility wrapper: delete the actor's notifications (all when
     * $types is empty, else only the named types) and return the preferences.
     * The $now argument is ignored; kept so old callers do not break.
     *
     * @param string[] $types
     * @return array{types: array<string,bool>}
     */
    public function markSeen(int $userId, array $types = [], ?int $now = null): array
    {
        $types = array_values(array_map('strval', $types));
        self::validateTypes($types);

        $prefs = $this->load($userId);
        if ($userId > 0) {
            $actor = $this->modx->getObject(Actor::class, ['user' => $userId]);
            if ($actor instanceof Actor) {
                (new Notifications($this->modx))->deleteForActor((int)$actor->get('id'), $types);
            }
        }

        return $prefs;
    }

    /**
     * @param array{types: array<string,bool>} $prefs
     * @return array{types: array<string,bool>}
     */
    private function store(int $userId, array $prefs): array
    {
        if ($userId <= 0) {
            return $prefs;
        }

        $row = $this->modx->getObject(modUserSetting::class, [
            'user' => $userId,
            'key' => self::KEY,
            'namespace' => self::NAMESPACE,
        ]);
        if (!$row) {
            $row = $this->modx->newObject(modUserSetting::class);
            $row->set('user', $userId);
            $row->set('key', self::KEY);
            $row->set('namespace', self::NAMESPACE);
        }
        $row->set('value', json_encode($prefs));
        $row->set('xtype', 'textarea');
        $row->set('area', self::AREA);
        $row->set('editedon', time());
        if (!$row->save()) {
            $this->modx->log(modX::LOG_LEVEL_ERROR, 'ActivityPub: unable to save the notification preferences of user ' . $userId . '.');
        }

        return $prefs;
    }

    private static function asBool(mixed $value): bool
    {
        if (is_string($value)) {
            return !in_array(strtolower($value), ['0', 'false', 'off', 'no', ''], true);
        }

        return (bool)$value;
    }
}

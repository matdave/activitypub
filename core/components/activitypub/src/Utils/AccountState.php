<?php

namespace MatDave\ActivityPub\Utils;

use InvalidArgumentException;
use MODX\Revolution\modUserSetting;
use MODX\Revolution\modX;

/**
 * The per-user state of the My ActivityPub page: which notification types are
 * on, and when each type was last seen. One modUserSetting row in the
 * activitypub namespace holds the whole document, so the manager's user
 * settings list stays free of activitypub noise.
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

    /** @return array{types: array<string,bool>, seen: array<string,int>} */
    public static function defaults(): array
    {
        return [
            'types' => array_fill_keys(self::TYPES, true),
            'seen' => array_fill_keys(self::TYPES, 0),
        ];
    }

    /** @return array{types: array<string,bool>, seen: array<string,int>} */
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
     * bad field never erases the rest of the user's preferences.
     *
     * @return array{types: array<string,bool>, seen: array<string,int>}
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
        $seen = is_array($value['seen'] ?? null) ? $value['seen'] : [];
        $prefs = self::defaults();
        foreach (self::TYPES as $type) {
            if (array_key_exists($type, $types)) {
                $prefs['types'][$type] = self::asBool($types[$type]);
            }
            if (array_key_exists($type, $seen)) {
                $prefs['seen'][$type] = max(0, (int)$seen[$type]);
            }
        }

        return $prefs;
    }

    /**
     * Store the on/off flags of the given types, keeping the seen timestamps.
     * Only known type keys are accepted; anything else is a refused request,
     * not a silently dropped field.
     *
     * @param array<string, mixed> $types
     * @return array{types: array<string,bool>, seen: array<string,int>}
     */
    public function saveTypes(int $userId, array $types): array
    {
        foreach (array_keys($types) as $type) {
            if (!in_array((string)$type, self::TYPES, true)) {
                throw new InvalidArgumentException('unknown notification type: ' . $type);
            }
        }

        $prefs = $this->load($userId);
        foreach (self::TYPES as $type) {
            if (array_key_exists($type, $types)) {
                $prefs['types'][$type] = self::asBool($types[$type]);
            }
        }

        return $this->store($userId, $prefs);
    }

    /**
     * Advance the last-seen timestamp of the given types (all of them when
     * $types is empty). Idempotent: a repeat stamps the same injection point
     * the caller passed, or the current second.
     *
     * @param string[] $types
     * @return array{types: array<string,bool>, seen: array<string,int>}
     */
    public function markSeen(int $userId, array $types = [], ?int $now = null): array
    {
        $prefs = $this->load($userId);
        $now = $now ?? time();
        $wanted = $types === [] ? self::TYPES : $types;
        foreach ($wanted as $type) {
            if (in_array((string)$type, self::TYPES, true)) {
                $prefs['seen'][(string)$type] = $now;
            }
        }

        return $this->store($userId, $prefs);
    }

    /**
     * @param array{types: array<string,bool>, seen: array<string,int>} $prefs
     * @return array{types: array<string,bool>, seen: array<string,int>}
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

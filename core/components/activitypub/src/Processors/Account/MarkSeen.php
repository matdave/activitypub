<?php

namespace MatDave\ActivityPub\Processors\Account;

use MatDave\ActivityPub\Utils\AccountState;

/**
 * Advance the last-seen timestamps of the given types (all of them when the
 * request names none). The timestamp is server time, never a client value.
 */
class MarkSeen extends Base
{
    /** Test seam: pin the timestamp the mark is stamped with. */
    public ?int $now = null;

    public function process()
    {
        $types = $this->getProperty('types');
        if (is_string($types)) {
            $types = $types === '' || $types === 'all'
                ? []
                : array_map('trim', explode(',', $types));
        }
        $types = is_array($types) ? array_values(array_filter(array_map('strval', $types))) : [];

        $prefs = (new AccountState($this->modx))->markSeen($this->userId(), $types, $this->now);

        return $this->success('', $prefs);
    }
}

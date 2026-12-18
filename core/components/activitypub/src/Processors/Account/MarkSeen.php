<?php

namespace MatDave\ActivityPub\Processors\Account;

use InvalidArgumentException;
use MatDave\ActivityPub\Utils\AccountState;
use MatDave\ActivityPub\Utils\Notifications;

/**
 * Delete the notifications of the caller's own actor (all of them when the
 * request names no types, else only the requested types). The response is
 * the unchanged preferences document, matching GetSummary's `prefs`.
 */
class MarkSeen extends Base
{
    public function process()
    {
        $types = $this->getProperty('types');
        if (is_string($types)) {
            $types = $types === '' || $types === 'all'
                ? []
                : array_map('trim', explode(',', $types));
        }
        $types = is_array($types) ? array_values(array_filter(array_map('strval', $types))) : [];

        try {
            AccountState::validateTypes($types);
        } catch (InvalidArgumentException) {
            return $this->failure($this->modx->lexicon('activitypub.account_err_type'));
        }

        $actor = $this->actor();
        if ($actor !== null) {
            (new Notifications($this->modx))->deleteForActor((int)$actor->get('id'), $types);
        }

        $prefs = (new AccountState($this->modx))->load($this->userId());

        return $this->success('', $prefs);
    }
}

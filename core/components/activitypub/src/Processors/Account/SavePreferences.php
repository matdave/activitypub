<?php

namespace MatDave\ActivityPub\Processors\Account;

use MatDave\ActivityPub\Utils\AccountState;
use InvalidArgumentException;

/**
 * Persist the per-type notification toggles of the logged-in user. The
 * request carries a JSON object of type => bool; unknown keys are refused, so
 * the stored shape cannot drift from the types the page reads.
 */
class SavePreferences extends Base
{
    public function process()
    {
        $types = $this->getProperty('types');
        if (is_string($types)) {
            $types = json_decode($types, true);
        }
        if (!is_array($types)) {
            return $this->failure($this->modx->lexicon('activitypub.account_err_prefs'));
        }

        try {
            $prefs = (new AccountState($this->modx))->saveTypes($this->userId(), $types);
        } catch (InvalidArgumentException) {
            return $this->failure($this->modx->lexicon('activitypub.account_err_type'));
        }

        return $this->success('', $prefs);
    }
}

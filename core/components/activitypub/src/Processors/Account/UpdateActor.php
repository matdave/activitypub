<?php

namespace MatDave\ActivityPub\Processors\Account;

use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Service;
use MODX\Revolution\modX;

/**
 * Update the editable profile fields of the caller's own actor. Ownership
 * comes from the logged-in user, never from the request: only the five
 * profile fields are read, so a forged id/user/username or key never changes
 * another actor or the row's identity. Username changes stay in Actor\Rename.
 */
class UpdateActor extends Base
{
    private const FULLNAME_MAX = 100;
    private const URL_MAX = 255;

    public function process()
    {
        $actor = $this->actor();
        if (!$actor instanceof Actor) {
            return $this->failure($this->modx->lexicon('activitypub.account.err_no_actor'));
        }
        if ($actor->isDeleted()) {
            return $this->failure($this->modx->lexicon('activitypub.account.err_deleted'));
        }

        $before = $actor->toArray('', true);

        $type = $this->getProperty('type', null);
        if ($type !== null) {
            $type = trim((string)$type);
            if ($type !== '' && !in_array($type, Service::ACTOR_TYPES, true)) {
                return $this->failure($this->modx->lexicon('activitypub.actor_err_type'));
            }
            if ($type !== '') {
                $actor->set('type', $type);
            }
        }

        $fullname = $this->getProperty('fullname', null);
        if ($fullname !== null) {
            $actor->set('fullname', mb_substr(trim((string)$fullname), 0, self::FULLNAME_MAX));
        }
        $profile = $this->getProperty('profile', null);
        if ($profile !== null) {
            $actor->set('profile', mb_substr(trim((string)$profile), 0, self::URL_MAX));
        }
        $icon = $this->getProperty('icon', null);
        if ($icon !== null) {
            $actor->set('icon', mb_substr(trim((string)$icon), 0, self::URL_MAX));
        }
        $manual = $this->getProperty('manuallyApprovesFollowers', null);
        if ($manual !== null) {
            $actor->set('manuallyApprovesFollowers', self::normalizeCheckbox($manual));
        }

        if (!$actor->save()) {
            $this->modx->log(
                modX::LOG_LEVEL_ERROR,
                'ActivityPub: unable to save the actor profile of user ' . $this->userId() . '.'
            );
            return $this->failure($this->modx->lexicon('activitypub.actor_err_save'));
        }

        $this->modx->logManagerAction('actor_update', Actor::class, (int)$actor->get('id'));
        $this->federateProfileChange($actor, $before);

        return $this->success(
            $this->modx->lexicon('activitypub.account.profile_saved'),
            GetSummary::actorSummary($this->modx, $actor)
        );
    }

    private function federateProfileChange(Actor $actor, array $before): void
    {
        $service = $this->modx->services->get('activitypub');
        if ($service instanceof Service) {
            $service->federateProfileChange($actor, $before);
            return;
        }
        $this->modx->log(
            modX::LOG_LEVEL_WARN,
            'ActivityPub: the activitypub service is unavailable, the profile update of actor ' . $actor->get('id') . ' is not federated.'
        );
    }

    private static function normalizeCheckbox(mixed $value): int
    {
        if (is_bool($value)) {
            return $value ? 1 : 0;
        }
        $normalized = strtolower(trim((string)$value));

        return in_array($normalized, ['1', 'true', 'on', 'yes'], true) ? 1 : 0;
    }
}

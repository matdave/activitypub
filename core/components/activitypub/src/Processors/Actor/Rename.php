<?php

namespace MatDave\ActivityPub\Processors\Actor;

use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Utils\Permissions;
use MODX\Revolution\Processors\Processor;

/**
 * Rename the username of an actor without changing its identity: the site
 * owner renames their own actor (activitypub_account) and an administrator
 * renames any actor (activitypub_actor_edit). The service writes the alias,
 * updates the row and federates the Update{Person}; this processor is the
 * gate and the error mapping.
 *
 * Deliberately not part of UpdateFromGrid: a rename retires a name and
 * federates, an ordinary grid save must never do either.
 */
class Rename extends Processor
{
    public $languageTopics = ['activitypub'];

    public function checkPermissions(): bool
    {
        if (empty($this->modx->user?->get('id'))) {
            return false;
        }
        return Permissions::has($this->modx, Permissions::ACCOUNT)
            || Permissions::has($this->modx, Permissions::ACTOR_EDIT);
    }

    public function process()
    {
        $actor = $this->resolveActor();
        if (!$actor instanceof Actor) {
            return $this->failure($this->modx->lexicon('activitypub.actor_rename_err_nfs'));
        }
        $service = $this->modx->services->get('activitypub');
        if (!$service instanceof Service) {
            return $this->failure($this->modx->lexicon('activitypub.actor_rename_err_service'));
        }

        $result = $service->renameActor($actor, (string)$this->getProperty('username', ''));
        if (empty($result['ok'])) {
            $error = (string)($result['error'] ?? 'save_failed');
            return $this->failure($this->modx->lexicon('activitypub.actor_rename_err_' . $error, [
                'max' => Service::USERNAME_MAX_LENGTH,
            ]));
        }

        $this->modx->logManagerAction('actor_rename', Actor::class, (int)$actor->get('id'));

        return $this->success(
            $this->modx->lexicon('activitypub.actor_rename_msg', [
                'username' => $result['username'],
                'old' => $result['alias'],
            ]),
            [
                'id' => (int)$actor->get('id'),
                'username' => $result['username'],
                'alias' => $result['alias'],
                'owner' => $result['owner'],
                'queued' => $result['queued'],
                'sent' => $result['sent'],
                'failed' => $result['failed'],
            ]
        );
    }
    /**
     * The actor to rename: the requested id for an administrator or the
     * owner, the caller's own actor when no id was sent. A foreign id is a
     * not-found refusal, never a hint that the actor exists.
     */
    private function resolveActor(): ?Actor
    {
        $actorId = (int)$this->getProperty('id');
        if ($actorId <= 0) {
            return Permissions::accountActor($this->modx);
        }
        $actor = $this->modx->getObject(Actor::class, ['id' => $actorId]);
        if (!$actor instanceof Actor) {
            return null;
        }
        if (Permissions::ownsActor($this->modx, $actorId) || Permissions::has($this->modx, Permissions::ACTOR_EDIT)) {
            return $actor;
        }
        return null;
    }
}

<?php

namespace MatDave\ActivityPub\Processors\Actor;

use MatDave\ActivityPub\Model\Activity;
use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Model\Follower;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Utils\Permissions;
use MODX\Revolution\modX;
use MODX\Revolution\Processors\Model\RemoveProcessor;

/**
 * The manager delete is a soft delete: the actor row is stamped with
 * deletedon, a Delete{Actor} goes out to its approved followers through the
 * delivery queue, and the row (with its private key and follower list) stays
 * until the queue drain in cli/deliver.php purges it. See
 * Service::deleteActor() and Service::purgeDeletedActors().
 *
 * A site whose ap_actor table predates the deletedon column keeps the old
 * hard delete: a manager action must never fail because the schema upgrade
 * has not run yet.
 */
class Remove extends RemoveProcessor
{
    public $classKey = Actor::class;
    public string $alias = 'Actor';
    public $languageTopics = ['activitypub'];
    public $objectType = 'activitypub.actor';

    private bool $softDelete = true;

    /** @var array<string, mixed> the delivery summary of the soft delete */
    private array $deletion = [];

    public function checkPermissions(): bool
    {
        return parent::checkPermissions()
            && !empty($this->modx->user?->get('id'))
            && Permissions::has($this->modx, Permissions::ACTOR_DELETE);
    }

    public function initialize()
    {
        $initialized = parent::initialize();
        if ($initialized !== true) {
            return $initialized;
        }
        // pre-upgrade: no deletedon column, keep the old destructive behaviour
        $service = $this->modx->services->has('activitypub')
            ? $this->modx->services->get('activitypub')
            : null;
        $this->softDelete = $service instanceof Service && $service->actorSoftDeleteReady();
        return true;
    }

    public function removeObject()
    {
        if (!$this->softDelete) {
            return parent::removeObject();
        }
        $service = $this->modx->services->get('activitypub');
        if (!$service instanceof Service) {
            return false;
        }
        // the actor row survives the request; the Delete is federated below
        $this->deletion = $service->deleteActor($this->object);
        // a delivery failure is retried by the cron worker; only a failed
        // soft-delete save fails the manager action
        return ($this->deletion['error'] ?? null) !== 'save_failed';
    }

    public function afterRemove(): bool
    {
        if (!$this->softDelete) {
            // the pre-upgrade hard delete keeps the old cascade
            $actorId = (int)$this->object->get('id');
            $this->removeRelated(Follower::class, $actorId);
            $this->removeRelated(Activity::class, $actorId);
            return true;
        }
        if (!empty($this->deletion['failed'])) {
            $this->modx->log(
                modX::LOG_LEVEL_WARN,
                'ActivityPub: ' . (int)$this->deletion['failed'] . ' Delete(s) of actor ' . (int)$this->object->get('id')
                . ' failed; the queued rows are retried by cli/deliver.php.'
            );
        }
        return true;
    }

    private function removeRelated(string $class, int $actorId): void
    {
        if ($this->modx->removeCollection($class, ['actor' => $actorId]) === false) {
            $this->modx->log(modX::LOG_LEVEL_ERROR, "ActivityPub: unable to remove the {$class} rows of actor {$actorId}.");
        }
    }
}

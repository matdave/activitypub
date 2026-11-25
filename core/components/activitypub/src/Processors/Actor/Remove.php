<?php

namespace MatDave\ActivityPub\Processors\Actor;

use MatDave\ActivityPub\Model\Activity;
use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Model\Follower;
use MODX\Revolution\modX;
use MODX\Revolution\Processors\Model\RemoveProcessor;

class Remove extends RemoveProcessor
{
    public $classKey = Actor::class;
    public string $alias = 'Actor';
    public $languageTopics = ['activitypub'];
    public $objectType = 'activitypub.actor';

    public function checkPermissions(): bool
    {
        return parent::checkPermissions() && !empty($this->modx->user?->get('id'));
    }

    public function afterRemove(): bool
    {
        // a removed actor takes its followers and its outbox history with it,
        // so no rows are left pointing at a gone actor id
        $actorId = (int)$this->object->get('id');
        $this->removeRelated(Follower::class, $actorId);
        $this->removeRelated(Activity::class, $actorId);
        return true;
    }

    private function removeRelated(string $class, int $actorId): void
    {
        if ($this->modx->removeCollection($class, ['actor' => $actorId]) === false) {
            $this->modx->log(modX::LOG_LEVEL_ERROR, "ActivityPub: unable to remove the {$class} rows of actor {$actorId}.");
        }
    }
}

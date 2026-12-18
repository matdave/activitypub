<?php

namespace MatDave\ActivityPub\Processors\Follower;

use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Model\Follower;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Utils\Notifications;
use MatDave\ActivityPub\Utils\Permissions;
use MODX\Revolution\Processors\Model\RemoveProcessor;
use MODX\Revolution\modX;

class Remove extends RemoveProcessor
{
    public $classKey = Follower::class;
    public string $alias = 'Follower';
    public $languageTopics = ['activitypub'];
    public $objectType = 'activitypub.follower';

    /**
     * An account-only caller may only remove a follower of their own actor.
     * The check runs before the remote notification and the delete, so a
     * foreign row is never mutated.
     */
    public function initialize()
    {
        $initialized = parent::initialize();
        if ($initialized !== true) {
            return $initialized;
        }

        $scope = Permissions::accountScope($this->modx, Permissions::REMOVE_FOLLOWERS);
        if ($scope !== null && ($scope <= 0 || (int)$this->object->get('actor') !== $scope)) {
            $this->object = null;
            return Permissions::denied($this->modx);
        }

        return true;
    }

    public function checkPermissions(): bool
    {
        return parent::checkPermissions()
            && !empty($this->modx->user?->get('id'))
            && (Permissions::has($this->modx, Permissions::REMOVE_FOLLOWERS)
                || Permissions::has($this->modx, Permissions::ACCOUNT));
    }

    public function beforeRemove(): bool
    {
        // the remote must hear about the removal before the row disappears:
        // an approved follower gets an Undo (the follow is over), a pending
        // one a Reject (the request was refused). Delivery failures are
        // logged where they happen and never block the local delete.
        $this->notifyRemote((int)$this->object->get('approved') === 1);
        return parent::beforeRemove();
    }

    public function afterRemove()
    {
        (new Notifications($this->modx))->deleteByFollowSource(
            (string)$this->object->get('user'),
            (int)$this->object->get('actor')
        );
        return parent::afterRemove();
    }

    private function notifyRemote(bool $approved): void
    {
        $type = $approved ? 'Undo' : 'Reject';
        try {
            $service = $this->modx->services->get('activitypub');
            if (!$service instanceof Service) {
                return;
            }
            $actor = $this->modx->getObject(Actor::class, ['id' => (int)$this->object->get('actor')]);
            if (!$actor instanceof Actor) {
                $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub: follower ' . $this->object->get('user') . ' references a missing actor, ' . $type . ' not sent.');
                return;
            }
            if ($approved) {
                $service->undoFollower($this->object, $actor);
            } else {
                $service->rejectFollower($this->object, $actor);
            }
        } catch (\Throwable $e) {
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub: unable to send the ' . $type . ' for follower ' . $this->object->get('user') . ': ' . $e->getMessage());
        }
    }
}

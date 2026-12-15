<?php

namespace MatDave\ActivityPub\Processors\Follower;

use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Model\Follower;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Utils\Permissions;
use MODX\Revolution\Processors\Model\UpdateProcessor;
use MODX\Revolution\modX;

class UpdateFromGrid extends UpdateProcessor
{
    use \MatDave\MODXPackage\Traits\Processors\UpdateFromGrid {
        initialize as initializeFromGrid;
    }

    public $classKey = Follower::class;
    public string $alias = 'Follower';
    public $languageTopics = ['activitypub'];
    public $objectType = 'activitypub.follower';

    /** approved before the update, captured in beforeSet before the request values are applied */
    private int $priorApproved = 0;

    /**
     * The grid trait sets the request fields and resolves the row; only then
     * can an account-only caller be checked against the row's actor. A row of
     * another actor is refused before anything is written.
     */
    public function initialize()
    {
        $initialized = $this->initializeFromGrid();
        if ($initialized !== true) {
            return $initialized;
        }

        $scope = Permissions::accountScope($this->modx, Permissions::AUTHORIZE_FOLLOWERS);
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
            && (Permissions::has($this->modx, Permissions::AUTHORIZE_FOLLOWERS)
                || Permissions::has($this->modx, Permissions::ACCOUNT));
    }

    public function beforeSet(): bool
    {
        $this->priorApproved = (int)$this->object->get('approved');
        // the approval toggle is the only editable field of a follower row
        foreach (['actor', 'user', 'createdon', 'id'] as $field) {
            $this->unsetProperty($field);
        }
        $this->setCheckbox('approved');

        return !$this->hasErrors();
    }

    public function afterSave(): bool
    {
        // the 0 -> 1 transition federates the Accept; on actors with
        // manuallyApprovesFollowers = 1 this approval is the only path to
        // approved = 1, so the Accept must go out here. Unapproving (1 -> 0)
        // federates an Undo so the remote actually stops following — a row
        // that reached approved = 1 had an Accept sent (or arrived before the
        // manual gate auto-accepted), either way the remote must be told.
        if ($this->priorApproved === 0 && (int)$this->object->get('approved') === 1) {
            $this->sendAccept();
        } elseif ($this->priorApproved === 1 && (int)$this->object->get('approved') === 0) {
            $this->sendUndo();
        }
        return parent::afterSave();
    }

    public function cleanup(): array
    {
        return $this->success('', $this->object);
    }

    private function sendAccept(): void
    {
        try {
            $service = $this->modx->services->get('activitypub');
            if (!$service instanceof Service) {
                return;
            }
            $actor = $this->modx->getObject(Actor::class, ['id' => (int)$this->object->get('actor')]);
            if (!$actor instanceof Actor) {
                $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub: follower ' . $this->object->get('user') . ' references a missing actor, Accept not sent.');
                return;
            }
            $service->acceptFollower($this->object, $actor);
        } catch (\Throwable $e) {
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub: unable to send the Accept for follower ' . $this->object->get('user') . ': ' . $e->getMessage());
        }
    }

    private function sendUndo(): void
    {
        try {
            $service = $this->modx->services->get('activitypub');
            if (!$service instanceof Service) {
                return;
            }
            $actor = $this->modx->getObject(Actor::class, ['id' => (int)$this->object->get('actor')]);
            if (!$actor instanceof Actor) {
                $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub: follower ' . $this->object->get('user') . ' references a missing actor, Undo not sent.');
                return;
            }
            $service->undoFollower($this->object, $actor);
        } catch (\Throwable $e) {
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub: unable to send the Undo for follower ' . $this->object->get('user') . ': ' . $e->getMessage());
        }
    }
}

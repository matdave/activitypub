<?php

namespace MatDave\ActivityPub\Processors\Outbound;

use MatDave\ActivityPub\Model\Outbound;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Utils\Permissions;
use MODX\Revolution\Processors\Processor;

/**
 * Retract a stored outbound Like/Boost (by row id): sends the federated
 * Undo. A failed Undo keeps the row and reports the failure.
 */
class Undo extends Processor
{
    public $languageTopics = ['activitypub'];

    public function checkPermissions(): bool
    {
        return parent::checkPermissions()
            && !empty($this->modx->user?->get('id'))
            && Permissions::has($this->modx, Permissions::PUBLISH);
    }

    public function process()
    {
        $row = $this->modx->getObject(Outbound::class, ['id' => (int)$this->getProperty('id')]);
        $scope = Permissions::ownOutboundScope($this->modx, $this->getProperty('own'));
        if (!$row || ($scope !== null && ($scope <= 0 || (int)$row->get('actor') !== $scope))) {
            return $this->failure($this->modx->lexicon('activitypub.remote_err_nfs'));
        }
        $actor = $this->modx->getObject(\MatDave\ActivityPub\Model\Actor::class, ['id' => (int)$row->get('actor')]);
        if (!$actor) {
            return $this->failure($this->modx->lexicon('activitypub.actor_err_nfs'));
        }
        $service = $this->modx->services->get('activitypub');
        if (!$service instanceof Service) {
            return $this->failure($this->modx->lexicon('activitypub.remote_err_not_ready'));
        }
        $result = $service->sendUndo($actor, (string)$row->get('type'), (string)$row->get('object'));
        if (empty($result['ok'])) {
            // the service errors are lexicon keys by contract
            return $this->failure($this->modx->lexicon('activitypub.remote_err_' . ($result['error'] ?? 'undo_failed')));
        }
        return $this->success();
    }
}

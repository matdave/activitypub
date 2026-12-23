<?php

namespace MatDave\ActivityPub\Processors\Outbound;

use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Utils\Permissions;
use MODX\Revolution\Processors\Processor;

/**
 * Send an outbound Like from the Remote tab. Announce (the Boost button)
 * extends this with its own Service call.
 */
class Like extends Processor
{
    public $languageTopics = ['activitypub'];

    protected function send(Service $service, Actor $actor, string $objectUrl): array
    {
        return $service->sendLike($actor, $objectUrl);
    }

    public function checkPermissions(): bool
    {
        return parent::checkPermissions()
            && !empty($this->modx->user?->get('id'))
            && Permissions::has($this->modx, Permissions::PUBLISH);
    }

    public function process()
    {
        $actorId = (int)$this->getProperty('actor');
        // own mode always acts as the caller's own actor
        $scope = Permissions::ownOutboundScope($this->modx, $this->getProperty('own'));
        if ($scope !== null) {
            $actorId = $scope;
        }
        $objectUrl = trim((string)$this->getProperty('object', ''));
        if ($actorId <= 0 || $objectUrl === '') {
            return $this->failure($this->modx->lexicon('activitypub.remote_err_input'));
        }
        $actor = $this->modx->getObject(Actor::class, ['id' => $actorId]);
        if (!$actor) {
            return $this->failure($this->modx->lexicon('activitypub.actor_err_nfs'));
        }
        $service = $this->modx->services->get('activitypub');
        if (!$service instanceof Service) {
            return $this->failure($this->modx->lexicon('activitypub.remote_err_not_ready'));
        }
        $result = $this->send($service, $actor, $objectUrl);
        if (empty($result['ok'])) {
            // the service errors are lexicon keys by contract
            return $this->failure($this->modx->lexicon('activitypub.remote_err_' . ($result['error'] ?? 'remote_unreachable')));
        }
        return $this->success('', ['object' => $objectUrl]);
    }
}

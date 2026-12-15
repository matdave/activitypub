<?php

namespace MatDave\ActivityPub\Processors\Activity;

use MatDave\ActivityPub\Model\Activity;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Utils\ActivityBuilder;
use MatDave\ActivityPub\Utils\Permissions;
use MODX\Revolution\Processors\Model\GetProcessor;

/**
 * The payload of one ap_activity row, for the manager's "View payload"
 * viewer. Delivery bytes were never persisted, so the document is rebuilt
 * through the same deterministic ActivityBuilder::buildActivity() pipeline
 * the public outbox and permalink endpoints serve — the manager labels it
 * "as served now", it is not a historical snapshot.
 */
class GetPayload extends GetProcessor
{
    public $classKey = Activity::class;
    public string $alias = 'Activity';
    public $languageTopics = ['activitypub'];
    public $objectType = 'activitypub.activity';

    /**
     * The ownership check runs after the row is resolved: an account-only
     * caller may only read a row of their own actor, whatever id the request
     * carried.
     */
    public function initialize()
    {
        $initialized = parent::initialize();
        if ($initialized !== true) {
            return $initialized;
        }

        $scope = Permissions::accountScope($this->modx, Permissions::VIEW_ACTIVITY);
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
            && (Permissions::has($this->modx, Permissions::VIEW_ACTIVITY)
                || Permissions::has($this->modx, Permissions::ACCOUNT));
    }

    public function cleanup()
    {
        $service = $this->modx->services->get('activitypub');
        if (!$service instanceof Service) {
            return $this->failure($this->modx->lexicon('activitypub.remote_err_not_ready'));
        }
        $actor = $this->object->getOne('Actor');
        if (!$actor) {
            return $this->failure($this->modx->lexicon('activitypub.activity_err_actor_missing'));
        }

        $resource = $this->object->getOne('Resource');

        $doc = (new ActivityBuilder($this->modx))->buildActivity(
            $this->object,
            $service->ownerUri($actor)
        );

        return $this->success('', [
            'id' => (int)$this->object->get('id'),
            'action' => (string)$this->object->get('action'),
            'type' => (string)$this->object->get('type'),
            'resource' => (int)$this->object->get('resource'),
            'resource_pagetitle' => $resource ? (string)$resource->get('pagetitle') : '',
            'createdon' => (string)$this->object->get('createdon'),
            'payload' => $doc,
        ]);
    }
}

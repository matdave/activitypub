<?php

namespace MatDave\ActivityPub\Processors\Activity;

use MatDave\ActivityPub\Model\Activity;
use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Model\Status;
use MatDave\ActivityPub\Processors\Status\GetList as StatusGetList;
use MatDave\ActivityPub\Utils\Permissions;
use MODX\Revolution\modResource;
use MODX\Revolution\Processors\Model\GetListProcessor;
use xPDO\Om\xPDOObject;

class GetList extends GetListProcessor
{
    use \MatDave\MODXPackage\Traits\Processors\GetList;

    public $classKey = Activity::class;
    public string $alias = 'Activity';
    public $languageTopics = ['activitypub'];
    public $defaultSortField = 'createdon';
    public $defaultSortDirection = 'DESC';

    public $leftJoin = [
        Actor::class => 'Actor',
        modResource::class => 'Resource',
        Status::class => 'Status',
    ];

    public $dynamicFilter = [
        'actor' => 'actor',
    ];

    /**
     * An account-only caller is pinned to the actor they own before any
     * request filter is read; the sentinel -1 matches no actor, so a caller
     * without an actor reads nothing instead of everything.
     */
    public function initialize()
    {
        $scope = Permissions::accountScope($this->modx, Permissions::VIEW_ACTIVITY);
        if ($scope !== null) {
            $this->setProperty('actor', $scope > 0 ? $scope : -1);
        }

        return parent::initialize();
    }

    public function prepareRow(xPDOObject $object)
    {
        $object = parent::prepareRow($object);
        unset($object['actor_privatekey']);
        // a status row has no resource title: serve a one-line excerpt of the
        // post instead, the full content stays out of the grid query
        $object['status_excerpt'] = StatusGetList::excerpt((string)($object['status_content'] ?? ''));
        unset($object['status_content']);
        return $object;
    }

    public function checkPermissions(): bool
    {
        return parent::checkPermissions()
            && !empty($this->modx->user?->get('id'))
            && (Permissions::has($this->modx, Permissions::VIEW_ACTIVITY)
                || Permissions::has($this->modx, Permissions::ACCOUNT));
    }
}

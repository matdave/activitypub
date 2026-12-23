<?php

namespace MatDave\ActivityPub\Processors\Outbound;

use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Model\Outbound;
use MatDave\ActivityPub\Utils\Permissions;
use MODX\Revolution\Processors\Model\GetListProcessor;
use xPDO\Om\xPDOObject;

class GetList extends GetListProcessor
{
    use \MatDave\MODXPackage\Traits\Processors\GetList;

    public $classKey = Outbound::class;
    public string $alias = 'Outbound';
    public $languageTopics = ['activitypub'];
    public $defaultSortField = 'createdon';
    public $defaultSortDirection = 'DESC';

    public $leftJoin = [
        Actor::class => 'Actor',
    ];

    public $dynamicFilter = [
        'type' => 'type',
        'query' => ['object:LIKE', 'OR:remoteactor:LIKE'],
        'actor' => 'actor',
    ];

    public function checkPermissions(): bool
    {
        return parent::checkPermissions()
            && !empty($this->modx->user?->get('id'))
            && Permissions::has($this->modx, Permissions::VIEW_OUTBOUND);
    }

    /**
     * `own=1` (the My ActivityPub page) pins the list to the caller's own
     * actor; -1 matches nothing when the caller has no actor.
     */
    public function initialize()
    {
        $scope = Permissions::ownOutboundScope($this->modx, $this->getProperty('own'));
        if ($scope !== null) {
            $this->setProperty('actor', $scope > 0 ? $scope : -1);
        }

        return parent::initialize();
    }

    public function prepareRow(xPDOObject $object)
    {
        $object = parent::prepareRow($object);
        // raw payloads stay out of grid responses; the Undo rebuilds them server-side
        unset($object['payload']);
        // the joined actor row is identity only: keep its username as
        // actorname, drop every joined column (the key material included)
        $object['actorname'] = $object['actor_username'] ?? '';
        foreach (array_keys($object) as $key) {
            if (str_starts_with((string)$key, 'actor_')) {
                unset($object[$key]);
            }
        }
        return $object;
    }
}

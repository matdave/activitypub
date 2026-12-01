<?php

namespace MatDave\ActivityPub\Processors\Inbound;

use MatDave\ActivityPub\Model\Inbound;
use MODX\Revolution\modResource;
use MODX\Revolution\Processors\Model\GetListProcessor;
use xPDO\Om\xPDOObject;

class GetList extends GetListProcessor
{
    use \MatDave\MODXPackage\Traits\Processors\GetList;

    public $classKey = Inbound::class;
    public string $alias = 'Inbound';
    public $languageTopics = ['activitypub'];
    public $defaultSortField = 'createdon';
    public $defaultSortDirection = 'DESC';

    public $leftJoin = [
        modResource::class => 'Resource',
    ];

    public $dynamicFilter = [
        'type' => 'type',
        'query' => ['actor:LIKE', 'OR:target:LIKE'],
        'resource' => 'resource',
    ];

    public function checkPermissions(): bool
    {
        return parent::checkPermissions() && !empty($this->modx->user?->get('id'));
    }

    public function prepareRow(xPDOObject $object)
    {
        $object = parent::prepareRow($object);
        // raw payloads stay out of grid responses; serve one via a Get processor when the UI needs it
        unset($object['payload']);
        return $object;
    }
}

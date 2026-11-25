<?php

namespace MatDave\ActivityPub\Processors\Follower;

use MatDave\ActivityPub\Model\Follower;
use MODX\Revolution\Processors\Model\GetListProcessor;

class GetList extends GetListProcessor
{
    use \MatDave\MODXPackage\Traits\Processors\GetList;

    public $classKey = Follower::class;
    public string $alias = 'Follower';
    public $languageTopics = ['activitypub'];
    public $defaultSortField = 'createdon';
    public $defaultSortDirection = 'DESC';

    public $dynamicFilter = [
        'actor' => 'actor',
        'query' => ['user:LIKE'],
    ];

    public function checkPermissions(): bool
    {
        return parent::checkPermissions() && !empty($this->modx->user?->get('id'));
    }
}

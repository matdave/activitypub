<?php

namespace MatDave\ActivityPub\Processors\Follower;

use MatDave\ActivityPub\Model\Follower;
use MODX\Revolution\Processors\Model\RemoveProcessor;

class Remove extends RemoveProcessor
{
    public $classKey = Follower::class;
    public string $alias = 'Follower';
    public $languageTopics = ['activitypub'];
    public $objectType = 'activitypub.follower';

    public function checkPermissions(): bool
    {
        return parent::checkPermissions() && !empty($this->modx->user?->get('id'));
    }
}

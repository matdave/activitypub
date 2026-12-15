<?php

namespace MatDave\ActivityPub\Processors\Activity;

use MatDave\ActivityPub\Model\Activity;
use MatDave\ActivityPub\Utils\Permissions;
use MODX\Revolution\Processors\Model\RemoveProcessor;

class Remove extends RemoveProcessor
{
    public $classKey = Activity::class;
    public string $alias = 'Activity';
    public $languageTopics = ['activitypub'];
    public $objectType = 'activitypub.activity';

    public function checkPermissions(): bool
    {
        return parent::checkPermissions()
            && !empty($this->modx->user?->get('id'))
            && Permissions::has($this->modx, Permissions::VIEW_ACTIVITY);
    }
}

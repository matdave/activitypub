<?php

namespace MatDave\ActivityPub\Processors\Inbound;

use MatDave\ActivityPub\Model\Inbound;
use MatDave\ActivityPub\Utils\Notifications;
use MatDave\ActivityPub\Utils\Permissions;
use MODX\Revolution\Processors\Model\RemoveProcessor;

class Remove extends RemoveProcessor
{
    public $classKey = Inbound::class;
    public string $alias = 'Inbound';
    public $languageTopics = ['activitypub'];
    public $objectType = 'activitypub.inbound';

    public function checkPermissions(): bool
    {
        return parent::checkPermissions()
            && !empty($this->modx->user?->get('id'))
            && Permissions::has($this->modx, Permissions::MODERATE_INBOUND);
    }

    public function afterRemove()
    {
        (new Notifications($this->modx))->deleteByInbound((int)$this->object->get('id'));
        return parent::afterRemove();
    }
}

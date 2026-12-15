<?php

namespace MatDave\ActivityPub\Processors\Outbound;

use MatDave\ActivityPub\Model\Outbound;
use MatDave\ActivityPub\Utils\Permissions;
use MODX\Revolution\Processors\Model\RemoveProcessor;

/**
 * Local-only removal of an outbound record: it deletes the ap_outbound row
 * (freeing the object for a re-like) and never federates anything — the
 * lexicon confirm texts say so.
 */
class Remove extends RemoveProcessor
{
    public $classKey = Outbound::class;
    public string $alias = 'Outbound';
    public $languageTopics = ['activitypub'];
    public $objectType = 'activitypub.outbound';

    public function checkPermissions(): bool
    {
        return parent::checkPermissions()
            && !empty($this->modx->user?->get('id'))
            && Permissions::has($this->modx, Permissions::PUBLISH);
    }
}

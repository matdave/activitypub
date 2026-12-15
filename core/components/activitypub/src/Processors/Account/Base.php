<?php

namespace MatDave\ActivityPub\Processors\Account;

use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Utils\Permissions;
use MODX\Revolution\Processors\Processor;

/**
 * The shared gate and actor resolution of the self-service processors. The
 * processors never accept an actor id from the request: the actor is always
 * the one owned by the logged-in user.
 */
abstract class Base extends Processor
{
    public $languageTopics = ['activitypub'];

    public function checkPermissions(): bool
    {
        return !empty($this->modx->user?->get('id'))
            && Permissions::has($this->modx, Permissions::ACCOUNT);
    }

    protected function userId(): int
    {
        return (int)($this->modx->user?->get('id') ?? 0);
    }

    protected function actor(): ?Actor
    {
        return Permissions::accountActor($this->modx);
    }
}

<?php

namespace MatDave\ActivityPub\Processors\Moderation;

use MatDave\ActivityPub\Processors\Account\Base;
use MatDave\ActivityPub\Utils\Permissions;

abstract class SelfService extends Base
{
    protected function ownActorId(): ?int
    {
        if (array_key_exists('actor', $this->properties) || array_key_exists('owner', $this->properties)) {
            return null;
        }
        $id = Permissions::accountActorId($this->modx);
        return $id !== null && $id > 0 ? $id : null;
    }
}
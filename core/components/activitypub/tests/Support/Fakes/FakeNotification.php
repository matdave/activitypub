<?php

namespace MatDave\ActivityPub\Tests\Support\Fakes;

use MatDave\ActivityPub\Model\Notification;
use MatDave\ActivityPub\Tests\Support\FakeModx;

class FakeNotification extends Notification
{
    use ArrayRow;

    protected function defaults(): array
    {
        return [
            'id' => null,
            'actor' => 0,
            'type' => '',
            'source' => '',
            'target' => '',
            'inbound' => null,
            'createdon' => 0,
        ];
    }

    protected function &store(): array
    {
        return $this->modx->notifications;
    }

    protected function idBase(): int
    {
        return 800;
    }
}

<?php

namespace MatDave\ActivityPub\Tests\Support\Fakes;

use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Tests\Support\FakeModx;

class FakeActor extends Actor
{
    use ArrayRow;

    protected function defaults(): array
    {
        return [
            'id' => null,
            'type' => 'Person',
            'user' => 0,
            'manuallyApprovesFollowers' => 0,
            'username' => '',
            'fullname' => '',
            'profile' => '',
            'icon' => '',
            'createdon' => 0,
            'privatekey' => '',
            'publickey' => '',
        ];
    }

    protected function &store(): array
    {
        return $this->modx->actors;
    }

    protected function idBase(): int
    {
        return 100;
    }
}

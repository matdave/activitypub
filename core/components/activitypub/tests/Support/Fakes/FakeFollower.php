<?php

namespace MatDave\ActivityPub\Tests\Support\Fakes;

use MatDave\ActivityPub\Model\Follower;
use MatDave\ActivityPub\Tests\Support\FakeModx;

class FakeFollower extends Follower
{
    use ArrayRow;

    protected function defaults(): array
    {
        return [
            'id' => null,
            'actor' => 0,
            'user' => '',
            'approved' => 0,
            'createdon' => 0,
        ];
    }

    protected function &store(): array
    {
        return $this->modx->followers;
    }

    protected function idBase(): int
    {
        return 300;
    }
}

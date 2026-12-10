<?php

namespace MatDave\ActivityPub\Tests\Support\Fakes;

use MatDave\ActivityPub\Model\Outbound;
use MatDave\ActivityPub\Tests\Support\FakeModx;

class FakeOutbound extends Outbound
{
    use ArrayRow;

    protected function defaults(): array
    {
        return [
            'id' => null,
            'actor' => 0,
            'type' => '',
            'object' => '',
            'remoteactor' => '',
            'payload' => '',
            'createdon' => 0,
        ];
    }

    protected function &store(): array
    {
        return $this->modx->outbounds;
    }

    protected function idBase(): int
    {
        return 500;
    }
}

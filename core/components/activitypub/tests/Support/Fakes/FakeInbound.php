<?php

namespace MatDave\ActivityPub\Tests\Support\Fakes;

use MatDave\ActivityPub\Model\Inbound;
use MatDave\ActivityPub\Tests\Support\FakeModx;

class FakeInbound extends Inbound
{
    use ArrayRow;

    protected function defaults(): array
    {
        return [
            'id' => null,
            'actor' => '',
            'type' => '',
            'remoteid' => null,
            'target' => null,
            'resource' => null,
            'status' => null,
            'approved' => 1,
            'payload' => '',
            'createdon' => 0,
        ];
    }

    protected function &store(): array
    {
        return $this->modx->inbounds;
    }

    protected function idBase(): int
    {
        return 400;
    }
}

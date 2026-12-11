<?php

namespace MatDave\ActivityPub\Tests\Support\Fakes;

use MatDave\ActivityPub\Model\Delivery;
use MatDave\ActivityPub\Tests\Support\FakeModx;

class FakeDelivery extends Delivery
{
    use ArrayRow;

    protected function defaults(): array
    {
        return [
            'id' => null,
            'activity' => null,
            'actor' => 0,
            'recipient' => '',
            'inbox' => '',
            'payload' => '',
            'status' => 'pending',
            'attempts' => 0,
            'nextattempt' => 0,
            'lockeduntil' => null,
            'laststatus' => null,
            'lasterror' => null,
            'createdon' => 0,
        ];
    }

    protected function &store(): array
    {
        return $this->modx->deliveries;
    }

    protected function idBase(): int
    {
        return 400;
    }
}

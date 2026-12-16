<?php

namespace MatDave\ActivityPub\Tests\Support\Fakes;

use MatDave\ActivityPub\Model\Crosspost;
use MatDave\ActivityPub\Tests\Support\FakeModx;

class FakeCrosspost extends Crosspost
{
    use ArrayRow;

    protected function defaults(): array
    {
        return [
            'id' => null,
            'actor' => 0,
            'service' => '',
            'kind' => '',
            'target' => 0,
            'action' => 'create',
            'remoteid' => null,
            'remoteurl' => null,
            'state' => 'pending',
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
        return $this->modx->crossposts;
    }

    protected function idBase(): int
    {
        return 800;
    }
}

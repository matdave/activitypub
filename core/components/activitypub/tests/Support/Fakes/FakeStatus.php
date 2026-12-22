<?php

namespace MatDave\ActivityPub\Tests\Support\Fakes;

use MatDave\ActivityPub\Model\Status;
use MatDave\ActivityPub\Tests\Support\FakeModx;

class FakeStatus extends Status
{
    use ArrayRow;

    protected function defaults(): array
    {
        return [
            'id' => null,
            'actor' => 0,
            'content' => '',
            'attachments' => null,
            'audience' => 'public',
            'createdon' => 0,
            'editedon' => null,
        ];
    }

    protected function &store(): array
    {
        return $this->modx->statuses;
    }

    protected function idBase(): int
    {
        return 700;
    }
}

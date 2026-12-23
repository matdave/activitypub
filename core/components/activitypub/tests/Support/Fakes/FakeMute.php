<?php

namespace MatDave\ActivityPub\Tests\Support\Fakes;

use MatDave\ActivityPub\Model\Mute;

class FakeMute extends Mute
{
    use ArrayRow;

    protected function defaults(): array
    {
        return ['id' => null, 'actor' => 0, 'remote' => '', 'createdon' => 0];
    }

    protected function &store(): array
    {
        return $this->modx->mutes;
    }

    protected function idBase(): int
    {
        return 800;
    }
}
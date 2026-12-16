<?php

namespace MatDave\ActivityPub\Tests\Support\Fakes;

use MatDave\ActivityPub\Model\ActorAlias;

class FakeActorAlias extends ActorAlias
{
    use ArrayRow;

    protected function defaults(): array
    {
        return [
            'id' => null,
            'actor' => 0,
            'username' => '',
            'createdon' => 0,
        ];
    }

    protected function &store(): array
    {
        return $this->modx->actorAliases;
    }

    protected function idBase(): int
    {
        return 900;
    }
}

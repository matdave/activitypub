<?php

namespace MatDave\ActivityPub\Tests\Support\Fakes;

/**
 * The actor with the magic property read the Outbox builds its query with
 * ($actor->id) — the ArrayRow fake answers through get().
 */
class MagicActor extends FakeActor
{
    public function __get($name)
    {
        return $this->get($name);
    }
}

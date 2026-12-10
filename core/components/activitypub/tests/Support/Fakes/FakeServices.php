<?php

namespace MatDave\ActivityPub\Tests\Support\Fakes;

class FakeServices
{
    public array $items = [];

    public function get($id)
    {
        return $this->items[$id] ?? null;
    }

    public function has($id)
    {
        return isset($this->items[$id]);
    }
}

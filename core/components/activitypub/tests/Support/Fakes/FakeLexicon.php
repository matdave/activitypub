<?php

namespace MatDave\ActivityPub\Tests\Support\Fakes;

class FakeLexicon
{
    public array $loaded = [];

    public function load(...$args)
    {
        foreach ($args as $arg) {
            $this->loaded[] = $arg;
        }
        return true;
    }

    public function process($key, $params = [], $language = '')
    {
        return $key;
    }
}

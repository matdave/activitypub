<?php

namespace MatDave\ActivityPub\Tests\Support\Fakes;

use DI\FactoryInterface;

class FakeFactory implements FactoryInterface
{
    public function make(string $name, array $parameters = []): mixed
    {
        return new $name();
    }
}

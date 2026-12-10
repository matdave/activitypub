<?php

namespace MatDave\ActivityPub\Tests\Support\Fakes;

use MODX\Revolution\modUser;

class FakeUser extends modUser
{
    public array $data;

    public function __construct(array $data = [])
    {
        $this->data = $data + ['id' => null, 'username' => ''];
    }

    public function get($k, $format = null, $formatTemplate = null)
    {
        return $this->data[$k] ?? null;
    }
}

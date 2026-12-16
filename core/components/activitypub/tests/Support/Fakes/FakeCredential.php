<?php

namespace MatDave\ActivityPub\Tests\Support\Fakes;

use MatDave\ActivityPub\Model\Credential;
use MatDave\ActivityPub\Tests\Support\FakeModx;

class FakeCredential extends Credential
{
    use ArrayRow;

    protected function defaults(): array
    {
        return [
            'id' => null,
            'actor' => 0,
            'service' => '',
            'secret' => '',
            'meta' => '',
            'verifiedon' => null,
            'createdon' => 0,
        ];
    }

    protected function &store(): array
    {
        return $this->modx->credentials;
    }

    protected function idBase(): int
    {
        return 600;
    }
}

<?php

namespace MatDave\ActivityPub\Tests\Support\Fakes;

use MatDave\ActivityPub\Tests\Support\FakeModx;
use MODX\Revolution\modUserSetting;

class FakeUserSetting extends modUserSetting
{
    use ArrayRow;

    protected function defaults(): array
    {
        return [
            'user' => 0,
            'key' => '',
            'value' => '',
            'xtype' => 'textfield',
            'namespace' => 'core',
            'area' => '',
        ];
    }

    protected function &store(): array
    {
        return $this->modx->userSettings;
    }

    protected function idBase(): int
    {
        return 700;
    }
}

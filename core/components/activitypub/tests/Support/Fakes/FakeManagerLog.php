<?php

namespace MatDave\ActivityPub\Tests\Support\Fakes;

/**
 * The manager action log (modManagerLog): the real Update/Remove processors
 * write one on every save. Kept in its own store so a test can count the
 * manager actions a grid run produced.
 */
class FakeManagerLog
{
    use ArrayRow;

    protected function defaults(): array
    {
        return ['id' => null, 'user' => 0, 'occurred' => '', 'action' => '', 'classKey' => '', 'item' => ''];
    }

    protected function &store(): array
    {
        return $this->modx->managerLogs;
    }

    protected function idBase(): int
    {
        return 600;
    }
}

<?php

namespace MatDave\ActivityPub\Tests\Support\Fakes;

use MatDave\ActivityPub\Model\ResourceData;
use MatDave\ActivityPub\Tests\Support\FakeModx;

/**
 * Unlike the other row stores, ap_resource is keyed by resource id —
 * both the save and the remove address the row of a resource.
 */
class FakeResourceData extends ResourceData
{
    use ArrayRow;

    protected function defaults(): array
    {
        return [
            'id' => null,
            'resource' => 0,
            'exclude' => 0,
            'audience' => 'public',
            'hashtags' => '[]',
            'createdon' => 0,
        ];
    }

    protected function &store(): array
    {
        return $this->modx->resourceData;
    }

    protected function idBase(): int
    {
        return 1;
    }

    protected function storeKey(): int|string|null
    {
        return (int)$this->data['resource'];
    }
}

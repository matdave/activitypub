<?php

namespace MatDave\ActivityPub\Tests\Support\Fakes;

use MODX\Revolution\modResource;

class FakeResource extends modResource
{
    public array $data;
    /** An accessible property, so the magic getter never runs on the fake. */
    public $context_key = 'web';

    public function __construct(array $data = [])
    {
        $this->data = $data + $this->defaults();
    }

    protected function defaults(): array
    {
        return [
            'id' => null,
            'pagetitle' => '',
            'description' => '',
            'content' => '',
            'published' => 0,
            'deleted' => 0,
            'publishedon' => 0,
            'editedon' => 0,
            'createdby' => 0,
            'template' => 0,
            'alias' => '',
        ];
    }

    public function set($k, $v = null, $vType = '')
    {
        $this->data[$k] = $v;
        return $this;
    }

    public function get($k, $format = null, $formatTemplate = null)
    {
        return $this->data[$k] ?? null;
    }

    /** Pinned: the volatile render must not leak into the assertions. */
    public function parseContent($data = [])
    {
        return (string)($this->data['content'] ?? 'PARSED-CONTENT');
    }
}

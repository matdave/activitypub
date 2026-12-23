<?php

namespace MatDave\ActivityPub\Tests\Support\Fakes;

use MatDave\ActivityPub\Model\Activity;
use MatDave\ActivityPub\Tests\Support\FakeModx;

class FakeActivity extends Activity
{
    use ArrayRow;

    /**
     * Pin for parseContent(): the harnesses pin the volatile render, the
     * default derives from the resource id like the majority of them.
     */
    public ?string $pinnedContent = null;

    protected function defaults(): array
    {
        return [
            'id' => null,
            'sensitive' => 0,
            'public' => 0,
            'to' => null,
            'cc' => null,
            'inReplyTo' => null,
            'action' => null,
            'type' => null,
            'resource' => 0,
            'status' => null,
            'actor' => 0,
            'createdon' => 0,
            'contenthash' => null,
            'approved' => 1,
            'snapshot' => null,
        ];
    }

    protected function &store(): array
    {
        return $this->modx->activities;
    }

    protected function idBase(): int
    {
        return 200;
    }

    /**
     * Relations resolve by primary key, never by array index: a lookup for
     * resource, status or actor 0 must not return the first stored row.
     */
    public function getOne($alias, $criteria = null, $cacheFlag = true)
    {
        $field = match ($alias) {
            'Resource' => 'resource',
            'Status' => 'status',
            'Actor' => 'actor',
            default => 'id',
        };
        $id = (int)$this->get($field);
        if ($id === 0) {
            return null;
        }
        $store = match ($alias) {
            'Resource' => $this->modx->resources,
            'Status' => $this->modx->statuses,
            'Actor' => $this->modx->actors,
            default => [],
        };
        foreach ($store as $row) {
            if ((int)$row->get('id') === $id) {
                return $row;
            }
        }
        return null;
    }

    /** Pinned: the harnesses compare both sides against the same stamp. */
    public function formatTime(string $date): string
    {
        return 'ISO(' . $date . ')';
    }

    /** Pinned: the volatile render must not leak into the assertions. */
    public function parseContent(): string
    {
        return $this->pinnedContent ?? 'CONTENT-' . $this->get('resource');
    }
}

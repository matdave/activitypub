<?php

namespace MatDave\ActivityPub\Tests\Support\Fakes;

/**
 * A fluent no-op query: every builder method returns itself and prepare()
 * yields a statement that reads as empty (no rows, count 0). Covers the
 * grouped-count query shape the post collections build, without any SQL.
 */
class FakeCountQuery
{
    public function where($conditions, $conjunction = 'AND')
    {
        return $this;
    }

    public function orCondition($conditions)
    {
        return $this;
    }

    public function groupby($column, $direction = '')
    {
        return $this;
    }

    public function select($columns)
    {
        return $this;
    }

    public function sortby($column, $direction = 'ASC')
    {
        return $this;
    }

    public function limit($limit, $offset = 0)
    {
        return $this;
    }

    public function prepare($bindings = [], $byValue = true, $cacheFlag = null)
    {
        return new FakeCountStatement();
    }
}

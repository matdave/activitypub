<?php

namespace MatDave\ActivityPub\Tests\Support;

/**
 * The statement ConditionQuery::prepare() yields: the grouped inbound-count
 * rows in order, then false — the shape InboundCounts::forPosts() consumes.
 */
class ConditionStatement
{
    private array $rows;
    private int $cursor = 0;

    public function __construct(array $rows = [])
    {
        $this->rows = $rows;
    }

    public function execute(): bool
    {
        return true;
    }

    public function fetch($mode = null)
    {
        return $this->rows[$this->cursor++] ?? false;
    }
}

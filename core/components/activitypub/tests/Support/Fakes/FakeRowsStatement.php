<?php

namespace MatDave\ActivityPub\Tests\Support\Fakes;

/**
 * The statement of a FakeRowsQuery: it iterates the prepared group rows
 * once, like a real PDO statement over a grouped aggregate.
 */
class FakeRowsStatement
{
    /** @var array<int, array<string, mixed>> */
    private array $rows;
    private int $cursor = 0;

    /** @param array<int, array<string, mixed>> $rows */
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
        if (!isset($this->rows[$this->cursor])) {
            return false;
        }
        return $this->rows[$this->cursor++];
    }

    public function fetchColumn()
    {
        return $this->rows[0]['total'] ?? 0;
    }
}

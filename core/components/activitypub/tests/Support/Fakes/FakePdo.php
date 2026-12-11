<?php

namespace MatDave\ActivityPub\Tests\Support\Fakes;

use MatDave\ActivityPub\Tests\Support\FakeModx;

/**
 * Stands in for the real PDO: ERRMODE_SILENT semantics, so query() returns a
 * truthy statement for an existing table and false for a missing one. Reads
 * the owner's table list, so a test can flip it like the install resolver
 * creating the tables mid-test.
 */
class FakePdo
{
    public int $probes = 0;

    /**
     * When set, SHOW COLUMNS probes answer from this list (the pre-upgrade
     * column set); null means "every column of an existing table".
     *
     * @var string[]|null
     */
    public ?array $existingColumns = null;

    public function __construct(private FakeModx $modx) {}

    public function query($sql)
    {
        $this->probes++;
        if (preg_match('/^SHOW COLUMNS FROM `([^`]+)` LIKE \'([^\']+)\'/i', trim((string)$sql), $m)) {
            if (!in_array($m[1], $this->modx->existingTables, true)) {
                return false;
            }
            if ($this->existingColumns === null) {
                return new \stdClass();
            }
            return in_array($m[2], $this->existingColumns, true)
                ? new FakeColumnStatement($m[2]) : false;
        }
        return preg_match('/FROM `([^`]+)`/', $sql, $m) && in_array($m[1], $this->modx->existingTables, true)
            ? new \stdClass() : false;
    }
}

/**
 * The one-row column statement of a SHOW COLUMNS probe.
 */
final class FakeColumnStatement
{
    public function __construct(private string $column) {}

    public function fetchColumn()
    {
        return $this->column;
    }
}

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

    public function __construct(private FakeModx $modx) {}

    public function query($sql)
    {
        $this->probes++;
        return preg_match('/FROM `([^`]+)`/', $sql, $m) && in_array($m[1], $this->modx->existingTables, true)
            ? new \stdClass() : false;
    }
}

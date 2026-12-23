<?php

namespace MatDave\ActivityPub\Tests\Support\Fakes;

use MatDave\ActivityPub\Model\Mute;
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
    public bool $failMuteRead = false;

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
        if ($this->existingColumns !== null && preg_match('/^SELECT `(approved|snapshot)` FROM `([^`]+)`/i', trim((string)$sql), $m)
            && !in_array($m[1], $this->existingColumns, true)) {
            return false;
        }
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

    public function prepare($sql)
    {
        if ($this->failMuteRead || !in_array('modx_ap_mute', $this->modx->existingTables, true)) {
            return false;
        }
        if ($this->modx instanceof QueryApplyingModx) {
            $this->modx->queries[] = ['select', 'mute', null];
        }
        return new FakeMuteStatement($this->modx);
    }
}

final class FakeMuteStatement
{
    private array $remotes = [];

    public function __construct(private FakeModx $modx) {}

    public function execute(array $params): bool
    {
        foreach ($this->modx->rowsFor(Mute::class) as $mute) {
            if ((int)$mute->get('actor') === (int)$params[0]) {
                $this->remotes[] = (string)$mute->get('remote');
            }
        }
        return true;
    }

    public function fetchColumn()
    {
        return $this->remotes === [] ? false : array_shift($this->remotes);
    }

    public function errorCode(): string
    {
        return '00000';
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

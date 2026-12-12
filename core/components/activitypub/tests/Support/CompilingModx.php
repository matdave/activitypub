<?php

namespace MatDave\ActivityPub\Tests\Support;

use MatDave\ActivityPub\Model\Actor;

/**
 * The FakeModx whose newQuery() hands out the real (offline-compiling) xPDO
 * query builder, so a controller's query construction is checked as SQL
 * instead of being evaluated in PHP. getCount()/getIterator() compile the
 * query and answer from the seeded rows.
 */
final class CompilingModx extends FakeModx
{
    public $version = ['full_version' => '3.1.0'];

    public SqlMetadata $metadata;

    /** @var string[] every compiled statement, in order */
    public array $compiledQueries = [];

    /** @var object[] the rows the deleted-actor probe of NodeInfo returns */
    public array $deletedActorRows = [];

    /** @var int[] the answers getCount() gives for compiled queries */
    public array $counts = [];

    /** @var CompiledQuery[] every query handed out by newQuery() */
    public array $queries = [];

    public function __construct(array $config = [])
    {
        parent::__construct($config);
        $this->metadata = new SqlMetadata();
        $this->metadata->recorder = $this;
    }

    public function getSelectColumns($className, $tableAlias = '', $columnPrefix = '', $columns = [], $exclude = false)
    {
        return ['*'];
    }

    public function newQuery($class, $criteria = null, $cacheFlag = true)
    {
        $query = CompiledSql::query((string)$class, $this->metadata);
        $this->queries[] = $query;
        return $query;
    }

    public function record(string $sql): void
    {
        $this->compiledQueries[] = $sql;
    }

    public function getCount($className, $criteria = null)
    {
        if ($criteria instanceof CompiledQuery) {
            $this->record(CompiledSql::render($criteria));
            return $this->counts === [] ? 0 : array_shift($this->counts);
        }
        return parent::getCount($className, $criteria);
    }

    public function getIterator($className, $criteria = null, $cacheFlag = true)
    {
        if ($criteria instanceof CompiledQuery) {
            $this->record(CompiledSql::render($criteria));
            return new \ArrayIterator([]);
        }
        if (is_a((string)$className, Actor::class, true) && $this->deletedActorRows !== []) {
            return new \ArrayIterator($this->deletedActorRows);
        }
        return parent::getIterator($className, $criteria, $cacheFlag);
    }
}

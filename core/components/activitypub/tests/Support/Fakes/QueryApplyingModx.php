<?php

namespace MatDave\ActivityPub\Tests\Support\Fakes;

use MatDave\ActivityPub\Model\Inbound;
use MatDave\ActivityPub\Tests\Support\FakeModx;

/**
 * A FakeModx whose newQuery() returns the condition-applying FakeRowsQuery,
 * for the harnesses whose behavior depends on the query result (the inbox
 * GET collections and the outbox page). Everything else — row stores,
 * criteria matching, logging — is the base FakeModx.
 *
 * Every getCount/getIterator call and every prepared grouped query is
 * recorded in $queries, so a test can count the queries a page costs.
 */
class QueryApplyingModx extends FakeModx
{
    /** Every query the controllers ran, as [kind, ...]. */
    public array $queries = [];

    /** Hand out queries whose prepare() only returns the statement. */
    public bool $prepareReturnsOnly = false;

    public function newQuery($className, $criteria = null, $cacheFlag = true)
    {
        $query = new FakeRowsQuery();
        $query->modx = $this;
        $query->prepareReturnsOnly = $this->prepareReturnsOnly;
        return $query;
    }

    /** A readable name for the queried class. */
    private static function kind($className): string
    {
        return match (true) {
            is_a((string)$className, Inbound::class, true) => 'inbound',
            is_a((string)$className, \MatDave\ActivityPub\Model\Follower::class, true) => 'follower',
            is_a((string)$className, \MatDave\ActivityPub\Model\Notification::class, true) => 'notification',
            is_a((string)$className, \MatDave\ActivityPub\Model\Activity::class, true) => 'activity',
            is_a((string)$className, \MatDave\ActivityPub\Model\ResourceData::class, true) => 'resourceData',
            is_a((string)$className, \MODX\Revolution\modResource::class, true) => 'resource',
            is_a((string)$className, \MatDave\ActivityPub\Model\Actor::class, true) => 'actor',
            default => (string)$className,
        };
    }

    public function getCount($className, $criteria = null)
    {
        $this->queries[] = ['count', self::kind($className), is_array($criteria) ? $criteria : null];
        if ($criteria instanceof FakeRowsQuery) {
            return count(array_filter($this->rowsFor((string)$className), fn($row) => $criteria->matches($row)));
        }
        return parent::getCount($className, $criteria);
    }

    public function getObject($className, $criteria = null, $cacheFlag = true)
    {
        if ($criteria instanceof FakeRowsQuery) {
            foreach ($criteria->apply($this->rowsFor((string)$className)) as $row) {
                return $row;
            }
            return null;
        }
        return parent::getObject($className, $criteria, $cacheFlag);
    }

    public function getIterator($className, $criteria = null, $cacheFlag = true)
    {
        $this->queries[] = [
            'select',
            self::kind($className),
            $criteria instanceof FakeRowsQuery ? $criteria->calls : null,
        ];
        if ($criteria instanceof FakeRowsQuery) {
            return new \ArrayIterator($criteria->apply($this->rowsFor((string)$className)));
        }
        // an unfiltered scan returns every row (the base fake matches nothing
        // on null), the shape the Mentions local-actor fallback uses
        if ($criteria === null) {
            return new \ArrayIterator(array_values($this->rowsFor((string)$className)));
        }
        return parent::getIterator($className, $criteria, $cacheFlag);
    }

    /** The number of grouped count queries the controllers ran. */
    public function groupedQueries(): int
    {
        return count(array_filter($this->queries, fn($q) => $q[0] === 'grouped'));
    }
}

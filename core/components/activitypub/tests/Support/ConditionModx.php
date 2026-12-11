<?php

namespace MatDave\ActivityPub\Tests\Support;

use MODX\Revolution\modResource;
use MODX\Revolution\modUser;

/**
 * The FakeModx of the query-evaluating tests: the object/criteria dispatch
 * of the base fake, plus the real query shape (conditions, joins, sort,
 * limit evaluated in PHP by ConditionQuery) the GetList processors, the
 * manager Remove processors and the Service/ActivityBuilder lookups build.
 *
 * Everything else is inherited from FakeModx; the divergences of the harness
 * families are parameters:
 * - $joinResolvers     the joined row per "queryingClass|alias" (a closure
 *                      over the stores);
 * - $permissions       the hasPermission() answers (default true);
 * - $managerActions    every logManagerAction() call, for the manager actions
 *                      the real processors write.
 */
class ConditionModx extends FakeModx
{
    /** joined column resolvers, keyed by "queryingClass|alias" */
    public array $joinResolvers = [];

    /** every newQuery() call, in order — the query-budget assertions read it */
    public array $queries = [];

    public ?ConditionQuery $lastQuery = null;

    /** Hand out queries whose prepare() only returns the statement. */
    public bool $prepareReturnsOnly = false;

    public array $managerActions = [];

    /** the hasPermission() answers, defaulting to allowed */
    public array $permissions = [];

    /** @var FakeUser|null the logged-in manager user */
    public $user = null;

    /** the joined modUserProfile rows of the user combo resolvers */
    public array $profiles = [];

    public function getOption($key, $options = null, $default = null, $skipEmpty = false)
    {
        if ($options !== null && array_key_exists($key, $options)) {
            return $options[$key];
        }
        return $this->config[$key] ?? $default;
    }

    public function hasPermission($pm)
    {
        return $this->permissions[$pm] ?? true;
    }

    public function logManagerAction($action, $class_key, $item, $userId = null)
    {
        $this->managerActions[] = [$action, $class_key, $item];
        parent::logManagerAction($action, $class_key, $item, $userId);
    }

    public function getSelectColumns($className, $tableAlias = '', $columnPrefix = '', $columns = [], $exclude = false)
    {
        return $columns !== [] ? $columns : ['*'];
    }

    public function newQuery($class, $criteria = null, $cacheFlag = true)
    {
        $q = new ConditionQuery();
        $q->modx = $this;
        $q->class = is_string($class) ? $class : null;
        $q->prepareReturnsOnly = $this->prepareReturnsOnly;
        $this->lastQuery = $q;
        $this->queries[] = $q;
        return $q;
    }

    public function getIterator($className, $criteria = null, $cacheFlag = true)
    {
        if ($criteria instanceof ConditionQuery) {
            return new \ArrayIterator($criteria->apply($this->rowsFor((string)$className)));
        }
        return parent::getIterator($className, $criteria, $cacheFlag);
    }

    public function getCount($className, $criteria = null)
    {
        if ($criteria instanceof ConditionQuery) {
            return count($criteria->apply($this->rowsFor((string)$className)));
        }
        return parent::getCount($className, $criteria);
    }

    public function getCollection($className, $criteria = null, $cacheFlag = true)
    {
        if ($criteria instanceof ConditionQuery) {
            return $criteria->apply($this->rowsFor((string)$className));
        }
        if (is_array($criteria)) {
            return array_values(array_filter($this->rowsFor((string)$className), fn ($row) => $this->matchesCriteria($row, $criteria)));
        }
        return $this->rowsFor((string)$className);
    }

    /**
     * The mass removal the manager Remove processors cascade with: the
     * matched rows are dropped and the store re-indexed, the count returned
     * (the same replace-and-count the harnesses drove).
     */
    public function removeCollection($className, $criteria)
    {
        $kept = [];
        $removed = 0;
        foreach ($this->rowsFor((string)$className) as $row) {
            if (is_object($row) && ($criteria === null || $this->matchesCriteria($row, $criteria))) {
                $removed++;
                continue;
            }
            $kept[] = $row;
        }
        $store = &$this->storeRef((string)$className);
        $store = $kept;
        return $removed;
    }

    /** The backing store of a model class, by reference. */
    protected function &storeRef(string $className): array
    {
        foreach (FakeModx::STORES as $class => $store) {
            if (is_a($className, $class, true)) {
                return $this->{$store};
            }
        }
        $empty = [];
        return $empty;
    }
}

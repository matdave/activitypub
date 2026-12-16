<?php

namespace MatDave\ActivityPub\Tests\Support;

use xPDO\Om\xPDOQuery;

/**
 * The evaluating xPDOQuery double of the PHPUnit suite: where the base
 * suite's FakeCountQuery reads as empty, this one captures the query shape
 * (conditions, sort, limit, joins) and evaluates it in PHP over the modX
 * row stores, so the GetList processors, the latestContentHash lookup and
 * the tags/canonical queries of ActivityBuilder behave like the real SQL.
 *
 * Lifted from the FakeQuery copies of the ap_phase5a_test.php and
 * ap_payload_view_test.php harnesses; the join resolution is parameterized
 * through the owning modX's joinResolvers map (ConditionModx).
 */
class ConditionQuery extends xPDOQuery
{
    public ?FakeModx $modx = null;
    public ?string $class = null;
    /** @var array<int, array{conj: string, conds: array}> every where() call, in order */
    public array $calls = [];
    public array $joins = [];
    public array $selects = [];
    public array $groups = [];
    public ?string $sortedBy = null;
    public string $sortdir = 'ASC';
    public int $limitRows = 0;
    public int $offsetRows = 0;
    // the parent declares no type on $stmt, so this one cannot either
    public $stmt = null;
    /** When true, prepare() returns the statement without exposing it as $stmt. */
    public bool $prepareReturnsOnly = false;

    // the real constructor needs a configured xPDO (loadClass, table maps);
    // this double never touches SQL, so the parent is not called
    public function __construct(?FakeModx $modx = null)
    {
        $this->modx = $modx;
    }

    public function construct(): bool
    {
        return true;
    }

    public function where($conditions = '', $conjunction = 'AND', $binding = null, $condGroup = 0)
    {
        if ($conditions === []) {
            return $this;
        }
        $flat = [];
        foreach ((array)$conditions as $key => $value) {
            // only numeric-keyed entries are nested groups; an array value
            // under a named key (e.g. 'actor:IN' => [1]) is one condition
            if (is_int($key) && is_array($value)) {
                $this->where($value, $conjunction);
            } else {
                $flat[$key] = $value;
            }
        }
        if ($flat !== []) {
            $this->calls[] = ['conj' => $conjunction, 'conds' => $flat];
        }
        return $this;
    }

    public function orCondition($conditions, $binding = null, $group = 0)
    {
        return $this->where($conditions, 'OR');
    }

    public function leftJoin($class, $alias = '', $conditions = [], $conjunction = 'AND', $binding = null, $condGroup = 0)
    {
        $this->joins[$alias] = $class;
        return $this;
    }

    public function sortby($column, $direction = 'ASC')
    {
        if (is_array($column)) {
            $column = $column[0] ?? null;
        }
        $this->sortedBy = $column;
        $this->sortdir = $direction;
        return $this;
    }

    public function limit($limit, $offset = 0)
    {
        $this->limitRows = (int)$limit;
        $this->offsetRows = (int)$offset;
        return $this;
    }

    public function select($columns = '*')
    {
        $this->selects = is_array($columns) ? array_merge($this->selects, (array)$columns) : [$columns];
        return $this;
    }

    public function groupby($column, $direction = '')
    {
        $this->groups[] = $column;
        return $this;
    }

    /**
     * The rows the query selects: joins resolved, conditions/sort/limit
     * evaluated in PHP.
     */
    public function apply(array $rows): array
    {
        $kept = [];
        foreach ($rows as $row) {
            $joined = [];
            foreach ($this->joins as $alias => $class) {
                $resolver = $this->modx?->joinResolvers[$this->class . '|' . $alias] ?? null;
                $related = $resolver ? $resolver($row) : null;
                $joined[$alias] = $related;
                if ($related !== null) {
                    // the suite's row fakes carry their columns in a public
                    // $data array; the real xPDOObject::toArray() would need
                    // a configured xPDO
                    $values = is_array($related->data ?? null) ? $related->data : $related->toArray();
                    foreach ($values as $k => $v) {
                        $row->data[strtolower($alias) . '_' . $k] = $v;
                    }
                }
            }
            if ($this->matches($row, $joined)) {
                $kept[] = $row;
            }
        }
        if ($this->sortedBy !== null) {
            $column = $this->sortedBy;
            usort($kept, function ($a, $b) use ($column) {
                $cmp = $a->get($column) <=> $b->get($column);
                if ($cmp === 0) {
                    $cmp = $a->get('id') <=> $b->get('id');
                }
                return $this->sortdir === 'DESC' ? -$cmp : $cmp;
            });
        }
        return $this->limitRows > 0 ? array_slice($kept, $this->offsetRows, $this->limitRows) : array_slice($kept, $this->offsetRows);
    }

    public function matches($row, array $joined = []): bool
    {
        $keep = null;
        foreach ($this->calls as $call) {
            $result = self::evalGroup($row, $call['conds'], $joined);
            $keep = $keep === null ? $result : ($call['conj'] === 'OR' ? ($keep || $result) : ($keep && $result));
        }
        return $keep === null ? true : $keep;
    }

    private static function evalGroup($row, array $conds, array $joined): bool
    {
        $keep = null;
        foreach ($conds as $key => $value) {
            [$conj, $field, $op] = self::parseKey((string)$key);
            $result = self::match($row, $field, $op, $value, $joined);
            $keep = $keep === null ? $result : ($conj === 'OR' ? ($keep || $result) : ($keep && $result));
        }
        return (bool)$keep;
    }

    /** A dotted field (Actor.id) reads through the joined row. */
    private static function valueOf($row, string $field, array $joined)
    {
        if (str_contains($field, '.')) {
            [$alias, $col] = explode('.', $field, 2);
            $related = $joined[$alias] ?? null;
            return $related === null ? null : $related->get($col);
        }
        return $row->get($field);
    }

    /** @return array{0: string, 1: string, 2: string} conjunction, field, operator */
    private static function parseKey(string $key): array
    {
        $parts = explode(':', $key);
        if (count($parts) === 3) {
            return [strtoupper($parts[0]), $parts[1], strtoupper($parts[2])];
        }
        if (count($parts) === 2) {
            return ['AND', $parts[0], strtoupper($parts[1])];
        }
        return ['AND', $parts[0], '='];
    }

    private static function match($row, string $field, string $op, $value, array $joined = []): bool
    {
        $actual = self::valueOf($row, $field, $joined);
        if (!str_contains($field, '.') && FakeModx::columnIsCaseInsensitive($row, $field)) {
            // the *_ci column folds both sides before any comparison (MySQL)
            $fold = static fn ($v) => is_string($v) ? strtolower($v) : $v;
            $actual = $fold($actual);
            $value = is_array($value) ? array_map($fold, $value) : $fold($value);
        }
        return match ($op) {
            'IN' => is_array($value) && in_array($actual, $value, true),
            'NOT IN' => is_array($value) && !in_array($actual, $value, true),
            'IS' => $value === null ? $actual === null : $actual === $value,
            'IS NOT' => $value === null ? $actual !== null : $actual !== $value,
            '!=' => $actual != $value,
            'LIKE' => is_string($actual) && stripos($actual, trim((string)$value, '%')) !== false,
            '>' => $actual > $value,
            '>=' => $actual >= $value,
            '<' => $actual < $value,
            '<=' => $actual <= $value,
            default => $actual == $value,
        };
    }

    /**
     * The grouped inbound-count query of ActivityBuilder's collections: the
     * resource/type/target groups with their totals, read from the modX
     * inbound store without any SQL. The only prepare() caller in the
     * covered code is InboundCounts::forPosts().
     */
    public function prepare($bindings = [], $byValue = true, $cacheFlag = null)
    {
        $groups = [];
        foreach ($this->apply($this->modx?->inbounds ?? []) as $row) {
            $resource = $row->get('resource');
            $status = $row->get('status');
            $key = ($resource === null ? 'null' : (int)$resource)
                . '|' . ($status === null ? 'null' : (int)$status)
                . '|' . $row->get('type')
                . '|' . $row->get('target');
            if (!isset($groups[$key])) {
                $groups[$key] = [
                    'resource' => $resource,
                    'status' => $status,
                    'type' => $row->get('type'),
                    'target' => $row->get('target'),
                    'total' => 0,
                ];
            }
            $groups[$key]['total']++;
        }
        $stmt = new ConditionStatement(array_values($groups));
        if ($this->prepareReturnsOnly) {
            return $stmt;
        }
        return $this->stmt = $stmt;
    }
}

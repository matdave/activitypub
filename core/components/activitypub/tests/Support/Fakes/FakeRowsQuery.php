<?php

namespace MatDave\ActivityPub\Tests\Support\Fakes;

/**
 * An xPDOQuery double that APPLIES the conditions the controllers build:
 * every where()/orCondition() is recorded with its conjunction, sortby()
 * orders the matched rows (id as the tiebreaker, like the real query) and
 * limit() slices — so the collection and paging queries of the inbox and
 * the outbox are answered from the row stores instead of returning nothing.
 *
 * prepare() runs the grouped aggregate the inbound counts read (one group
 * per resource|type|target), the shape of the real COUNT(*) GROUP BY query.
 *
 * Distinct from FakeCountQuery (the fluent no-op of the base FakeModx):
 * the harnesses whose behavior depends on the query result — the inbox GET
 * collections — use QueryApplyingModx, which hands out this class.
 */
class FakeRowsQuery
{
    /** @var array<array{conj: string, conds: array}> the where calls in order */
    public array $calls = [];
    public ?string $sortby = null;
    public string $sortdir = 'ASC';
    public int $limit = 0;
    public int $offset = 0;
    /** @var string[] the groupby columns */
    public array $groupby = [];
    /** @var array the select map */
    public array $select = [];
    public ?FakeRowsStatement $stmt = null;
    /** When true, prepare() returns the statement without exposing it as $stmt. */
    public bool $prepareReturnsOnly = false;
    /** The owning modX, set by QueryApplyingModx::newQuery(); prepares read its inbound store. */
    public ?\MatDave\ActivityPub\Tests\Support\FakeModx $modx = null;

    public function where($conditions, $conjunction = 'AND')
    {
        $this->calls[] = ['conj' => $conjunction, 'conds' => (array)$conditions];
        return $this;
    }

    public function orCondition($conditions)
    {
        return $this->where($conditions, 'OR');
    }

    public function sortby($column, $direction = 'ASC')
    {
        $this->sortby = $column;
        $this->sortdir = $direction;
        return $this;
    }

    public function limit($limit, $offset = 0)
    {
        $this->limit = (int)$limit;
        $this->offset = (int)$offset;
        return $this;
    }

    public function groupby($column, $direction = '')
    {
        $this->groupby[] = $column;
        return $this;
    }

    public function select($columns)
    {
        $this->select = is_array($columns) ? $columns : [];
        return $this;
    }

    /**
     * The rows this query selects from $rows: every recorded condition
     * combined by its conjunction (the first call initializes), then
     * sorted, then limited.
     */
    public function apply(array $rows): array
    {
        $kept = array_values(array_filter($rows, fn($row) => $this->matches($row)));
        if ($this->sortby !== null) {
            usort($kept, function ($a, $b) {
                $cmp = $a->get($this->sortby) <=> $b->get($this->sortby);
                if ($cmp === 0) {
                    $cmp = $a->get('id') <=> $b->get('id');
                }
                return $this->sortdir === 'DESC' ? -$cmp : $cmp;
            });
        }
        return $this->limit > 0
            ? array_slice($kept, $this->offset, $this->limit)
            : array_slice($kept, $this->offset);
    }

    /**
     * Does one row pass every recorded condition? No condition matches
     * everything, mirroring the unfiltered query.
     */
    public function matches($row): bool
    {
        $keep = null;
        foreach ($this->calls as $call) {
            $result = self::evalGroup($row, $call['conds']);
            $keep = $keep === null ? $result : ($call['conj'] === 'OR' ? ($keep || $result) : ($keep && $result));
        }
        return $keep === null ? true : $keep;
    }

    /**
     * The grouped aggregate of the inbound counts, over the owner's inbound
     * store: one group per resource|type|target with its row count.
     */
    public function prepare($bindings = [], $byValue = true, $cacheFlag = null)
    {
        if ($this->modx !== null) {
            $this->modx->queries[] = ['grouped', $this->calls, $this->groupby, $this->select];
        }
        $groups = [];
        $rows = $this->modx?->inbounds ?? [];
        foreach ($this->apply($rows) as $row) {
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
        $stmt = new FakeRowsStatement(array_values($groups));
        if ($this->prepareReturnsOnly) {
            return $stmt;
        }
        return $this->stmt = $stmt;
    }

    /** The conditions of one group, joined the way xPDO joins them. */
    private static function evalGroup($row, array $conds): bool
    {
        $result = null;
        foreach ($conds as $key => $value) {
            if (is_int($key) && is_array($value)) {
                // a nested group is parenthesized, so it joins with AND
                $nested = self::evalGroup($row, $value);
                $result = $result === null ? $nested : ($result && $nested);
                continue;
            }
            [$conj, $field, $op] = self::parseKey((string)$key);
            $ok = self::match($row, $field, $op, $value);
            $result = $result === null ? $ok : ($conj === 'OR' ? ($result || $ok) : ($result && $ok));
        }
        return (bool)$result;
    }

    /** `conj:field:op` / `field:op` / `field` keys of an xPDO criteria. */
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

    private static function match($row, string $field, string $op, $value): bool
    {
        $actual = $row->get($field);
        return match ($op) {
            'IN' => is_array($value) && in_array($actual, $value),
            '!=' => $actual != $value,
            '>' => $actual > $value,
            '>=' => $actual >= $value,
            '<' => $actual < $value,
            '<=' => $actual <= $value,
            default => $actual == $value,
        };
    }
}

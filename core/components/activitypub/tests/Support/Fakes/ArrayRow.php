<?php

namespace MatDave\ActivityPub\Tests\Support\Fakes;

use MatDave\ActivityPub\Tests\Support\FakeModx;

/**
 * The shared in-memory xPDO row behavior of the model fakes: an array back
 * for get()/set(), id assignment on first save, a save counter and an
 * optional save-failure predicate for the save-failure tests.
 *
 * Stores append new rows in order; a fake may key its store instead
 * (FakeResourceData keys by resource) by overriding storeKey().
 */
trait ArrayRow
{
    public FakeModx $modx;
    /** @var array<string,mixed> the row's values, seeded from defaults() */
    public array $data;
    public int $saved = 0;
    public int $removed = 0;

    /**
     * When set, save() fails for every row the predicate answers true for
     * (the save-failure tests) — the failure happens after the counter.
     */
    public ?\Closure $saveFailsWhen = null;

    public function __construct(array $data = [])
    {
        $this->data = $data + $this->defaults();
    }

    public function set($k, $v = null, $vType = '')
    {
        $this->data[$k] = $v;
        return $this;
    }

    public function get($k, $format = null, $formatTemplate = null)
    {
        return $this->data[$k] ?? null;
    }

    /** Property access over the row array (the real __get needs an xPDO). */
    public function __get($name)
    {
        return $this->data[$name] ?? null;
    }

    public function fromArray($fldarray, $keyPrefix = '', $setPrimaryKeys = false, $rawValues = false, $adhocValues = false)
    {
        foreach ((array)$fldarray as $k => $v) {
            $this->data[$k] = $v;
        }
        return $this;
    }

    /** The row's columns; the real xPDOObject::toArray() needs an xPDO. */
    public function toArray($keyPrefix = '', $rawValues = false, $excludeLazy = false, $includeRelated = false)
    {
        return $this->data;
    }

    public function validate(array $options = []): bool
    {
        return true;
    }

    public function save($cacheFlag = null): bool
    {
        $this->saved++;
        if ($this->saveFailsWhen && ($this->saveFailsWhen)($this)) {
            return false;
        }
        if (!isset($this->data['id'])) {
            $this->data['id'] = $this->idBase() + count($this->store());
            $store = &$this->store();
            $key = $this->storeKey();
            if ($key === null) {
                $store[] = $this;
            } else {
                $store[$key] = $this;
            }
        }
        return true;
    }

    public function remove($ancestors = []): bool
    {
        $this->removed++;
        $store = &$this->store();
        $key = $this->storeKey();
        if ($key !== null) {
            unset($store[$key]);
            return true;
        }
        foreach ($store as $i => $row) {
            if ($row === $this) {
                unset($store[$i]);
                break;
            }
        }
        return true;
    }

    /** The column values every new row carries until set(). */
    abstract protected function defaults(): array;

    /** The modX store this row saves into, by reference. */
    abstract protected function &store(): array;

    /** The id offset of the store's id assignment (100/200/300/...). */
    abstract protected function idBase(): int;

    /** The store key this row is saved under, null to append in order. */
    protected function storeKey(): int|string|null
    {
        return null;
    }
}

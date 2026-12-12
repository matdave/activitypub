<?php

namespace MatDave\ActivityPub\Tests\Support;

use xPDO\Om\mysql\xPDOQuery;

/**
 * The mysql xPDOQuery with prepare() short-circuited to the compiled SQL so
 * a controller that prepares a query can be driven without a database.
 */
final class CompiledQuery extends xPDOQuery
{
    public ?string $compiled = null;

    public function prepare($bindings = [], $byValue = true, $cacheFlag = null)
    {
        $this->compiled = CompiledSql::render($this);
        if (is_object($this->xpdo) && method_exists($this->xpdo, 'record')) {
            $this->xpdo->record($this->compiled);
        }
        return new CompiledStatement();
    }
}

<?php

namespace MatDave\ActivityPub\Tests\Support;

/** The statement a CompiledQuery hands back: no database, a zero count. */
final class CompiledStatement
{
    public function execute(): bool
    {
        return true;
    }

    public function fetchColumn()
    {
        return 0;
    }

    public function fetch()
    {
        return false;
    }

    public function bindValue($parameter, $value, $type = \PDO::PARAM_STR): bool
    {
        return true;
    }

    public function bindParam($parameter, &$variable, $type = \PDO::PARAM_STR, $length = 0, $options = null): bool
    {
        return true;
    }

    public function errorInfo(): array
    {
        return [];
    }
}

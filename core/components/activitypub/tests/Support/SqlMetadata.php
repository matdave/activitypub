<?php

namespace MatDave\ActivityPub\Tests\Support;

/**
 * The query-time xPDO surface, answered from the generated mysql meta maps.
 * Only the calls the vendored xPDOQuery builder makes are implemented.
 */
final class SqlMetadata
{
    /** @var string[] every SQL statement prepared or recorded through this metadata */
    public array $compiled = [];

    /** Optional sink that records the same statements (the CompilingModx). */
    public $recorder = null;

    public function record(string $sql): void
    {
        $this->compiled[] = $sql;
        if (is_object($this->recorder) && method_exists($this->recorder, 'record')) {
            $this->recorder->record($sql);
        }
    }

    public function loadClass($class)
    {
        return self::metaMap((string)$class) === null ? false : $class;
    }

    public function getAlias($class)
    {
        $parts = explode('\\', (string)$class);
        return end($parts);
    }

    public function getTableClass($class)
    {
        return $class;
    }

    public function getTableName($class, $includeDb = false)
    {
        return self::metaMap((string)$class)['table'] ?? null;
    }

    public function getPK($class)
    {
        return 'id';
    }

    public function getPKType($class)
    {
        return 'integer';
    }

    public function getFieldMeta($class, $includeAlias = false)
    {
        return self::metaMap((string)$class)['fieldMeta'] ?? [];
    }

    public function getFieldAliases($class)
    {
        return self::metaMap((string)$class)['fieldAliases'] ?? [];
    }

    public function getFKDefinition($class, $alias)
    {
        $map = self::metaMap((string)$class);
        return $map['composites'][$alias] ?? $map['aggregates'][$alias] ?? false;
    }

    public function getSelectColumns($class, $alias = '', $prefix = '', $columns = [], $exclude = false)
    {
        return '*';
    }

    public function escape($value)
    {
        return $value === '*' ? '*' : '`' . $value . '`';
    }

    public function quote($value, $type = \PDO::PARAM_STR)
    {
        if ($value === null) {
            return 'NULL';
        }
        if ($type === \PDO::PARAM_INT) {
            return (string)(int)$value;
        }
        return "'" . str_replace("'", "''", (string)$value) . "'";
    }

    public function getDebug()
    {
        return false;
    }

    public function log($level, $msg, $target = '', $def = '', $file = '', $line = '')
    {
    }

    /** @return array<string, mixed>|null */
    private static function metaMap(string $class): ?array
    {
        static $maps = [];
        if (array_key_exists($class, $maps)) {
            return $maps[$class];
        }
        $pos = strrpos($class, '\\');
        if ($pos === false) {
            return $maps[$class] = null;
        }
        $mysqlClass = substr($class, 0, $pos) . '\\mysql\\' . substr($class, $pos + 1);
        if (!class_exists($mysqlClass) || !isset($mysqlClass::$metaMap)) {
            return $maps[$class] = null;
        }
        $map = $mysqlClass::$metaMap;
        if (!empty($map['extends'])) {
            $parent = self::metaMap((string)$map['extends']);
            if ($parent !== null) {
                $map = array_replace_recursive($parent, $map);
            }
        }
        return $maps[$class] = $map;
    }
}

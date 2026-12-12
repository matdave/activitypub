<?php

namespace MatDave\ActivityPub\Tests\Support;

use xPDO\Om\xPDOQuery as BaseQuery;

/**
 * Compiles a real xPDO query without a database: the vendored mysql
 * xPDOQuery builder runs against a static metadata map instead of a live
 * PDO. The evaluating ConditionQuery double can only replay the conditions
 * it understands; this renders the actual SQL, so malformed criteria groups
 * (the where([]) artefact of the package GetList trait, for example) cannot
 * hide.
 */
final class CompiledSql
{
    public static function query(string $class, ?SqlMetadata $metadata = null): CompiledQuery
    {
        $metadata ??= new SqlMetadata();
        return new CompiledQuery($metadata, $class);
    }

    /** Render the compiled SQL, substituting the bindings in order. */
    public static function render(BaseQuery $query): string
    {
        $query->construct();
        $parts = explode('?', (string)$query->toSQL(false));
        $out = $parts[0] ?? '';
        $index = 1;
        foreach ($query->bindings as $binding) {
            $value = is_array($binding) ? ($binding['value'] ?? null) : $binding;
            $type = is_array($binding) ? ($binding['type'] ?? null) : null;
            $out .= self::literal($value, $type);
            $out .= $parts[$index++] ?? '';
        }
        if ($index < count($parts)) {
            $out .= implode('?', array_slice($parts, $index));
        }
        return $out;
    }

    /**
     * The illegal shapes a where clause must never take.
     *
     * @return string[] the violated labels, empty when the clause is legal
     */
    public static function violations(string $sql): array
    {
        $found = [];
        $patterns = [
            'empty group' => '/\(\s*\)/',
            'leading conjunction in a group' => '/\(\s*(?:AND|OR)\b/i',
            'conjunction directly after WHERE' => '/\bWHERE\s*(?:\(\s*)*(?:AND|OR)\b/i',
            'double conjunction' => '/\b(?:AND|OR)\s+(?:AND|OR)\b/i',
            'empty WHERE tail' => '/\bWHERE\s*\)/i',
        ];
        foreach ($patterns as $label => $pattern) {
            if (preg_match($pattern, $sql)) {
                $found[] = $label;
            }
        }
        return $found;
    }

    private static function literal(mixed $value, mixed $type): string
    {
        if ($value === null) {
            return 'NULL';
        }
        if ($type === \PDO::PARAM_INT) {
            return (string)(int)$value;
        }
        return "'" . str_replace("'", "''", (string)$value) . "'";
    }
}

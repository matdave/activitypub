<?php

namespace MatDave\ActivityPub\Tests\Conformance;

use PHPUnit\Framework\TestCase;

/**
 * The relation-class convention: xPDO 3.1.5 cannot load a short-name
 * relation class for this PSR-4 3.0 model (no legacy class file to fall
 * back on), so getOne() silently returns null — every schema
 * aggregate/composite class must be an FQCN that class_exists() can
 * autoload, and the generated Model/mysql maps must agree with the schema.
 *
 * Port of tests/ap_payload_view_test.php section 9 — one test method per
 * old check(), the old label named in a comment on the matching assertion.
 */
final class SchemaRelationsTest extends TestCase
{
    private static function schema(): \SimpleXMLElement
    {
        return simplexml_load_file(__DIR__ . '/../../schema/activitypub.mysql.schema.xml');
    }

    /** @return array<string, string> "Class::alias (tag)" => class, per schema relation */
    private static function relations(): array
    {
        $relations = [];
        foreach (self::schema()->object as $object) {
            $objClass = (string)$object['class'];
            foreach (['aggregate', 'composite'] as $tag) {
                foreach ($object->$tag as $relation) {
                    $relations[$objClass . '::' . $relation['alias'] . ' (' . $tag . ')'] = (string)$relation['class'];
                }
            }
        }
        return $relations;
    }

    /** 9 the schema declares relations */
    public function test_the_schema_declares_relations(): void
    {
        self::assertGreaterThan(0, count(self::relations()));
    }

    /** the delivery payload column is mediumtext */
    public function test_the_delivery_payload_column_is_mediumtext(): void
    {
        $fields = self::schema()->xpath('//object[@class="Delivery"]/field[@key="payload"]');
        self::assertCount(1, $fields);
        self::assertSame('mediumtext', (string)$fields[0]['dbtype']);
    }

    /** 9 {label} resolves as an FQCN */
    #[\PHPUnit\Framework\Attributes\DataProvider('schemaRelationsProvider')]
    public function test_schema_relation_resolves_as_an_fqcn(string $label, string $class): void
    {
        self::assertTrue(str_contains($class, '\\') && class_exists($class), $label);
    }

    public static function schemaRelationsProvider(): array
    {
        return array_map(fn (string $label, string $class) => [$label, $class], array_keys(self::relations()), self::relations());
    }

    /** 9 map of {objClass} carries exactly the schema {metaKey} */
    #[\PHPUnit\Framework\Attributes\DataProvider('schemaObjectsProvider')]
    public function test_map_carries_exactly_the_schema_relations(string $objClass, string $tag, string $metaKey): void
    {
        $schema = self::schema()->xpath(sprintf('//object[@class="%s"]', $objClass))[0];
        $mapClass = 'MatDave\\ActivityPub\\Model\\mysql\\' . $objClass;
        $meta = $mapClass::$metaMap;

        $expected = [];
        foreach ($schema->$tag as $relation) {
            $expected[(string)$relation['alias']] = (string)$relation['class'];
        }
        $mapped = $meta[$metaKey] ?? [];
        $aliases = array_keys($mapped);
        sort($aliases);
        $wantAliases = array_keys($expected);
        sort($wantAliases);
        // 9 map of {objClass} carries exactly the schema {metaKey}
        self::assertSame($wantAliases, $aliases, $objClass . ' ' . $metaKey);

        // 9 map of {objClass} {alias} points at the schema class
        foreach ($expected as $alias => $class) {
            self::assertSame($class, $mapped[$alias]['class'] ?? null, $objClass . ' ' . $alias);
        }
    }

    public static function schemaObjectsProvider(): array
    {
        $out = [];
        foreach (self::schema()->object as $object) {
            $objClass = (string)$object['class'];
            foreach (['aggregate' => 'aggregates', 'composite' => 'composites'] as $tag => $metaKey) {
                $out[] = [$objClass, $tag, $metaKey];
            }
        }
        return $out;
    }
}

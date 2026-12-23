<?php

namespace MatDave\ActivityPub\Tests\Conformance;

use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Model\Inbound;
use MatDave\ActivityPub\Model\Mute;
use MatDave\ActivityPub\Model\Report;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ModerationSchemaTest extends TestCase
{
    private static function object(string $class): \SimpleXMLElement
    {
        $schema = simplexml_load_file(__DIR__ . '/../../schema/activitypub.mysql.schema.xml');
        $objects = $schema->xpath(sprintf('//object[@class="%s"]', $class));
        self::assertCount(1, $objects);
        return $objects[0];
    }

    private static function assertField(\SimpleXMLElement $object, array $map, string $key, array $expected): void
    {
        $fields = $object->xpath(sprintf('field[@key="%s"]', $key));
        self::assertCount(1, $fields, $key);
        self::assertArrayHasKey($key, $map['fieldMeta']);
        self::assertArrayHasKey($key, $map['fields']);

        foreach ($expected as $attribute => $value) {
            $schemaValue = is_bool($value) ? ($value ? 'true' : 'false') : (string)$value;
            self::assertTrue(isset($fields[0][$attribute]), "$key.$attribute missing from schema");
            self::assertSame($schemaValue, (string)$fields[0][$attribute], "$key.$attribute in schema");
            self::assertSame($value, $map['fieldMeta'][$key][$attribute] ?? null, "$key.$attribute in map");
        }

        if (array_key_exists('default', $expected)) {
            self::assertSame($expected['default'], $map['fields'][$key], "$key map default");
        } else {
            self::assertFalse(isset($fields[0]['default']), "$key schema default");
            self::assertArrayNotHasKey('default', $map['fieldMeta'][$key]);
            self::assertNull($map['fields'][$key], "$key map default");
        }
    }

    public function test_approval_defaults_preserve_existing_rows(): void
    {
        $expected = [
            'dbtype' => 'tinyint', 'attributes' => 'unsigned', 'precision' => '1',
            'phptype' => 'boolean', 'null' => false, 'default' => 1,
        ];
        foreach (['Activity', 'Inbound'] as $class) {
            $mapClass = 'MatDave\\ActivityPub\\Model\\mysql\\' . $class;
            self::assertField(self::object($class), $mapClass::$metaMap, 'approved', $expected);
        }
    }

    public function test_the_outbound_snapshot_is_a_nullable_mediumtext(): void
    {
        $map = \MatDave\ActivityPub\Model\mysql\Activity::$metaMap;
        self::assertField(self::object('Activity'), $map, 'snapshot', [
            'dbtype' => 'mediumtext', 'phptype' => 'string', 'null' => true,
        ]);
        self::assertNull($map['fields']['snapshot']);
    }

    #[DataProvider('moderationModels')]
    public function test_moderation_model_schema_and_map_agree(
        string $class,
        string $table,
        array $fields,
        array $relations
    ): void {
        $object = self::object($class);
        $mapClass = 'MatDave\\ActivityPub\\Model\\mysql\\' . $class;
        $map = $mapClass::$metaMap;
        self::assertSame($table, (string)$object['table']);
        self::assertSame($table, $map['table']);

        $schemaFields = [];
        foreach ($object->field as $field) {
            $schemaFields[] = (string)$field['key'];
        }
        self::assertEqualsCanonicalizing(array_keys($fields), $schemaFields);
        self::assertEqualsCanonicalizing(array_keys($fields), array_keys($map['fields']));
        self::assertEqualsCanonicalizing(array_keys($fields), array_keys($map['fieldMeta']));
        foreach ($fields as $key => $expected) {
            self::assertField($object, $map, $key, $expected);
        }

        $schemaRelations = [];
        foreach ($object->aggregate as $relation) {
            $schemaRelations[] = (string)$relation['alias'];
        }
        self::assertEqualsCanonicalizing(array_keys($relations), $schemaRelations);
        self::assertEqualsCanonicalizing(array_keys($relations), array_keys($map['aggregates']));
        foreach ($relations as $alias => $expected) {
            $matches = $object->xpath(sprintf('aggregate[@alias="%s"]', $alias));
            self::assertCount(1, $matches);
            foreach ($expected as $attribute => $value) {
                self::assertSame($value, (string)$matches[0][$attribute], "$class.$alias.$attribute in schema");
                self::assertSame($value, $map['aggregates'][$alias][$attribute] ?? null, "$class.$alias.$attribute in map");
            }
        }
    }

    public static function moderationModels(): array
    {
        $actor = ['dbtype' => 'int', 'attributes' => 'unsigned', 'precision' => '10', 'phptype' => 'integer', 'null' => false, 'default' => 0];
        $text = ['dbtype' => 'text', 'phptype' => 'string', 'null' => false, 'default' => ''];
        $createdon = ['dbtype' => 'int', 'precision' => '20', 'phptype' => 'timestamp', 'null' => false, 'default' => 0];
        $actorRelation = ['class' => Actor::class, 'local' => 'actor', 'foreign' => 'id', 'cardinality' => 'one', 'owner' => 'foreign'];

        return [
            'Mute' => ['Mute', 'ap_mute', [
                'actor' => $actor, 'remote' => $text, 'createdon' => $createdon,
            ], ['Actor' => $actorRelation]],
            'Report' => ['Report', 'ap_report', [
                'actor' => $actor,
                'inbound' => ['dbtype' => 'int', 'attributes' => 'unsigned', 'precision' => '10', 'phptype' => 'integer', 'null' => true],
                'subject' => $text, 'target' => $text, 'reason' => $text,
                'status' => ['dbtype' => 'varchar', 'precision' => '16', 'phptype' => 'string', 'null' => false, 'default' => 'open'],
                'createdon' => $createdon,
            ], [
                'Actor' => $actorRelation,
                'Inbound' => ['class' => Inbound::class, 'local' => 'inbound', 'foreign' => 'id', 'cardinality' => 'one', 'owner' => 'foreign'],
            ]],
        ];
    }

    public function test_moderation_models_are_registered(): void
    {
        include __DIR__ . '/../../src/Model/metadata.mysql.php';
        foreach ([Mute::class, Report::class] as $class) {
            self::assertTrue(class_exists($class));
            self::assertContains($class, $xpdo_meta_map['class_map'][\xPDO\Om\xPDOSimpleObject::class] ?? []);
        }
    }
}
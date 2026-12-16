<?php

namespace MatDave\ActivityPub\Tests\Conformance;

use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Model\Crosspost;
use PHPUnit\Framework\TestCase;

/**
 * The cross-post queue surface: ap_crosspost exists with the expected
 * columns, the (actor, service, kind, target) key is unique, the generated
 * map agrees with the schema, the actor carries the Crossposts composite,
 * and the package and metadata register the model.
 */
final class CrosspostSchemaTest extends TestCase
{
    private static function schema(): \SimpleXMLElement
    {
        return simplexml_load_file(__DIR__ . '/../../schema/activitypub.mysql.schema.xml');
    }

    public function test_ap_crosspost_is_declared_with_its_columns(): void
    {
        $objects = self::schema()->xpath('//object[@class="Crosspost"]');
        self::assertCount(1, $objects);
        self::assertSame('ap_crosspost', (string)$objects[0]['table']);

        $fields = [];
        foreach ($objects[0]->field as $field) {
            $fields[(string)$field['key']] = (string)$field['dbtype'];
        }
        self::assertSame([
            'actor' => 'int',
            'service' => 'varchar',
            'kind' => 'varchar',
            'target' => 'int',
            'action' => 'varchar',
            'remoteid' => 'text',
            'remoteurl' => 'text',
            'state' => 'varchar',
            'attempts' => 'int',
            'nextattempt' => 'int',
            'lockeduntil' => 'int',
            'laststatus' => 'int',
            'lasterror' => 'text',
            'createdon' => 'int',
        ], $fields);
    }

    public function test_the_target_key_is_unique_and_the_actor_is_indexed(): void
    {
        $indexes = [];
        foreach (self::schema()->xpath('//object[@class="Crosspost"]/index') as $index) {
            $indexes[(string)$index['alias']] = (string)$index['unique'];
        }
        self::assertSame([
            'actor' => 'false',
            'state_nextattempt' => 'false',
            'actor_service_kind_target' => 'true',
        ], $indexes);
    }

    public function test_the_actor_carries_the_crossposts_composite(): void
    {
        $relations = self::schema()->xpath('//object[@class="Actor"]/composite[@alias="Crossposts"]');
        self::assertCount(1, $relations);
        self::assertSame(Crosspost::class, (string)$relations[0]['class']);
        self::assertSame('id', (string)$relations[0]['local']);
        self::assertSame('actor', (string)$relations[0]['foreign']);
    }

    public function test_the_map_carries_every_schema_field(): void
    {
        $map = \MatDave\ActivityPub\Model\mysql\Crosspost::$metaMap;

        self::assertSame('ap_crosspost', $map['table']);
        self::assertSame('pending', $map['fields']['state']);
        self::assertTrue($map['indexes']['actor_service_kind_target']['unique']);
        self::assertSame(Actor::class, $map['aggregates']['Actor']['class'] ?? null);
        self::assertSame(
            Crosspost::class,
            \MatDave\ActivityPub\Model\mysql\Actor::$metaMap['composites']['Crossposts']['class'] ?? null
        );
    }

    public function test_the_queue_row_never_carries_a_secret_or_token_column(): void
    {
        $map = \MatDave\ActivityPub\Model\mysql\Crosspost::$metaMap;

        foreach (array_keys($map['fields']) as $field) {
            self::assertStringNotContainsString('secret', strtolower($field), $field);
            self::assertStringNotContainsString('token', strtolower($field), $field);
            self::assertStringNotContainsString('authorization', strtolower($field), $field);
        }
    }

    public function test_the_package_registers_the_table(): void
    {
        $yaml = file_get_contents(dirname(__DIR__, 5) . '/_build/gpm.yaml');
        self::assertStringContainsString('MatDave\\ActivityPub\\Model\\Crosspost', (string)$yaml);
    }

    public function test_the_metadata_class_map_lists_the_crosspost_model(): void
    {
        include __DIR__ . '/../../src/Model/metadata.mysql.php';
        self::assertContains(Crosspost::class, $xpdo_meta_map['class_map'][\xPDO\Om\xPDOSimpleObject::class] ?? []);
    }
}

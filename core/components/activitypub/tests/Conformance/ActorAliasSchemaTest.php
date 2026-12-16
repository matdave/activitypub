<?php

namespace MatDave\ActivityPub\Tests\Conformance;

use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Model\ActorAlias;
use PHPUnit\Framework\TestCase;

/**
 * The retired-username surface: ap_actor_alias exists with the expected
 * columns and indexes, the generated map agrees with the schema, the actor
 * carries the Aliases composite, the package registers the table, and the
 * metadata class map lists the model.
 */
final class ActorAliasSchemaTest extends TestCase
{
    private static function schema(): \SimpleXMLElement
    {
        return simplexml_load_file(__DIR__ . '/../../schema/activitypub.mysql.schema.xml');
    }

    public function test_ap_actor_alias_is_declared_with_its_columns(): void
    {
        $objects = self::schema()->xpath('//object[@class="ActorAlias"]');
        self::assertCount(1, $objects);
        self::assertSame('ap_actor_alias', (string)$objects[0]['table']);

        $fields = [];
        foreach ($objects[0]->field as $field) {
            $fields[(string)$field['key']] = (string)$field['dbtype'];
        }
        self::assertSame(['actor' => 'int', 'username' => 'varchar', 'createdon' => 'int'], $fields);
    }

    public function test_the_username_is_unique_and_the_actor_indexed(): void
    {
        $indexes = [];
        foreach (self::schema()->xpath('//object[@class="ActorAlias"]/index') as $index) {
            $indexes[(string)$index['alias']] = (string)$index['unique'];
        }
        self::assertSame(['actor' => 'false', 'username' => 'true'], $indexes);
    }

    public function test_the_actor_carries_the_aliases_composite(): void
    {
        $relations = self::schema()->xpath('//object[@class="Actor"]/composite[@alias="Aliases"]');
        self::assertCount(1, $relations);
        self::assertSame(ActorAlias::class, (string)$relations[0]['class']);
        self::assertSame('id', (string)$relations[0]['local']);
        self::assertSame('actor', (string)$relations[0]['foreign']);
    }

    public function test_the_map_carries_every_schema_field(): void
    {
        $map = \MatDave\ActivityPub\Model\mysql\ActorAlias::$metaMap;
        self::assertSame('ap_actor_alias', $map['table']);
        self::assertSame(['actor', 'username', 'createdon'], array_keys($map['fields']));
        self::assertSame('varchar', $map['fieldMeta']['username']['dbtype']);
        self::assertTrue($map['indexes']['username']['unique']);
        self::assertSame(Actor::class, $map['aggregates']['Actor']['class'] ?? null);
        self::assertSame(ActorAlias::class, \MatDave\ActivityPub\Model\mysql\Actor::$metaMap['composites']['Aliases']['class'] ?? null);
    }

    public function test_the_package_registers_the_table(): void
    {
        $yaml = file_get_contents(dirname(__DIR__, 5) . '/_build/gpm.yaml');
        self::assertStringContainsString('MatDave\\ActivityPub\\Model\\ActorAlias', (string)$yaml);
    }

    public function test_the_metadata_class_map_lists_the_alias_model(): void
    {
        include __DIR__ . '/../../src/Model/metadata.mysql.php';
        self::assertContains(ActorAlias::class, $xpdo_meta_map['class_map'][\xPDO\Om\xPDOSimpleObject::class] ?? []);
    }
}

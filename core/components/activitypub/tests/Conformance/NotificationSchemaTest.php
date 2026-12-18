<?php

namespace MatDave\ActivityPub\Tests\Conformance;

use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Model\Notification;
use PHPUnit\Framework\TestCase;

/**
 * The notification schema surface: ap_notification exists with the expected
 * columns and indexes, the generated map agrees with the schema, the actor
 * carries the Notifications composite, and the package/metadata register the
 * model.
 */
final class NotificationSchemaTest extends TestCase
{
    private static function schema(): \SimpleXMLElement
    {
        return simplexml_load_file(__DIR__ . '/../../schema/activitypub.mysql.schema.xml');
    }

    public function test_ap_notification_is_declared_with_its_columns(): void
    {
        $objects = self::schema()->xpath('//object[@class="Notification"]');
        self::assertCount(1, $objects);
        self::assertSame('ap_notification', (string)$objects[0]['table']);

        $fields = [];
        foreach ($objects[0]->field as $field) {
            $fields[(string)$field['key']] = (string)$field['dbtype'];
        }
        self::assertSame([
            'actor' => 'int',
            'type' => 'varchar',
            'source' => 'varchar',
            'target' => 'varchar',
            'inbound' => 'int',
            'createdon' => 'int',
        ], $fields);
    }

    public function test_ap_notification_indexes_actor_type_and_inbound(): void
    {
        $indexes = [];
        foreach (self::schema()->xpath('//object[@class="Notification"]/index') as $index) {
            $indexes[(string)$index['alias']] = (string)$index['unique'];
        }
        self::assertSame(['actor' => 'false', 'actor_type' => 'false', 'inbound' => 'false'], $indexes);
    }

    public function test_the_actor_carries_the_notifications_composite_and_notification_aggregates_actor(): void
    {
        $relations = self::schema()->xpath('//object[@class="Actor"]/composite[@alias="Notifications"]');
        self::assertCount(1, $relations);
        self::assertSame(Notification::class, (string)$relations[0]['class']);
        self::assertSame('id', (string)$relations[0]['local']);
        self::assertSame('actor', (string)$relations[0]['foreign']);

        $aggregates = self::schema()->xpath('//object[@class="Notification"]/aggregate[@alias="Actor"]');
        self::assertCount(1, $aggregates);
        self::assertSame(Actor::class, (string)$aggregates[0]['class']);
    }

    public function test_the_map_carries_every_schema_field_and_relation(): void
    {
        $map = \MatDave\ActivityPub\Model\mysql\Notification::$metaMap;

        self::assertSame('ap_notification', $map['table']);
        self::assertSame(['actor', 'type', 'source', 'target', 'inbound', 'createdon'], array_keys($map['fields']));
        self::assertSame(Actor::class, $map['aggregates']['Actor']['class'] ?? null);
        self::assertSame(
            Notification::class,
            \MatDave\ActivityPub\Model\mysql\Actor::$metaMap['composites']['Notifications']['class'] ?? null
        );
    }

    public function test_the_package_registers_the_table(): void
    {
        $yaml = file_get_contents(dirname(__DIR__, 5) . '/_build/gpm.yaml');
        self::assertStringContainsString('MatDave\\ActivityPub\\Model\\Notification', (string)$yaml);
    }

    public function test_the_metadata_class_map_lists_the_notification_model(): void
    {
        include __DIR__ . '/../../src/Model/metadata.mysql.php';
        self::assertContains(Notification::class, $xpdo_meta_map['class_map'][\xPDO\Om\xPDOSimpleObject::class] ?? []);
    }
}

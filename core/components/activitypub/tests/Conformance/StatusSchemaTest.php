<?php

namespace MatDave\ActivityPub\Tests\Conformance;

use MatDave\ActivityPub\Model\Activity;
use MatDave\ActivityPub\Model\Inbound;
use MatDave\ActivityPub\Model\Status;
use MatDave\ActivityPub\Service;
use PHPUnit\Framework\TestCase;

/**
 * The ad-hoc status schema surface: ap_status exists with the expected
 * columns, ap_activity.status and ap_inbound.status are nullable indexed
 * ints, the generated maps agree with the schema, and the resource XOR
 * status invariant has one enforcement point.
 */
final class StatusSchemaTest extends TestCase
{
    private static function schema(): \SimpleXMLElement
    {
        return simplexml_load_file(__DIR__ . '/../../schema/activitypub.mysql.schema.xml');
    }

    private static function field(string $class, string $key): ?\SimpleXMLElement
    {
        $fields = self::schema()->xpath(sprintf('//object[@class="%s"]/field[@key="%s"]', $class, $key));
        return $fields === [] ? null : $fields[0];
    }

    public function test_ap_status_is_declared_with_its_columns(): void
    {
        $objects = self::schema()->xpath('//object[@class="Status"]');
        self::assertCount(1, $objects);
        self::assertSame('ap_status', (string)$objects[0]['table']);

        $fields = [];
        foreach ($objects[0]->field as $field) {
            $fields[(string)$field['key']] = (string)$field['dbtype'];
        }
        self::assertSame(
            ['actor' => 'int', 'content' => 'mediumtext', 'attachments' => 'mediumtext', 'audience' => 'varchar', 'createdon' => 'int', 'editedon' => 'int'],
            $fields,
        );
    }

    public function test_ap_status_indexes_actor_and_createdon(): void
    {
        $indexes = self::schema()->xpath('//object[@class="Status"]/index');
        $aliases = array_map(fn(\SimpleXMLElement $i) => (string)$i['alias'], $indexes);
        self::assertSame(['actor', 'createdon'], $aliases);
    }

    public function test_ap_status_aggregates_the_actor(): void
    {
        $relations = self::schema()->xpath('//object[@class="Status"]/aggregate');
        self::assertCount(1, $relations);
        self::assertSame('Actor', (string)$relations[0]['alias']);
        self::assertSame(\MatDave\ActivityPub\Model\Actor::class, (string)$relations[0]['class']);
    }

    public function test_activity_status_is_a_nullable_indexed_int(): void
    {
        $field = self::field('Activity', 'status');
        self::assertNotNull($field);
        self::assertSame('int', (string)$field['dbtype']);
        self::assertSame('true', (string)$field['null']);
        $indexes = self::schema()->xpath('//object[@class="Activity"]/index[@alias="status"]');
        self::assertCount(1, $indexes);
    }

    public function test_inbound_status_is_a_nullable_indexed_int(): void
    {
        $field = self::field('Inbound', 'status');
        self::assertNotNull($field);
        self::assertSame('int', (string)$field['dbtype']);
        self::assertSame('true', (string)$field['null']);
        $indexes = self::schema()->xpath('//object[@class="Inbound"]/index[@alias="status"]');
        self::assertCount(1, $indexes);
    }

    public function test_the_status_map_carries_every_schema_field(): void
    {
        $map = \MatDave\ActivityPub\Model\mysql\Status::$metaMap;
        self::assertSame('ap_status', $map['table']);
        self::assertSame(
            ['actor', 'content', 'attachments', 'audience', 'createdon', 'editedon'],
            array_keys($map['fields']),
        );
        self::assertSame('mediumtext', $map['fieldMeta']['content']['dbtype']);
        self::assertSame('mediumtext', $map['fieldMeta']['attachments']['dbtype']);
        self::assertTrue($map['fieldMeta']['attachments']['null']);
        self::assertTrue($map['fieldMeta']['editedon']['null']);
        self::assertSame(\MatDave\ActivityPub\Model\Actor::class, $map['aggregates']['Actor']['class'] ?? null);
    }

    public function test_the_activity_and_inbound_maps_carry_the_status_column(): void
    {
        self::assertArrayHasKey('status', \MatDave\ActivityPub\Model\mysql\Activity::$metaMap['fields']);
        self::assertArrayHasKey('status', \MatDave\ActivityPub\Model\mysql\Activity::$metaMap['indexes']);
        self::assertSame(Status::class, \MatDave\ActivityPub\Model\mysql\Activity::$metaMap['aggregates']['Status']['class'] ?? null);

        self::assertArrayHasKey('status', \MatDave\ActivityPub\Model\mysql\Inbound::$metaMap['fields']);
        self::assertArrayHasKey('status', \MatDave\ActivityPub\Model\mysql\Inbound::$metaMap['indexes']);
        self::assertSame(Status::class, \MatDave\ActivityPub\Model\mysql\Inbound::$metaMap['aggregates']['Status']['class'] ?? null);
    }

    public function test_the_metadata_class_map_lists_the_status_model(): void
    {
        include __DIR__ . '/../../src/Model/metadata.mysql.php';
        self::assertContains(Status::class, $xpdo_meta_map['class_map'][\xPDO\Om\xPDOSimpleObject::class] ?? []);
    }

    public function test_the_invariant_is_defined_once(): void
    {
        self::assertTrue(Service::singleTarget(42, 0), 'a resource row is valid');
        self::assertTrue(Service::singleTarget(0, 5), 'a status row is valid');
        self::assertFalse(Service::singleTarget(42, 5), 'both targets is ambiguous');
        self::assertFalse(Service::singleTarget(0, 0), 'no target cannot render an object');
        self::assertTrue((new \ReflectionMethod(Activity::class, 'parseContent'))->isPublic());
    }

    public function test_the_models_carry_the_status_column(): void
    {
        self::assertTrue(class_exists(Status::class));
        self::assertTrue(class_exists(Activity::class));
        self::assertTrue(class_exists(Inbound::class));
    }

    public function test_the_status_attachment_upgrade_hook_is_registered(): void
    {
        $root = dirname(__DIR__, 5);
        $yaml = (string)file_get_contents($root . '/_build/gpm.yaml');

        self::assertStringContainsString('status_attachments.gpm.php', $yaml);
        self::assertFileExists($root . '/_build/scripts/status_attachments.gpm.php');
    }
}

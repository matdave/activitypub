<?php

namespace MatDave\ActivityPub\Tests\Unit\Utils;

use MatDave\ActivityPub\Tests\Support\FakeModx;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActivity;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeResource;
use MatDave\ActivityPub\Tests\Support\Seeds;
use MatDave\ActivityPub\Utils\ActivityBuilder;
use PHPUnit\Framework\TestCase;

/**
 * The Posts/Post buildObject equivalence: the built object of the builder
 * equals the pre-refactor Posts/Post inline logic for a published Create,
 * a published Update, a cultureKey contentMap, and both tombstone shapes,
 * with the reply/like/share collections added on a published object only.
 *
 * Port of the buildObject section of tests/ap_phase3b_test.php (24) — one
 * test method per old check(), the old label named in a comment on the
 * matching assertion; the old scenario loop is a data provider.
 */
final class ActivityBuilderTest extends TestCase
{
    private const OWNER = 'https://social.mysite.tld/activitypub/users/alice';

    /**
     * The scenarios of the old loop: label => [action, resource overrides,
     * modx config overrides]. The row is always publication row 7 of
     * resource 42; the resource is the default published one unless
     * overridden.
     */
    public static function scenarioProvider(): array
    {
        return [
            'published Create' => ['published Create', 'Create', [], []],
            'published Update' => ['published Update', 'Update', [], []],
            'published, cultureKey' => ['published, cultureKey', 'Create', [], ['cultureKey' => 'de']],
            'resource unpublished (tombstone)' => ['resource unpublished (tombstone)', 'Update', ['published' => 0], ['published' => 0]],
            'resource deleted (tombstone)' => ['resource deleted (tombstone)', 'Update', ['deleted' => 1], ['deleted' => 1]],
        ];
    }

    public static function publishedScenarioProvider(): array
    {
        return [
            'published Create' => ['published Create', 'Create'],
            'published Update' => ['published Update', 'Update'],
            'published, cultureKey' => ['published, cultureKey', 'Create'],
        ];
    }

    public static function tombstoneScenarioProvider(): array
    {
        return [
            'resource unpublished (tombstone)' => ['resource unpublished (tombstone)', ['published' => 0]],
            'resource deleted (tombstone)' => ['resource deleted (tombstone)', ['deleted' => 1]],
        ];
    }

    /** 24 <label> */
    #[\PHPUnit\Framework\Attributes\DataProvider('scenarioProvider')]
    public function test_build_object_equals_the_pre_refactor_logic(string $label, string $action, array $resourceOverrides, array $config): void
    {
        [$modx, $row, $resource] = $this->scenarioEnv($action, $resourceOverrides, $config);
        $new = (new ActivityBuilder($modx))->buildObject($row, self::OWNER);
        // Phase 4b added the reply/like/share collections to a published object
        $old = self::oldPostObject($row, self::OWNER, $modx, $resource);
        $collections = [];
        foreach (['replies', 'likes', 'shares'] as $collection) {
            $collections[$collection] = $new[$collection] ?? null;
            unset($new[$collection]);
        }
        self::assertSame($old, $new);
    }

    /** 24 <label> <collection> — the three collections on a published object */
    #[\PHPUnit\Framework\Attributes\DataProvider('publishedCollectionProvider')]
    public function test_published_object_collections(string $label, string $action, string $collection): void
    {
        [$modx, $row] = $this->scenarioEnv($action, [], []);
        $new = (new ActivityBuilder($modx))->buildObject($row, self::OWNER);
        self::assertSame(
            ['type' => 'Collection', 'totalItems' => 0, 'first' => self::OWNER . '/posts/7/' . $collection],
            $new[$collection] ?? null,
        );
    }

    public static function publishedCollectionProvider(): array
    {
        $sets = [];
        foreach (self::publishedScenarioProvider() as $label => [$labelText, $action]) {
            foreach (['replies', 'likes', 'shares'] as $collection) {
                $sets[$labelText . ' ' . $collection] = [$labelText, $action, $collection];
            }
        }
        return $sets;
    }

    /** 24 <label> no collections on a tombstone */
    #[\PHPUnit\Framework\Attributes\DataProvider('tombstoneScenarioProvider')]
    public function test_tombstone_carries_no_collections(string $label, array $resourceOverrides): void
    {
        [$modx, $row, $resource] = $this->scenarioEnv('Update', $resourceOverrides, []);
        $new = (new ActivityBuilder($modx))->buildObject($row, self::OWNER);
        $collections = [];
        foreach (['replies', 'likes', 'shares'] as $collection) {
            $collections[$collection] = $new[$collection] ?? null;
            unset($new[$collection]);
        }
        self::assertSame([], array_values(array_filter($collections)));
    }

    /**
     * The scenario environment: the fake modX, the publication row 7 of
     * resource 42 and its stored resource (the row's Resource resolves
     * through the store, as the real getOne does).
     *
     * @return array{0: FakeModx, 1: FakeActivity, 2: FakeResource}
     */
    private function scenarioEnv(string $action, array $resourceOverrides, array $config): array
    {
        $modx = new FakeModx($config + ['site_url' => Seeds::SITE_URL]);
        $resource = new FakeResource($resourceOverrides + [
            'id' => 42, 'pagetitle' => 'Hello', 'description' => 'A page',
            'publishedon' => 1000, 'editedon' => 2000, 'published' => 1,
            'deleted' => 0, 'createdby' => 2,
        ]);
        $row = new FakeActivity(['id' => 7, 'action' => $action, 'type' => 'Note', 'resource' => 42, 'actor' => 1, 'createdon' => 500]);
        $row->modx = $modx;
        $modx->resources[42] = $resource;
        return [$modx, $row, $resource];
    }

    /**
     * The pre-refactor Posts/Post inline logic — the equivalence oracle the
     * old harness compared the builder against, verbatim.
     */
    private static function oldPostObject(FakeActivity $activity, string $owner, FakeModx $modx, FakeResource $resource): array
    {
        if ($resource->get('published') && !$resource->get('deleted')) {
            $noteDate = ($activity->get('action') == 'Create') ?
                $resource->get('publishedon') :
                $resource->get('editedon');
            $lang = $modx->getOption('cultureKey', [], '');
            $object = [
                'id' => $owner . '/posts/' . $activity->get('id'),
                'type' => $activity->get('type'),
                'url' => $modx->makeUrl($activity->get('resource'), $resource->context_key, '', 'full'),
                'name' => $resource->get('pagetitle'),
                'summary' => $resource->get('description'),
                'content' => $activity->parseContent(),
                'published' =>  $activity->formatTime($noteDate),
                'sensitive' => $activity->get('sensitive'),
                // since 0.12.1 the object also carries the live audience
                'to' => [ActivityBuilder::PUBLIC_AUDIENCE],
                'cc' => [self::OWNER . '/followers'],
            ];
            if ($lang) {
                $object['contentMap'] = [
                    $lang => $activity->parseContent(),
                ];
            }
        } else {
            $object = [
                'id' => $owner . '/posts/' . $activity->get('id'),
                'type' => $activity->get('type'),
                'published' =>  $activity->formatTime($activity->get('createdon')),
            ];
        }
        return $object;
    }
}

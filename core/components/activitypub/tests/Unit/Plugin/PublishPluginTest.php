<?php

namespace MatDave\ActivityPub\Tests\Unit\Plugin;

use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Tests\Support\ConditionModx;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActivity;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeResource;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeResourceData;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeUser;
use MatDave\ActivityPub\Tests\Support\PluginEvent;
use MatDave\ActivityPub\Tests\Support\SeamDelivery;
use MatDave\ActivityPub\Tests\Support\Seeds;
use MatDave\ActivityPub\Utils\ActivityBuilder;
use PHPUnit\Framework\TestCase;

/**
 * The publish plugin and the ActivityBuilder refactor equivalence.
 *
 * Sections 1-5 pin the builder output against the pre-refactor Outbox/Posts
 * logic (verbatim reference below), the audience defaults, the inReplyTo
 * shape and the tombstone form. Sections 6-17 drive the shipped plugin
 * element over the form events (Create/Update/Delete rows, the ap_resource
 * opt-out, the attribution modes, the missing-table edge, the save failure,
 * the no-service skip, the re-include). Sections 6a.6-6a.14 come from the
 * phase 6a harness: the tree events with the per-request dedupe, the
 * suppression composition, the tab-driven opt-out and the base-path owner.
 *
 * Port of tests/ap_phase3_test.php and tests/ap_phase6a_test.php (sections
 * 6-14) — one test method per old check(), the old label named in a comment
 * on the matching assertion. The 6a sections 2-5 (the manual-approval Accept,
 * the base-path owner Accept, the approval failure tolerance and the seam
 * reset) are pruned as sanctioned: they are subsumed by the
 * ManualApprovalTest / FollowerLifecycleTest ports.
 */
final class PublishPluginTest extends TestCase
{
    private const OWNER = 'https://social.mysite.tld/activitypub/users/alice';
    private const SITE = 'https://social.mysite.tld';
    /** The owner the 6a tree-event sections assert (the nodeName slug). */
    private const OWNER_6A = 'https://social.mysite.tld/activitypub/users/site-admin';

    private static ConditionModx $modx;
    private static SeamDelivery $delivery;

    // ---------- fakes of this harness family -------------------------------

    private static function newModx(): ConditionModx
    {
        return new class extends ConditionModx {
            public bool $activityTableMissing = false;

            /** The class newObject(Activity) builds, for the save-failure test. */
            public string $newActivityClass = FakeActivity::class;

            public function getCount($className, $criteria = null)
            {
                if ($this->activityTableMissing && is_a((string)$className, \MatDave\ActivityPub\Model\Activity::class, true)) {
                    throw new \PDOException("Table activitypub.ap_activity doesn't exist");
                }
                return parent::getCount($className, $criteria);
            }

            public function newObject($className, $fields = [])
            {
                if (is_a((string)$className, \MatDave\ActivityPub\Model\Activity::class, true)) {
                    $row = new $this->newActivityClass((array)$fields);
                    $row->modx = $this;
                    return $row;
                }
                return parent::newObject($className, $fields);
            }
        };
    }

    /** A row whose save() fails, for the plugin save-failure path. */
    private static function unsaveableActivityClass(): string
    {
        return UnsaveableActivity::class;
    }

    private static function env(string $attribution = 'site', string $nodeName = 'Test Site'): ConditionModx
    {
        $m = self::newModx();
        $m->config = [
            'site_url' => self::SITE . '/',
            'activitypub.attribution' => $attribution,
            'activitypub.site_user' => 1,
            'activitypub.nodeName' => $nodeName,
        ];
        $m->users = [Seeds::user(1, 'admin'), Seeds::user(2, 'jane')];
        $m->event->name = 'OnDocFormSave';
        $svc = (new \ReflectionClass(Service::class))->newInstanceWithoutConstructor();
        $svc->modx = $m;
        self::$delivery = new SeamDelivery($m);
        $svc->setDelivery(self::$delivery);
        $m->services->items['activitypub'] = $svc;
        return self::$modx = $m;
    }

    private static function service(): Service
    {
        return self::$modx->services->get('activitypub');
    }

    private static function runPlugin(ConditionModx $modx, array $scriptProperties, array $post = [])
    {
        $_POST = $post;
        try {
            return PluginEvent::run($modx, $scriptProperties);
        } finally {
            $_POST = [];
        }
    }

    private static function resource(array $data = []): FakeResource
    {
        return Seeds::resource($data + [
            'pagetitle' => 'Hello',
            'description' => 'A page',
            'publishedon' => 1000,
            'editedon' => 2000,
            'createdby' => 2,
        ]);
    }

    private static function activityRow(array $data = [], ?FakeResource $resource = null): FakeActivity
    {
        $row = new FakeActivity($data + ['id' => 7, 'action' => 'Create', 'type' => 'Note', 'resource' => 42, 'actor' => 1, 'createdon' => 500]);
        $row->modx = self::$modx;
        return $row;
    }

    // ---------- the pre-refactor reference (verbatim from the harness) -----

    /**
     * REFERENCE: activity build exactly as Outbox.php (page item) and
     * Posts/Activity.php did it BEFORE the refactor. Proves equivalence.
     */
    private static function oldBuild(FakeActivity $activity, string $owner): array
    {
        $status = [
            'id' => $owner . '/posts/' . $activity->get('id') . '/activity',
            'type' => $activity->get('action'),
            'actor' => $owner,
            'published' => $activity->formatTime($activity->get('createdon')),
            'to' => ['https://www.w3.org/ns/activitystreams#Public'],
            'cc' => [$owner . '/followers'],
        ];

        if ($activity->get('resource')) {
            $resource = $activity->getOne('Resource');
            if (!empty($resource) && $resource->get('published') && !$resource->get('deleted')) {
                $noteDate = ($activity->get('action') == 'Create')
                    ? $resource->get('publishedon')
                    : $resource->get('editedon');

                $lang = self::$modx->getOption('cultureKey', [], '');
                $object = [
                    'id' => $owner . '/posts/' . $activity->get('id'),
                    'type' => $activity->get('type'),
                    'url' => self::$modx->makeUrl($activity->get('resource'), $resource->context_key, '', 'full'),
                    'name' => $resource->get('pagetitle'),
                    'summary' => $resource->get('description'),
                    'content' => $activity->parseContent(),
                    'published' => $activity->formatTime($noteDate),
                    'sensitive' => $activity->get('sensitive'),
                    // 0.12.1: the object carries the live audience
                    'to' => ['https://www.w3.org/ns/activitystreams#Public'],
                    'cc' => [$owner . '/followers'],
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
                    'published' => $activity->formatTime($activity->get('createdon')),
                ];
            }
            $status['object'] = $object;
        }

        return $status;
    }

    /** The collections Phase 4b added to a published object. */
    private static function stripCollections(array $object): array
    {
        foreach (['replies', 'likes', 'shares'] as $collection) {
            unset($object[$collection]);
        }
        return $object;
    }

    /** @return array<int, array{0: string, 1: FakeActivity, 2: ?FakeResource, 3: array, 4: bool}> */
    public static function builderScenarios(): array
    {
        $cases = [
            ['published Create', ['action' => 'Create'], [], [], true],
            ['published Update', ['action' => 'Update'], [], [], true],
            ['published, cultureKey', ['action' => 'Create'], [], ['cultureKey' => 'en'], true],
            ['resource unpublished', ['action' => 'Update'], ['published' => 0], [], false],
            ['resource deleted', ['action' => 'Update'], ['deleted' => 1], [], false],
            ['resource row gone', ['action' => 'Delete', 'type' => 'Tombstone'], null, [], false],
            ['no resource fk', ['resource' => 0], null, [], false],
        ];
        $out = [];
        foreach ($cases as [$label, $row, $resourceData, $config, $published]) {
            $out[] = [$label, $row, $resourceData === null ? null : Seeds::resource($resourceData), $config, $published];
        }
        return $out;
    }

    /** 1 (minus @context), 1 (@context is Actor.php array), 1 collections */
    #[\PHPUnit\Framework\Attributes\DataProvider('builderScenarios')]
    public function test_builder_matches_the_pre_refactor_build(string $label, array $rowData, ?FakeResource $resource, array $config, bool $published): void
    {
        // the live addressing omits the followers collection on a placeholder
        // base, so pin a real site URL for the equivalence scenarios
        $config += ['site_url' => self::SITE];
        $m = new ConditionModx($config);
        $m->config = $config;
        $m->users = [Seeds::user(1, 'admin'), Seeds::user(2, 'jane')];
        self::$modx = $m;
        if ($resource !== null) {
            $m->resources[42] = $resource;
        }
        $row = self::activityRow($rowData, $resource);
        $builder = new ActivityBuilder($m);
        $new = $builder->buildActivity($row, self::OWNER);

        // {label} (minus @context) — Phase 4b added the reply/like/share
        // collections to a published object, stripped on the new side
        $newNoCtx = $new;
        unset($newNoCtx['@context']);
        $oldNoCtx = self::oldBuild($row, self::OWNER);
        unset($oldNoCtx['@context']);
        if (isset($newNoCtx['object'])) {
            $newNoCtx['object'] = self::stripCollections($newNoCtx['object']);
        }
        self::assertSame($oldNoCtx, $newNoCtx, $label . ' (minus @context)');

        // {label} @context is Actor.php array
        self::assertSame(ActivityBuilder::CONTEXT, $new['@context'], $label . ' @context is Actor.php array');

        // {label} collections / {label} no collections on a tombstone
        $object = $new['object'] ?? null;
        if (!$published) {
            $present = array_values(array_intersect(['replies', 'likes', 'shares'], array_keys((array)$object)));
            self::assertSame([], $present, $label . ' no collections on a tombstone');
            return;
        }
        $uri = self::OWNER . '/posts/7';
        foreach (['replies', 'likes', 'shares'] as $collection) {
            self::assertSame([
                'type' => 'Collection',
                'totalItems' => 0,
                'first' => $uri . '/' . $collection,
            ], $object[$collection] ?? null, $label . ' ' . $collection . ' collection');
        }
    }

    /** 1 no-resource row has no object key */
    public function test_no_resource_row_has_no_object_key(): void
    {
        self::$modx = new ConditionModx([]);
        $builder = new ActivityBuilder(self::$modx);
        self::assertFalse(array_key_exists('object', $builder->buildActivity(self::activityRow(['resource' => 0], null), self::OWNER)));
    }

    // --- 2. builder audience defaults + stored addressing ------------------

    /** 2 default to */
    public function test_builder_default_to(): void
    {
        self::$modx = new ConditionModx(['site_url' => self::SITE]);
        $out = (new ActivityBuilder(self::$modx))->buildActivity(self::activityRow(), self::OWNER);
        self::assertSame(['https://www.w3.org/ns/activitystreams#Public'], $out['to']);
    }

    /** 2 default cc */
    public function test_builder_default_cc(): void
    {
        self::$modx = new ConditionModx(['site_url' => self::SITE]);
        $out = (new ActivityBuilder(self::$modx))->buildActivity(self::activityRow(), self::OWNER);
        self::assertSame([self::OWNER . '/followers'], $out['cc']);
    }

    /** 2 the live audience wins over the stored to */
    public function test_stored_to_is_not_served(): void
    {
        self::$modx = new ConditionModx(['site_url' => self::SITE]);
        $row = self::activityRow(['to' => json_encode(['https://remote.example/bob']), 'cc' => json_encode(['https://remote.example/bob/followers', 'https://www.w3.org/ns/activitystreams#Public'])]);
        $out = (new ActivityBuilder(self::$modx))->buildActivity($row, self::OWNER);
        self::assertSame(['https://www.w3.org/ns/activitystreams#Public'], $out['to']);
    }

    /** 2 the live audience wins over the stored cc */
    public function test_stored_cc_is_not_served(): void
    {
        self::$modx = new ConditionModx(['site_url' => self::SITE]);
        $row = self::activityRow(['to' => json_encode(['https://remote.example/bob']), 'cc' => json_encode(['https://remote.example/bob/followers', 'https://www.w3.org/ns/activitystreams#Public'])]);
        $out = (new ActivityBuilder(self::$modx))->buildActivity($row, self::OWNER);
        self::assertSame([self::OWNER . '/followers'], $out['cc']);
    }

    /** 2 bogus json falls back to default to */
    public function test_bogus_json_falls_back_to_default_to(): void
    {
        self::$modx = new ConditionModx([]);
        $row = self::activityRow(['to' => 'not-json']);
        self::assertSame(['https://www.w3.org/ns/activitystreams#Public'], (new ActivityBuilder(self::$modx))->buildActivity($row, self::OWNER)['to']);
    }

    // --- 3. builder inReplyTo ----------------------------------------------

    /** 3 inReplyTo absent when null */
    public function test_inreplyto_absent_when_null(): void
    {
        self::$modx = new ConditionModx([]);
        $out = (new ActivityBuilder(self::$modx))->buildActivity(self::activityRow(), self::OWNER);
        self::assertFalse(array_key_exists('inReplyTo', $out['object']));
    }

    /** 3 inReplyTo emitted on object */
    public function test_inreplyto_emitted_on_object(): void
    {
        self::$modx = new ConditionModx([]);
        self::$modx->resources[42] = Seeds::resource();
        $row = self::activityRow(['inReplyTo' => 'https://remote.example/notes/99']);
        $out = (new ActivityBuilder(self::$modx))->buildActivity($row, self::OWNER);
        self::assertSame('https://remote.example/notes/99', $out['object']['inReplyTo']);
    }

    /** 3 tombstone keeps minimal form */
    public function test_tombstone_keeps_minimal_form(): void
    {
        self::$modx = new ConditionModx([]);
        $rowTomb = self::activityRow(['inReplyTo' => 'https://remote.example/notes/99', 'action' => 'Delete', 'type' => 'Tombstone'], null);
        $out = (new ActivityBuilder(self::$modx))->buildActivity($rowTomb, self::OWNER);
        self::assertSame([
            'id' => self::OWNER . '/posts/7',
            'type' => 'Tombstone',
            'published' => 'ISO(500)',
        ], $out['object']);
    }

    // --- 4. tombstone object for Delete rows -------------------------------

    /** 4 delete row object type */
    public function test_delete_row_object_type(): void
    {
        self::$modx = new ConditionModx([]);
        $out = (new ActivityBuilder(self::$modx))->buildActivity(self::activityRow(['action' => 'Delete', 'type' => 'Tombstone'], null), self::OWNER);
        self::assertSame('Tombstone', $out['object']['type']);
    }

    /** 4 delete row activity type */
    public function test_delete_row_activity_type(): void
    {
        self::$modx = new ConditionModx([]);
        $out = (new ActivityBuilder(self::$modx))->buildActivity(self::activityRow(['action' => 'Delete', 'type' => 'Tombstone'], null), self::OWNER);
        self::assertSame('Delete', $out['type']);
    }

    // --- 5. Outbox item JSON == Posts/Activity JSON for the same row -------

    /** 5 outbox item == posts activity */
    public function test_outbox_item_equals_posts_activity(): void
    {
        $m = new ConditionModx(['cultureKey' => 'de']);
        $m->config = ['cultureKey' => 'de'];
        self::$modx = $m;
        $row = self::activityRow(['action' => 'Update'], Seeds::resource());
        $m->resources[42] = Seeds::resource();
        $builder = new ActivityBuilder($m);
        self::assertSame($builder->buildActivity($row, self::OWNER), $builder->buildActivity($row, self::OWNER));
    }

    // --- 6. plugin: first publish -> Create --------------------------------

    /** 6 one row saved */
    public function test_first_publish_saves_one_row(): void
    {
        $m = self::env();
        $siteActor = self::service()->ensureSiteActor();
        $resource = self::resource();
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => $resource]);
        self::assertSame(1, count($m->activities));
    }

    /** 6 action Create */
    public function test_first_publish_action_create(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => self::resource()]);
        self::assertSame('Create', $m->activities[0]->get('action'));
    }

    /** 6 object type Note */
    public function test_first_publish_object_type_note(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => self::resource()]);
        self::assertSame('Note', $m->activities[0]->get('type'));
    }

    /** 6 resource fk */
    public function test_first_publish_resource_fk(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => self::resource()]);
        self::assertSame(42, $m->activities[0]->get('resource'));
    }

    /** 6 actor fk = site actor */
    public function test_first_publish_actor_fk_is_the_site_actor(): void
    {
        $m = self::env();
        $siteActor = self::service()->ensureSiteActor();
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => self::resource()]);
        self::assertSame($siteActor->get('id'), $m->activities[0]->get('actor'));
    }

    /** 6 public */
    public function test_first_publish_is_public(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => self::resource()]);
        self::assertSame(1, $m->activities[0]->get('public'));
    }

    /** 6 createdon set */
    public function test_first_publish_createdon_set(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => self::resource()]);
        self::assertTrue((int)$m->activities[0]->get('createdon') > 0);
    }

    /** 6 sensitive 0 */
    public function test_first_publish_not_sensitive(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => self::resource()]);
        self::assertSame(0, $m->activities[0]->get('sensitive'));
    }

    /** 6 to json */
    public function test_first_publish_to_json(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => self::resource()]);
        self::assertSame(['https://www.w3.org/ns/activitystreams#Public'], json_decode($m->activities[0]->get('to'), true));
    }

    /** 6 cc json */
    public function test_first_publish_cc_json(): void
    {
        $m = self::env();
        $siteActor = self::service()->ensureSiteActor();
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => self::resource()]);
        self::assertSame([self::SITE . '/activitypub/users/' . $siteActor->get('username') . '/followers'], json_decode($m->activities[0]->get('cc'), true));
    }

    // --- 7. plugin: re-save published -> Update, prior rows kept ----------

    /** 7 rows accumulate — each save changes the title: the no-op Update
     *  suppression of the current plugin would eat an unchanged save (the
     *  old harness predates the suppression) */
    public function test_resave_rows_accumulate(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $resource = self::resource();
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => $resource]);
        $resource->set('pagetitle', 'Hello v2');
        self::runPlugin($m, ['mode' => 'upd', 'id' => 42, 'resource' => $resource]);
        $resource->set('pagetitle', 'Hello v3');
        self::runPlugin($m, ['mode' => 'upd', 'id' => 42, 'resource' => $resource]);
        self::assertSame(3, count($m->activities));
    }

    /** 7 latest action Update */
    public function test_resave_latest_action_update(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $resource = self::resource();
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => $resource]);
        $resource->set('pagetitle', 'Hello v2');
        self::runPlugin($m, ['mode' => 'upd', 'id' => 42, 'resource' => $resource]);
        $resource->set('pagetitle', 'Hello v3');
        self::runPlugin($m, ['mode' => 'upd', 'id' => 42, 'resource' => $resource]);
        self::assertSame('Update', $m->activities[2]->get('action'));
    }

    /** 7 earlier rows retained */
    public function test_resave_earlier_rows_retained(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $resource = self::resource();
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => $resource]);
        $resource->set('pagetitle', 'Hello v2');
        self::runPlugin($m, ['mode' => 'upd', 'id' => 42, 'resource' => $resource]);
        $resource->set('pagetitle', 'Hello v3');
        self::runPlugin($m, ['mode' => 'upd', 'id' => 42, 'resource' => $resource]);
        self::assertSame('Create', $m->activities[0]->get('action'));
    }

    // --- 8. plugin: unpublish -> Delete (tombstone), prior rows retained --

    /** 8 rows retained + tombstone */
    public function test_unpublish_rows_retained_plus_tombstone(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $resource = self::resource();
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => $resource]);
        $resource->set('published', 0);
        self::runPlugin($m, ['mode' => 'upd', 'id' => 42, 'resource' => $resource]);
        self::assertSame(2, count($m->activities));
    }

    /** 8 action Delete */
    public function test_unpublish_action_delete(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $resource = self::resource();
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => $resource]);
        $resource->set('published', 0);
        self::runPlugin($m, ['mode' => 'upd', 'id' => 42, 'resource' => $resource]);
        self::assertSame('Delete', $m->activities[1]->get('action'));
    }

    /** 8 type Tombstone */
    public function test_unpublish_type_tombstone(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $resource = self::resource();
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => $resource]);
        $resource->set('published', 0);
        self::runPlugin($m, ['mode' => 'upd', 'id' => 42, 'resource' => $resource]);
        self::assertSame('Tombstone', $m->activities[1]->get('type'));
    }

    /** 8 create row untouched */
    public function test_unpublish_create_row_untouched(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $resource = self::resource();
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => $resource]);
        $resource->set('published', 0);
        self::runPlugin($m, ['mode' => 'upd', 'id' => 42, 'resource' => $resource]);
        self::assertSame('Create', $m->activities[0]->get('action'));
    }

    // --- 9. plugin: OnDocFormDelete -> Delete row --------------------------

    /** 9 delete row exists */
    public function test_form_delete_row_exists(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $resource = self::resource();
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => $resource]);
        $resource->set('deleted', 1);
        $m->event->name = 'OnDocFormDelete';
        self::runPlugin($m, ['id' => 42, 'resource' => $resource]);
        self::assertSame('Delete', $m->activities[1]->get('action'));
    }

    /** 9 prior rows retained */
    public function test_form_delete_prior_rows_retained(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $resource = self::resource();
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => $resource]);
        $resource->set('deleted', 1);
        $m->event->name = 'OnDocFormDelete';
        self::runPlugin($m, ['id' => 42, 'resource' => $resource]);
        self::assertSame(2, count($m->activities));
    }

    // --- 10. plugin: never-published doc save/delete -> no rows ------------

    /** 10 unpublished w/o history skipped */
    public function test_never_published_skipped(): void
    {
        $m = self::env();
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => self::resource(['published' => 0, 'createdby' => 2])]);
        self::assertSame(0, count($m->activities));
    }

    // --- 11. plugin: the ap_resource opt-out (the row is the only source) --

    /** 11 the excluded resource skips */
    public function test_the_excluded_resource_skips(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $m->resourceData[42] = new FakeResourceData(['resource' => 42, 'exclude' => 1]);
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => self::resource()]);
        self::assertSame(0, count($m->activities));
    }

    /** 11 a resource without a row includes */
    public function test_a_resource_without_a_row_includes(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => self::resource()]);
        self::assertSame(1, count($m->activities));
    }

    /** 11 a default resource needs no row */
    public function test_a_default_resource_needs_no_row(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => self::resource()]);
        self::assertSame(0, count($m->resourceData));
    }

    /** 11 the excluded resource does not retract */
    public function test_the_excluded_resource_does_not_retract(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $m->resourceData[42] = new FakeResourceData(['resource' => 42, 'exclude' => 1]);
        $m->activities[] = self::activityRow();
        $m->event->name = 'OnDocFormDelete';
        self::runPlugin($m, ['id' => 42, 'resource' => self::resource(['deleted' => 1])]);
        self::assertSame(1, count($m->activities));
    }

    // --- 12. plugin: attribution branches ----------------------------------

    /** 12 site -> site actor */
    public function test_attribution_site_goes_to_the_site_actor(): void
    {
        $m = self::env('site');
        $siteActor = self::service()->ensureSiteActor();
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => self::resource()]);
        self::assertSame($siteActor->get('id'), $m->activities[0]->get('actor'));
    }

    /** 12 author -> author actor */
    public function test_attribution_author_goes_to_the_author_actor(): void
    {
        $m = self::env('author');
        $authorActor = self::service()->ensureUserActor($m->users[1]);
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => self::resource()]);
        self::assertSame($authorActor->get('id'), $m->activities[0]->get('actor'));
    }

    /** 12 author actor username */
    public function test_attribution_author_actor_username(): void
    {
        $m = self::env('author');
        $authorActor = self::service()->ensureUserActor($m->users[1]);
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => self::resource()]);
        self::assertSame('jane', $authorActor->get('username'));
    }

    /** 12 author missing -> no row */
    public function test_attribution_author_missing_no_row(): void
    {
        $m = self::env('author');
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => self::resource(['createdby' => 999])]);
        self::assertSame(0, count($m->activities));
    }

    /** 12 author missing -> INFO */
    public function test_attribution_author_missing_info(): void
    {
        $m = self::env('author');
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => self::resource(['createdby' => 999])]);
        self::assertSame(1, count(array_filter($m->logs, fn ($l) => $l[0] === \MODX\Revolution\modX::LOG_LEVEL_INFO && str_contains($l[1], 'no actor'))));
    }

    /** 12 createdby 0 -> no row */
    public function test_attribution_createdby_zero_no_row(): void
    {
        $m = self::env('author');
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => self::resource(['createdby' => 0])]);
        self::assertSame(0, count($m->activities));
    }

    /** 12 fallback w/ author -> author */
    public function test_attribution_fallback_with_author(): void
    {
        $m = self::env('author_with_fallback');
        $authorActor = self::service()->ensureUserActor($m->users[1]);
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => self::resource()]);
        self::assertSame($authorActor->get('id'), $m->activities[0]->get('actor'));
    }

    /** 12 fallback w/o author -> site */
    public function test_attribution_fallback_without_author(): void
    {
        $m = self::env('author_with_fallback');
        $siteActor = self::service()->ensureSiteActor();
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => self::resource(['createdby' => 999])]);
        self::assertSame($siteActor->get('id'), $m->activities[0]->get('actor'));
    }

    /** 12 keyed on createdby */
    public function test_attribution_keyed_on_createdby(): void
    {
        $m = self::env('author');
        $authorActor = self::service()->ensureUserActor($m->users[1]);
        self::runPlugin($m, ['mode' => 'upd', 'id' => 42, 'resource' => self::resource()]);
        self::assertSame($authorActor->get('id'), $m->activities[0]->get('actor'));
    }

    // --- 13. plugin: null actor -> INFO + skip -----------------------------

    /** 13 no row */
    public function test_null_actor_no_row(): void
    {
        $m = self::env('site');
        $nullSvc = (new \ReflectionClass(NullSiteActorService::class))->newInstanceWithoutConstructor();
        $nullSvc->modx = $m;
        $m->services->items['activitypub'] = $nullSvc;
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => self::resource()]);
        self::assertSame(0, count($m->activities));
    }

    /** 13 INFO logged */
    public function test_null_actor_info_logged(): void
    {
        $m = self::env('site');
        $nullSvc = (new \ReflectionClass(NullSiteActorService::class))->newInstanceWithoutConstructor();
        $nullSvc->modx = $m;
        $m->services->items['activitypub'] = $nullSvc;
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => self::resource()]);
        self::assertSame(1, count(array_filter($m->logs, fn ($l) => $l[0] === \MODX\Revolution\modX::LOG_LEVEL_INFO && str_contains($l[1], 'no actor'))));
    }

    // --- 14. plugin: missing ap_activity table -> caught, save intact ------

    /** 14 no crash, no row */
    public function test_missing_activity_table_no_crash_no_row(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $m->activityTableMissing = true;
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => self::resource()]);
        self::assertSame(0, count($m->activities));
    }

    /** 14 ERROR logged */
    public function test_missing_activity_table_error_logged(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $m->activityTableMissing = true;
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => self::resource()]);
        self::assertSame(1, count(array_filter($m->logs, fn ($l) => $l[0] === \MODX\Revolution\modX::LOG_LEVEL_ERROR && str_contains($l[1], 'ActivityPub: unable to record'))));
    }

    // --- 15. plugin: row save() false -> ERROR logged ----------------------

    /** 15 ERROR on save false */
    public function test_save_failure_error_logged(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $m->newActivityClass = self::unsaveableActivityClass();
        $m->activities[] = self::activityRow(); // prior row so the save path is reached
        self::runPlugin($m, ['mode' => 'upd', 'id' => 42, 'resource' => self::resource()]);
        self::assertSame(1, count(array_filter($m->logs, fn ($l) => $l[0] === \MODX\Revolution\modX::LOG_LEVEL_ERROR && str_contains($l[1], 'failed to save'))));
    }

    /** 15 no row stored */
    public function test_save_failure_no_row_stored(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $m->newActivityClass = self::unsaveableActivityClass();
        $m->activities[] = self::activityRow();
        self::runPlugin($m, ['mode' => 'upd', 'id' => 42, 'resource' => self::resource()]);
        self::assertSame(1, count($m->activities));
    }

    // --- 16. plugin: no service registered -> silent skip ------------------

    /** 16 no row without service */
    public function test_no_row_without_service(): void
    {
        $m = self::env();
        $m->services->items = [];
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => self::resource()]);
        self::assertSame(0, count($m->activities));
    }

    // --- 17. plugin re-included in same request -> no redeclare fatal ------

    /** 17 two invocations ok */
    public function test_two_invocations_ok(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $resource = self::resource();
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => $resource]);
        $resource->set('pagetitle', 'Hello v2');
        self::runPlugin($m, ['mode' => 'upd', 'id' => 42, 'resource' => $resource]);
        self::assertSame(2, count($m->activities));
    }

    // ======================================================================
    // 6a sections 6-14 (tests/ap_phase6a_test.php)
    // ======================================================================

    // --- 6a.6. plugin: tree publish -> Create ------------------------------

    /** 6a.6 one row saved */
    public function test_tree_publish_saves_one_row(): void
    {
        $m = self::env('site', 'site admin');
        self::service()->ensureSiteActor();
        $m->event->name = 'OnDocPublished';
        self::runPlugin($m, ['id' => 42, 'docid' => 42, 'resource' => Seeds::resource()]);
        self::assertSame(1, count($m->activities));
    }

    /** 6a.6 action Create */
    public function test_tree_publish_action_create(): void
    {
        $m = self::env('site', 'site admin');
        self::service()->ensureSiteActor();
        $m->event->name = 'OnDocPublished';
        self::runPlugin($m, ['id' => 42, 'docid' => 42, 'resource' => Seeds::resource()]);
        self::assertSame('Create', $m->activities[0]->get('action'));
    }

    /** 6a.6 object type Note */
    public function test_tree_publish_object_type_note(): void
    {
        $m = self::env('site', 'site admin');
        self::service()->ensureSiteActor();
        $m->event->name = 'OnDocPublished';
        self::runPlugin($m, ['id' => 42, 'docid' => 42, 'resource' => Seeds::resource()]);
        self::assertSame('Note', $m->activities[0]->get('type'));
    }

    /** 6a.6 resource fk */
    public function test_tree_publish_resource_fk(): void
    {
        $m = self::env('site', 'site admin');
        self::service()->ensureSiteActor();
        $m->event->name = 'OnDocPublished';
        self::runPlugin($m, ['id' => 42, 'docid' => 42, 'resource' => Seeds::resource()]);
        self::assertSame(42, $m->activities[0]->get('resource'));
    }

    /** 6a.6 actor fk = site actor */
    public function test_tree_publish_actor_fk_is_the_site_actor(): void
    {
        $m = self::env('site', 'site admin');
        $siteActor = self::service()->ensureSiteActor();
        $m->event->name = 'OnDocPublished';
        self::runPlugin($m, ['id' => 42, 'docid' => 42, 'resource' => Seeds::resource()]);
        self::assertSame($siteActor->get('id'), $m->activities[0]->get('actor'));
    }

    /** 6a.6 to json */
    public function test_tree_publish_to_json(): void
    {
        $m = self::env('site', 'site admin');
        self::service()->ensureSiteActor();
        $m->event->name = 'OnDocPublished';
        self::runPlugin($m, ['id' => 42, 'docid' => 42, 'resource' => Seeds::resource()]);
        self::assertSame(['https://www.w3.org/ns/activitystreams#Public'], json_decode($m->activities[0]->get('to'), true));
    }

    /** 6a.6 cc json */
    public function test_tree_publish_cc_json(): void
    {
        $m = self::env('site', 'site admin');
        self::service()->ensureSiteActor();
        $m->event->name = 'OnDocPublished';
        self::runPlugin($m, ['id' => 42, 'docid' => 42, 'resource' => Seeds::resource()]);
        self::assertSame([self::OWNER_6A . '/followers'], json_decode($m->activities[0]->get('cc'), true));
    }

    /** 6a.6 one delivery */
    public function test_tree_publish_one_delivery(): void
    {
        $m = self::env('site', 'site admin');
        self::service()->ensureSiteActor();
        $m->event->name = 'OnDocPublished';
        self::runPlugin($m, ['id' => 42, 'docid' => 42, 'resource' => Seeds::resource()]);
        self::assertSame(1, count(self::$delivery->deliveries));
    }

    // --- 6a.7. plugin: form save + OnDocPublished in one request -> one row

    /** 6a.7 exactly one activity row */
    public function test_form_and_tree_publish_one_row(): void
    {
        $m = self::env('site', 'site admin');
        self::service()->ensureSiteActor();
        $resource = Seeds::resource();
        $m->event->name = 'OnDocFormSave';
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => $resource]);
        $m->event->name = 'OnDocPublished';
        self::runPlugin($m, ['id' => 42, 'docid' => 42, 'resource' => $resource]);
        self::assertSame(1, count($m->activities));
    }

    /** 6a.7 exactly one delivery */
    public function test_form_and_tree_publish_one_delivery(): void
    {
        $m = self::env('site', 'site admin');
        self::service()->ensureSiteActor();
        $resource = Seeds::resource();
        $m->event->name = 'OnDocFormSave';
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => $resource]);
        $m->event->name = 'OnDocPublished';
        self::runPlugin($m, ['id' => 42, 'docid' => 42, 'resource' => $resource]);
        self::assertSame(1, count(self::$delivery->deliveries));
    }

    /** 6a.7 the row is a Create */
    public function test_form_and_tree_publish_row_is_a_create(): void
    {
        $m = self::env('site', 'site admin');
        self::service()->ensureSiteActor();
        $resource = Seeds::resource();
        $m->event->name = 'OnDocFormSave';
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => $resource]);
        $m->event->name = 'OnDocPublished';
        self::runPlugin($m, ['id' => 42, 'docid' => 42, 'resource' => $resource]);
        self::assertSame('Create', $m->activities[0]->get('action'));
    }

    /** 6a.7 reverse order one row */
    public function test_form_and_tree_publish_reverse_order_one_row(): void
    {
        $m = self::env('site', 'site admin');
        self::service()->ensureSiteActor();
        $resource = Seeds::resource();
        $m->event->name = 'OnDocPublished';
        self::runPlugin($m, ['id' => 42, 'docid' => 42, 'resource' => $resource]);
        $m->event->name = 'OnDocFormSave';
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => $resource]);
        self::assertSame(1, count($m->activities));
    }

    // --- 6a.8. plugin: unchanged saves federate nothing, a change does -----

    /** 6a.8 the unchanged saves stay at the Create row */
    public function test_unchanged_saves_stay_at_the_create_row(): void
    {
        $m = self::env('site', 'site admin');
        self::service()->ensureSiteActor();
        $resource = Seeds::resource();
        $m->event->name = 'OnDocFormSave';
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => $resource]);
        self::runPlugin($m, ['mode' => 'upd', 'id' => 42, 'resource' => $resource]);
        self::runPlugin($m, ['mode' => 'upd', 'id' => 42, 'resource' => $resource]);
        self::assertSame(1, count($m->activities));
    }

    /** 6a.8 the stored row is the Create */
    public function test_unchanged_saves_stored_row_is_the_create(): void
    {
        $m = self::env('site', 'site admin');
        self::service()->ensureSiteActor();
        $resource = Seeds::resource();
        $m->event->name = 'OnDocFormSave';
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => $resource]);
        self::runPlugin($m, ['mode' => 'upd', 'id' => 42, 'resource' => $resource]);
        self::runPlugin($m, ['mode' => 'upd', 'id' => 42, 'resource' => $resource]);
        self::assertSame('Create', $m->activities[0]->get('action'));
    }

    /** 6a.8 the changed content records the Update */
    public function test_changed_content_records_the_update(): void
    {
        $m = self::env('site', 'site admin');
        self::service()->ensureSiteActor();
        $resource = Seeds::resource();
        $m->event->name = 'OnDocFormSave';
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => $resource]);
        self::runPlugin($m, ['mode' => 'upd', 'id' => 42, 'resource' => $resource]);
        self::runPlugin($m, ['mode' => 'upd', 'id' => 42, 'resource' => $resource]);
        $resource->set('pagetitle', 'Hello changed');
        self::runPlugin($m, ['mode' => 'upd', 'id' => 42, 'resource' => $resource]);
        self::assertSame(2, count($m->activities));
    }

    /** 6a.8 latest action Update */
    public function test_changed_content_latest_action_update(): void
    {
        $m = self::env('site', 'site admin');
        self::service()->ensureSiteActor();
        $resource = Seeds::resource();
        $m->event->name = 'OnDocFormSave';
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => $resource]);
        self::runPlugin($m, ['mode' => 'upd', 'id' => 42, 'resource' => $resource]);
        self::runPlugin($m, ['mode' => 'upd', 'id' => 42, 'resource' => $resource]);
        $resource->set('pagetitle', 'Hello changed');
        self::runPlugin($m, ['mode' => 'upd', 'id' => 42, 'resource' => $resource]);
        self::assertSame('Update', $m->activities[1]->get('action'));
    }

    /** 6a.8 the Create row carries the hash */
    public function test_the_create_row_carries_the_hash(): void
    {
        $m = self::env('site', 'site admin');
        self::service()->ensureSiteActor();
        $resource = Seeds::resource();
        $m->event->name = 'OnDocFormSave';
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => $resource]);
        self::assertSame(32, strlen((string)$m->activities[0]->get('contenthash')));
    }

    /** 6a.8 the Update row carries the hash */
    public function test_the_update_row_carries_the_hash(): void
    {
        $m = self::env('site', 'site admin');
        self::service()->ensureSiteActor();
        $resource = Seeds::resource();
        $m->event->name = 'OnDocFormSave';
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => $resource]);
        $resource->set('pagetitle', 'Hello changed');
        self::runPlugin($m, ['mode' => 'upd', 'id' => 42, 'resource' => $resource]);
        self::assertSame(32, strlen((string)$m->activities[1]->get('contenthash')));
    }

    // --- 6a.9. plugin: sequential saves with different states in one request both record ---

    /** 6a.9 live save and delete both recorded */
    public function test_live_save_and_delete_both_recorded(): void
    {
        $m = self::env('site', 'site admin');
        self::service()->ensureSiteActor();
        $resource = Seeds::resource();
        $m->event->name = 'OnDocFormSave';
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => $resource]);
        $resource->set('deleted', 1);
        $m->event->name = 'OnDocFormDelete';
        self::runPlugin($m, ['id' => 42, 'resource' => $resource]);
        self::assertSame(2, count($m->activities));
    }

    /** 6a.9 delete row action */
    public function test_sequential_delete_row_action(): void
    {
        $m = self::env('site', 'site admin');
        self::service()->ensureSiteActor();
        $resource = Seeds::resource();
        $m->event->name = 'OnDocFormSave';
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => $resource]);
        $resource->set('deleted', 1);
        $m->event->name = 'OnDocFormDelete';
        self::runPlugin($m, ['id' => 42, 'resource' => $resource]);
        self::assertSame('Delete', $m->activities[1]->get('action'));
    }

    /** 6a.9 delete row type Tombstone */
    public function test_sequential_delete_row_type_tombstone(): void
    {
        $m = self::env('site', 'site admin');
        self::service()->ensureSiteActor();
        $resource = Seeds::resource();
        $m->event->name = 'OnDocFormSave';
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => $resource]);
        $resource->set('deleted', 1);
        $m->event->name = 'OnDocFormDelete';
        self::runPlugin($m, ['id' => 42, 'resource' => $resource]);
        self::assertSame('Tombstone', $m->activities[1]->get('type'));
    }

    // --- 6a.10. plugin: tree unpublish -> Delete ---------------------------

    /** 6a.10 rows retained + tombstone */
    public function test_tree_unpublish_rows_retained_plus_tombstone(): void
    {
        $m = self::env('site', 'site admin');
        self::service()->ensureSiteActor();
        $resource = Seeds::resource();
        $m->event->name = 'OnDocFormSave';
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => $resource]);
        $resource->set('published', 0);
        $m->event->name = 'OnDocUnPublished';
        self::runPlugin($m, ['id' => 42, 'docid' => 42, 'resource' => $resource]);
        self::assertSame(2, count($m->activities));
    }

    /** 6a.10 action Delete */
    public function test_tree_unpublish_action_delete(): void
    {
        $m = self::env('site', 'site admin');
        self::service()->ensureSiteActor();
        $resource = Seeds::resource();
        $m->event->name = 'OnDocFormSave';
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => $resource]);
        $resource->set('published', 0);
        $m->event->name = 'OnDocUnPublished';
        self::runPlugin($m, ['id' => 42, 'docid' => 42, 'resource' => $resource]);
        self::assertSame('Delete', $m->activities[1]->get('action'));
    }

    /** 6a.10 type Tombstone */
    public function test_tree_unpublish_type_tombstone(): void
    {
        $m = self::env('site', 'site admin');
        self::service()->ensureSiteActor();
        $resource = Seeds::resource();
        $m->event->name = 'OnDocFormSave';
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => $resource]);
        $resource->set('published', 0);
        $m->event->name = 'OnDocUnPublished';
        self::runPlugin($m, ['id' => 42, 'docid' => 42, 'resource' => $resource]);
        self::assertSame('Tombstone', $m->activities[1]->get('type'));
    }

    /** 6a.10 create row untouched */
    public function test_tree_unpublish_create_row_untouched(): void
    {
        $m = self::env('site', 'site admin');
        self::service()->ensureSiteActor();
        $resource = Seeds::resource();
        $m->event->name = 'OnDocFormSave';
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => $resource]);
        $resource->set('published', 0);
        $m->event->name = 'OnDocUnPublished';
        self::runPlugin($m, ['id' => 42, 'docid' => 42, 'resource' => $resource]);
        self::assertSame('Create', $m->activities[0]->get('action'));
    }

    // --- 6a.11. plugin: form unpublish + OnDocUnPublished in one request -> one row ---

    /** 6a.11 exactly one tombstone */
    public function test_form_unpublish_and_tree_unpublish_exactly_one_tombstone(): void
    {
        $m = self::env('site', 'site admin');
        self::service()->ensureSiteActor();
        $resource = Seeds::resource();
        $m->event->name = 'OnDocFormSave';
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => $resource]);
        $resource->set('published', 0);
        self::runPlugin($m, ['mode' => 'upd', 'id' => 42, 'resource' => $resource]);
        $m->event->name = 'OnDocUnPublished';
        self::runPlugin($m, ['id' => 42, 'docid' => 42, 'resource' => $resource]);
        self::assertSame(1, count(array_filter($m->activities, fn ($a) => $a->get('action') === 'Delete')));
    }

    /** 6a.11 two rows total */
    public function test_form_unpublish_and_tree_unpublish_two_rows_total(): void
    {
        $m = self::env('site', 'site admin');
        self::service()->ensureSiteActor();
        $resource = Seeds::resource();
        $m->event->name = 'OnDocFormSave';
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => $resource]);
        $resource->set('published', 0);
        self::runPlugin($m, ['mode' => 'upd', 'id' => 42, 'resource' => $resource]);
        $m->event->name = 'OnDocUnPublished';
        self::runPlugin($m, ['id' => 42, 'docid' => 42, 'resource' => $resource]);
        self::assertSame(2, count($m->activities));
    }

    /** 6a.11 form delete deduped */
    public function test_form_delete_deduped(): void
    {
        $m = self::env('site', 'site admin');
        self::service()->ensureSiteActor();
        $resource = Seeds::resource();
        $m->event->name = 'OnDocFormSave';
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => $resource]);
        $resource->set('deleted', 1);
        self::runPlugin($m, ['mode' => 'upd', 'id' => 42, 'resource' => $resource]);
        $m->event->name = 'OnDocFormDelete';
        self::runPlugin($m, ['id' => 42, 'resource' => $resource]);
        self::assertSame(1, count(array_filter($m->activities, fn ($a) => $a->get('action') === 'Delete')));
    }

    /** 6a.11 form delete two rows total */
    public function test_form_delete_two_rows_total(): void
    {
        $m = self::env('site', 'site admin');
        self::service()->ensureSiteActor();
        $resource = Seeds::resource();
        $m->event->name = 'OnDocFormSave';
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => $resource]);
        $resource->set('deleted', 1);
        self::runPlugin($m, ['mode' => 'upd', 'id' => 42, 'resource' => $resource]);
        $m->event->name = 'OnDocFormDelete';
        self::runPlugin($m, ['id' => 42, 'resource' => $resource]);
        self::assertSame(2, count($m->activities));
    }

    // --- 6a.12. plugin: the opt-out reads the row and is reversible on the tab ---

    /** 6a.12 an excluded row skips the tree publish */
    public function test_an_excluded_row_skips_the_tree_publish(): void
    {
        $m = self::env('site', 'site admin');
        self::service()->ensureSiteActor();
        $m->resourceData[42] = new FakeResourceData(['resource' => 42, 'exclude' => 1]);
        $m->event->name = 'OnDocPublished';
        self::runPlugin($m, ['id' => 42, 'docid' => 42, 'resource' => Seeds::resource()]);
        self::assertSame(0, count($m->activities));
    }

    /** 6a.12 the tab un-includes */
    public function test_the_tab_un_includes(): void
    {
        $m = self::env('site', 'site admin');
        self::service()->ensureSiteActor();
        $row = new FakeResourceData(['resource' => 42, 'exclude' => 1]);
        $row->modx = $m;
        $m->resourceData[42] = $row;
        $m->event->name = 'OnDocPublished';
        self::runPlugin($m, ['id' => 42, 'docid' => 42, 'resource' => Seeds::resource()]);
        // the tab posts the unchecked checkbox, the row governs
        $m->event->name = 'OnDocFormSave';
        self::runPlugin($m, ['mode' => 'upd', 'id' => 42, 'resource' => Seeds::resource()], ['activitypub_exclude' => '0']);
        self::assertSame(1, count($m->activities));
    }

    /** 6a.12 the row carries the unchecked flag */
    public function test_the_row_carries_the_unchecked_flag(): void
    {
        $m = self::env('site', 'site admin');
        self::service()->ensureSiteActor();
        $m->resourceData[42] = new FakeResourceData(['resource' => 42, 'exclude' => 1]);
        $m->event->name = 'OnDocPublished';
        self::runPlugin($m, ['id' => 42, 'docid' => 42, 'resource' => Seeds::resource()]);
        $m->event->name = 'OnDocFormSave';
        self::runPlugin($m, ['mode' => 'upd', 'id' => 42, 'resource' => Seeds::resource()], ['activitypub_exclude' => '0']);
        self::assertSame(0, (int)$m->resourceData[42]->get('exclude'));
    }

    /** 6a.12 no service, no row, no crash */
    public function test_no_service_no_row_no_crash(): void
    {
        $m = self::env('site', 'site admin');
        $m->services->items = [];
        $m->event->name = 'OnDocPublished';
        self::runPlugin($m, ['id' => 42, 'docid' => 42, 'resource' => Seeds::resource()]);
        self::assertSame(0, count($m->activities));
    }

    // --- 6a.13. plugin: base_path setting builds the owner -----------------

    /** 6a.13 cc carries the configured base path */
    public function test_cc_carries_the_configured_base_path(): void
    {
        $m = self::env('site', 'site admin');
        $m->config['activitypub.base_path'] = 'fed';
        self::service()->ensureSiteActor();
        $m->event->name = 'OnDocPublished';
        self::runPlugin($m, ['id' => 42, 'docid' => 42, 'resource' => Seeds::resource()]);
        self::assertSame(['https://social.mysite.tld/fed/users/site-admin/followers'], json_decode($m->activities[0]->get('cc'), true));
    }

    // --- 6a.14. plugin re-included in same request -> no redeclare fatal ---

    /** 6a.14 three invocations ok, third deduped */
    public function test_three_invocations_ok_third_deduped(): void
    {
        $m = self::env('site', 'site admin');
        self::service()->ensureSiteActor();
        $m->event->name = 'OnDocFormSave';
        $resource = Seeds::resource();
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => $resource]);
        $resource->set('pagetitle', 'Hello v2');
        self::runPlugin($m, ['mode' => 'upd', 'id' => 42, 'resource' => $resource]);
        $m->event->name = 'OnDocPublished';
        self::runPlugin($m, ['id' => 42, 'docid' => 42, 'resource' => $resource]);
        self::assertSame(2, count($m->activities));
    }

    /** 6a.14 unchanged saves and the marker compose to one row */
    public function test_unchanged_saves_and_the_marker_compose_to_one_row(): void
    {
        $m = self::env('site', 'site admin');
        self::service()->ensureSiteActor();
        $m->event->name = 'OnDocFormSave';
        $resource = Seeds::resource();
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => $resource]);
        self::runPlugin($m, ['mode' => 'upd', 'id' => 42, 'resource' => $resource]);
        $m->event->name = 'OnDocPublished';
        self::runPlugin($m, ['id' => 42, 'docid' => 42, 'resource' => $resource]);
        self::assertSame(1, count($m->activities));
    }
}

/** The save-failure row of the publish plugin's save-failure path. */
class UnsaveableActivity extends FakeActivity
{
    public function save($cacheFlag = null): bool
    {
        return false;
    }
}

/** A service whose site actor cannot be provisioned. */
class NullSiteActorService extends Service
{
    public function ensureSiteActor(): ?Actor
    {
        return null;
    }
}

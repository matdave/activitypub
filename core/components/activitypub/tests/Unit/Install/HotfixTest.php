<?php

namespace MatDave\ActivityPub\Tests\Unit\Install;

use MatDave\ActivityPub\Model\Activity;
use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Tests\Support\FakeModx;
use MatDave\ActivityPub\Tests\Support\PluginEvent;
use MatDave\ActivityPub\Tests\Support\Seeds;
use MatDave\ActivityPub\Utils\Delivery;
use PHPUnit\Framework\TestCase;

/**
 * Service::tableExists() pre-flight: with the tables absent,
 * ensureSiteActor()/ensureUserActor() and the publish plugin no-op silently
 * (zero log calls, no rows, no saves, no delivery attempt), the probe
 * memoizes per request, and a fresh service (the next request) boots
 * normally once the resolver ran; with tables present, the plugin and the
 * ensure paths behave exactly as before.
 *
 * Port of tests/ap_hotfix_test.php — one test method per old check(), the
 * old label (1a, 1b, ...) named in a comment on the matching assertion.
 */
final class HotfixTest extends TestCase
{
    private const INSTALLED_CONFIG = ['activitypub.nodeName' => 'Pre Install'];

    private static function service(FakeModx $modx): Service
    {
        $svc = (new \ReflectionClass(Service::class))->newInstanceWithoutConstructor();
        $svc->modx = $modx;
        return $svc;
    }

    /** The pre-install window: nothing created yet, the site user exists. */
    private static function preInstallEnv(): array
    {
        $modx = new FakeModx(self::INSTALLED_CONFIG);
        $modx->existingTables = [];
        $modx->users = [['id' => 1]];
        return [$modx, self::service($modx)];
    }

    /** The plugin environment: service on the DI seam, recorded delivery. */
    private static function pluginEnv(array $existingTables): array
    {
        $modx = new FakeModx(self::INSTALLED_CONFIG + ['site_url' => 'https://social.mysite.tld/']);
        $modx->existingTables = $existingTables;
        $modx->users = [['id' => 1]];
        $svc = self::service($modx);
        $delivery = new RecordingDelivery($modx);
        $svc->setDelivery($delivery);
        $modx->services->items['activitypub'] = $svc;
        return [$modx, $svc, $delivery];
    }

    /** The resolver half-way: the actor table exists, the activity table does not. */
    private static function halfInstalledEnv(): array
    {
        $modx = new FakeModx();
        $modx->existingTables = ['modx_ap_actor'];
        $modx->users = [['id' => 1]];
        return [$modx, self::service($modx)];
    }

    // --- section 1: install window: Actor table ABSENT -> ensureSiteActor no-ops silently ---

    /** 1a */
    public function test_ensure_site_actor_returns_null_pre_install(): void
    {
        [$modx, $svc] = self::preInstallEnv();
        self::assertNull($svc->ensureSiteActor());
    }

    /** 1b */
    public function test_ensure_site_actor_logs_nothing_pre_install(): void
    {
        [$modx, $svc] = self::preInstallEnv();
        $svc->ensureSiteActor();
        self::assertSame(0, count($modx->logs));
    }

    /** 1c */
    public function test_ensure_site_actor_creates_no_actor_objects_pre_install(): void
    {
        [$modx, $svc] = self::preInstallEnv();
        $svc->ensureSiteActor();
        self::assertSame(0, count($modx->actors));
    }

    /** 1d */
    public function test_ensure_site_actor_never_attempts_a_save_pre_install(): void
    {
        [$modx, $svc] = self::preInstallEnv();
        $svc->ensureSiteActor();
        self::assertSame(0, array_sum(array_map(fn($a) => $a->saved, $modx->actors)));
    }

    /** 1e */
    public function test_ensure_site_actor_probes_once_pre_install(): void
    {
        [$modx, $svc] = self::preInstallEnv();
        $svc->ensureSiteActor();
        self::assertSame(1, $modx->pdo->probes);
    }

    // --- section 2: same request: repeated calls stay silent and probe nothing ---

    /** 2a */
    public function test_repeated_ensure_still_null(): void
    {
        [$modx, $svc] = self::preInstallEnv();
        $svc->ensureSiteActor();
        self::assertNull($svc->ensureSiteActor());
    }

    /** 2b */
    public function test_ensure_user_actor_null_too(): void
    {
        [$modx, $svc] = self::preInstallEnv();
        $svc->ensureSiteActor();
        self::assertNull($svc->ensureUserActor(Seeds::user(2, 'jane')));
    }

    /** 2c */
    public function test_repeated_ensure_still_logs_nothing(): void
    {
        [$modx, $svc] = self::preInstallEnv();
        $svc->ensureSiteActor();
        $svc->ensureSiteActor();
        $svc->ensureUserActor(Seeds::user(2, 'jane'));
        self::assertSame(0, count($modx->logs));
    }

    /** 2d */
    public function test_probe_memoized_still_one(): void
    {
        [$modx, $svc] = self::preInstallEnv();
        $svc->ensureSiteActor();
        $svc->ensureSiteActor();
        $svc->ensureUserActor(Seeds::user(2, 'jane'));
        self::assertSame(1, $modx->pdo->probes);
    }

    /** 2e */
    public function test_repeated_ensure_still_no_actors(): void
    {
        [$modx, $svc] = self::preInstallEnv();
        $svc->ensureSiteActor();
        $svc->ensureSiteActor();
        $svc->ensureUserActor(Seeds::user(2, 'jane'));
        self::assertSame(0, count($modx->actors));
    }

    // --- section 3: resolver ran: next request (fresh service) boots the actor ---

    /** 3a */
    public function test_actor_created_after_install(): void
    {
        [$modx, $svc] = self::preInstallEnv();
        $svc->ensureSiteActor();
        $modx->existingTables = ['modx_ap_actor', 'modx_ap_activity'];
        $actor = self::service($modx)->ensureSiteActor();
        self::assertSame('pre-install', $actor?->get('username'));
    }

    /** 3b */
    public function test_actor_fullname_from_node_name_after_install(): void
    {
        [$modx, $svc] = self::preInstallEnv();
        $svc->ensureSiteActor();
        $modx->existingTables = ['modx_ap_actor', 'modx_ap_activity'];
        $actor = self::service($modx)->ensureSiteActor();
        self::assertSame('Pre Install', $actor?->get('fullname'));
    }

    /** 3c */
    public function test_zero_log_calls_after_install(): void
    {
        [$modx, $svc] = self::preInstallEnv();
        $svc->ensureSiteActor();
        $modx->existingTables = ['modx_ap_actor', 'modx_ap_activity'];
        self::service($modx)->ensureSiteActor();
        self::assertSame(0, count($modx->logs));
    }

    /** 3d — one probe per table per service instance: 1 (svc) + 1 actor + 1 alias (allocation) */
    public function test_one_probe_per_fresh_service(): void
    {
        [$modx, $svc] = self::preInstallEnv();
        $svc->ensureSiteActor();
        $modx->existingTables = ['modx_ap_actor', 'modx_ap_activity'];
        self::service($modx)->ensureSiteActor();
        self::assertSame(3, $modx->pdo->probes);
    }

    /** 3e */
    public function test_memoized_per_request_no_extra_probes(): void
    {
        [$modx, $svc] = self::preInstallEnv();
        $svc->ensureSiteActor();
        $modx->existingTables = ['modx_ap_actor', 'modx_ap_activity'];
        $svc2 = self::service($modx);
        $svc2->ensureSiteActor();
        $svc2->tableExists(Actor::class);
        self::assertSame(3, $modx->pdo->probes);
    }

    /** 3f */
    public function test_idempotent_saved_once(): void
    {
        [$modx, $svc] = self::preInstallEnv();
        $svc->ensureSiteActor();
        $modx->existingTables = ['modx_ap_actor', 'modx_ap_activity'];
        $svc2 = self::service($modx);
        $actor = $svc2->ensureSiteActor();
        $svc2->ensureSiteActor();
        self::assertSame(1, $actor->saved);
    }

    // --- section 4: tableExists/tablesReady semantics ---------------------

    /** 4a */
    public function test_actor_table_exists_when_half_installed(): void
    {
        [$modx, $svc] = self::halfInstalledEnv();
        self::assertTrue($svc->tableExists(Actor::class));
    }

    /** 4b */
    public function test_activity_table_missing_when_half_installed(): void
    {
        [$modx, $svc] = self::halfInstalledEnv();
        self::assertFalse($svc->tableExists(Activity::class));
    }

    /** 4c */
    public function test_tables_ready_false_when_half_installed(): void
    {
        [$modx, $svc] = self::halfInstalledEnv();
        self::assertFalse($svc->tablesReady());
    }

    /** 4d */
    public function test_two_probes_one_per_class(): void
    {
        [$modx, $svc] = self::halfInstalledEnv();
        $svc->tableExists(Actor::class);
        $svc->tableExists(Activity::class);
        self::assertSame(2, $modx->pdo->probes);
    }

    /** 4e */
    public function test_tables_ready_memoized(): void
    {
        [$modx, $svc] = self::halfInstalledEnv();
        $svc->tablesReady();
        $svc->tableExists(Activity::class);
        self::assertSame(2, $modx->pdo->probes);
    }

    /** 4f */
    public function test_memoized_result_survives_table_changes_within_a_request(): void
    {
        [$modx, $svc] = self::halfInstalledEnv();
        self::assertTrue($svc->tableExists(Actor::class));
        $modx->existingTables = [];
        self::assertTrue($svc->tableExists(Actor::class));
    }

    // --- section 5: install window: publish plugin skips silently ---------

    /** 5a */
    public function test_plugin_writes_no_activity_row_pre_install(): void
    {
        [$modx, $svc, $delivery] = self::pluginEnv([]);
        $modx->event->name = 'OnDocFormSave';
        PluginEvent::run($modx, ['mode' => 'new', 'resource' => Seeds::resource()]);
        self::assertSame(0, count($modx->activities));
    }

    /** 5b */
    public function test_plugin_makes_no_delivery_attempt_pre_install(): void
    {
        [$modx, $svc, $delivery] = self::pluginEnv([]);
        $modx->event->name = 'OnDocFormSave';
        PluginEvent::run($modx, ['mode' => 'new', 'resource' => Seeds::resource()]);
        self::assertSame(0, $delivery->calls);
    }

    /** 5c */
    public function test_plugin_logs_nothing_pre_install(): void
    {
        [$modx, $svc, $delivery] = self::pluginEnv([]);
        $modx->event->name = 'OnDocFormSave';
        PluginEvent::run($modx, ['mode' => 'new', 'resource' => Seeds::resource()]);
        self::assertSame(0, count($modx->logs));
    }

    /** 5d */
    public function test_plugin_creates_no_actor_pre_install(): void
    {
        [$modx, $svc, $delivery] = self::pluginEnv([]);
        $modx->event->name = 'OnDocFormSave';
        PluginEvent::run($modx, ['mode' => 'new', 'resource' => Seeds::resource()]);
        self::assertSame(0, count($modx->actors));
    }

    /** 5e */
    public function test_tree_publish_also_silent_pre_install(): void
    {
        [$modx, $svc, $delivery] = self::pluginEnv([]);
        $modx->event->name = 'OnDocPublished';
        PluginEvent::run($modx, ['resource' => Seeds::resource()]);
        self::assertSame(0, count($modx->activities) + count($modx->logs) + $delivery->calls);
    }

    // --- section 6: tables PRESENT: plugin behaves exactly as before the hotfix ---

    /** 6a */
    public function test_plugin_records_the_row_with_tables_present(): void
    {
        [$modx, $svc, $delivery] = self::pluginEnv(['modx_ap_actor', 'modx_ap_activity']);
        $modx->event->name = 'OnDocFormSave';
        PluginEvent::run($modx, ['mode' => 'new', 'resource' => Seeds::resource()]);
        self::assertSame(1, count($modx->activities));
    }

    /** 6b */
    public function test_plugin_attributes_the_row_to_the_site_actor(): void
    {
        [$modx, $svc, $delivery] = self::pluginEnv(['modx_ap_actor', 'modx_ap_activity']);
        $modx->event->name = 'OnDocFormSave';
        PluginEvent::run($modx, ['mode' => 'new', 'resource' => Seeds::resource()]);
        self::assertSame($modx->actors[0]?->get('id'), $modx->activities[0]?->get('actor'));
    }

    /** 6c */
    public function test_plugin_delivers_with_tables_present(): void
    {
        [$modx, $svc, $delivery] = self::pluginEnv(['modx_ap_actor', 'modx_ap_activity']);
        $modx->event->name = 'OnDocFormSave';
        PluginEvent::run($modx, ['mode' => 'new', 'resource' => Seeds::resource()]);
        self::assertSame(1, $delivery->calls);
    }

    /** 6d */
    public function test_plugin_records_a_create_action(): void
    {
        [$modx, $svc, $delivery] = self::pluginEnv(['modx_ap_actor', 'modx_ap_activity']);
        $modx->event->name = 'OnDocFormSave';
        PluginEvent::run($modx, ['mode' => 'new', 'resource' => Seeds::resource()]);
        self::assertSame('Create', $modx->activities[0]?->get('action'));
    }

    /** 6e */
    public function test_tree_event_dedupe_same_resource_and_state_in_one_request(): void
    {
        [$modx, $svc, $delivery] = self::pluginEnv(['modx_ap_actor', 'modx_ap_activity']);
        $modx->event->name = 'OnDocFormSave';
        PluginEvent::run($modx, ['mode' => 'new', 'resource' => Seeds::resource()]);
        $modx->event->name = 'OnDocPublished';
        PluginEvent::run($modx, ['resource' => Seeds::resource(['pagetitle' => 'tree event'])]);
        self::assertSame(1, count($modx->activities));
    }

    // --- section 7: tables PRESENT: ensureSiteActor unchanged (phase2 covers the matrix) ---

    /** 7a */
    public function test_ensure_site_actor_username_slug_unchanged(): void
    {
        $modx = new FakeModx(['activitypub.nodeName' => 'My Cool Site!']);
        $modx->users = [['id' => 1], ['id' => 2]];
        $a1 = self::service($modx)->ensureSiteActor();
        self::assertSame('my-cool-site', $a1?->get('username'));
    }

    /** 7b */
    public function test_ensure_site_actor_type_person_unchanged(): void
    {
        $modx = new FakeModx(['activitypub.nodeName' => 'My Cool Site!']);
        $modx->users = [['id' => 1], ['id' => 2]];
        $a1 = self::service($modx)->ensureSiteActor();
        self::assertSame('Person', $a1?->get('type'));
    }

    /** 7c */
    public function test_ensure_site_actor_saved_once_unchanged(): void
    {
        $modx = new FakeModx(['activitypub.nodeName' => 'My Cool Site!']);
        $modx->users = [['id' => 1], ['id' => 2]];
        $a1 = self::service($modx)->ensureSiteActor();
        self::assertSame(1, $a1->saved);
    }

    /** 7d */
    public function test_ensure_site_actor_idempotent_unchanged(): void
    {
        $modx = new FakeModx(['activitypub.nodeName' => 'My Cool Site!']);
        $modx->users = [['id' => 1], ['id' => 2]];
        $svc = self::service($modx);
        $a1 = $svc->ensureSiteActor();
        self::assertTrue($svc->ensureSiteActor() === $a1);
    }

    /** 7e */
    public function test_ensure_user_actor_still_works(): void
    {
        $modx = new FakeModx(['activitypub.nodeName' => 'My Cool Site!']);
        $modx->users = [['id' => 1], ['id' => 2]];
        $svc = self::service($modx);
        $svc->ensureSiteActor();
        self::assertSame('jane-doe', $svc->ensureUserActor(Seeds::user(2, 'Jane.Doe!!'))?->get('username'));
    }
}

/**
 * Records delivery attempts; never touches the network.
 */
final class RecordingDelivery extends Delivery
{
    public int $calls = 0;

    public function deliver($activity, $actor, $activityDoc = null, $recipients = null): array
    {
        $this->calls++;
        return [];
    }
}

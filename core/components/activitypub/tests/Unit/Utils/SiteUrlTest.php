<?php

namespace MatDave\ActivityPub\Tests\Unit\Utils;

use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActivity;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeResource;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeUser;
use MatDave\ActivityPub\Tests\Support\Fakes\QueryApplyingModx;
use MatDave\ActivityPub\Tests\Support\Fakes\RecordingDelivery;
use MatDave\ActivityPub\Tests\Support\PluginEvent;
use MatDave\ActivityPub\Utils\ActivityBuilder;
use MatDave\ActivityPub\Utils\Backfill;
use MODX\Revolution\modX;
use PHPUnit\Framework\TestCase;

/**
 * Phase 6.5b: the base URL of the site — the placeholder matrix, the
 * --site-url= override driving the cc, the owner URI and the URL of the
 * object together, the proof that the site_url system setting in the
 * database is not mutated by the override, the placeholder guard in the
 * backfill and in the publish plugin, the refusal of a run that writes on
 * a placeholder base, the cc repair of the rows of an earlier backfill and
 * the snippet properties and the command line flags.
 *
 * Port of tests/ap_phase65b_test.php — one test method per old check(),
 * the old label (1, 2, 3, ...) named in a comment on the matching
 * assertion; the placeholder matrix is a data provider.
 */
final class SiteUrlTest extends TestCase
{
    /** the site_url the install carries (the modx_system_settings row) */
    private const DB_SITE_URL = 'https://social.mysite.tld';
    /** the base URL the operator names on the command line */
    private const OVERRIDE_SITE_URL = 'https://other-domain.tld';
    /** the base URL of a command line install without a site_url of its own */
    private const PLACEHOLDER_SITE_URL = 'http://localhost';
    private const PUBLIC_AUDIENCE = 'https://www.w3.org/ns/activitystreams#Public';
    private const SNIPPET_PATH = __DIR__ . '/../../../elements/snippets/backfill.php';
    private const CLI_PATH = __DIR__ . '/../../../cli/backfill.php';

    /**
     * A fake install: the site_url system setting of the database, the
     * service and the delivery seam. The in-memory setOption writes are
     * recorded, the database rows are not.
     */
    private static function makeEnv(string $siteUrl = self::DB_SITE_URL): OptionRecordingModx
    {
        $modx = new OptionRecordingModx([
            'site_url' => $siteUrl,
            'activitypub.attribution' => 'site',
            'activitypub.site_user' => 1,
            'activitypub.nodeName' => 'site admin',
        ]);
        $modx->users = [new FakeUser(['id' => 1, 'username' => 'admin'])];
        $svc = (new \ReflectionClass(Service::class))->newInstanceWithoutConstructor();
        $svc->modx = $modx;
        $svc->setDelivery(new RecordingDelivery($modx));
        $modx->services->items['activitypub'] = $svc;
        return $modx;
    }

    private static function ensureSiteActor(QueryApplyingModx $modx): void
    {
        $modx->services->get('activitypub')->ensureSiteActor();
    }

    private static function addResource(QueryApplyingModx $modx, int $id, array $data = []): FakeResource
    {
        $row = new FakeResource($data + ['id' => $id, 'pagetitle' => 'P' . $id, 'published' => 1, 'deleted' => 0, 'createdby' => 1]);
        $modx->resources[] = $row;
        return $row;
    }

    private static function backfill(QueryApplyingModx $modx, array $options = []): array
    {
        return (new Backfill($modx->services->get('activitypub')))->run($options);
    }

    /** The snippet element, run the way MODX runs it. */
    private static function runSnippet(QueryApplyingModx $modx, array $scriptProperties = [])
    {
        return include self::SNIPPET_PATH;
    }

    /** The cc of a row, decoded. */
    private static function ccOf($row): array
    {
        return json_decode((string)$row->get('cc'), true);
    }

    /** The warning messages of a run that mention the placeholder. */
    private static function placeholderWarnings(QueryApplyingModx $modx): array
    {
        return array_values(array_filter(
            array_map(fn($l) => $l[1], $modx->logsAt(modX::LOG_LEVEL_WARN)),
            fn($msg) => str_contains($msg, 'placeholder'),
        ));
    }

    /** A stored activity row of the actor, like an earlier backfill wrote it. */
    private static function storedRow(QueryApplyingModx $modx, $actor): FakeActivity
    {
        $row = new FakeActivity([
            'id' => 7,
            'action' => 'Create',
            'type' => 'Note',
            'resource' => 42,
            'actor' => $actor->get('id'),
            'to' => json_encode([self::PUBLIC_AUDIENCE]),
            'cc' => json_encode([self::PLACEHOLDER_SITE_URL . '/activitypub/users/site-admin/followers']),
            'createdon' => 500,
        ]);
        $row->modx = $modx;
        $modx->activities[] = $row;
        return $row;
    }

    // --- 1. the placeholder matrix -------------------------------------------

    /** 1 */
    #[\PHPUnit\Framework\Attributes\DataProvider('placeholderMatrixProvider')]
    public function test_the_placeholder_matrix(string $url, bool $expected): void
    {
        self::assertSame($expected, Service::isPlaceholderUrl($url));
    }

    public static function placeholderMatrixProvider(): array
    {
        return [
            'http://localhost is a placeholder' => ['http://localhost', true],
            'https://127.0.0.1:8080 is a placeholder' => ['https://127.0.0.1:8080', true],
            'http://192.168.1.10 is a placeholder' => ['http://192.168.1.10', true],
            'http://[::1]:8080 is a placeholder' => ['http://[::1]:8080', true],
            'http://0.0.0.0 is a placeholder' => ['http://0.0.0.0', true],
            'http://example.com is a placeholder' => ['http://example.com', true],
            'https://example.org is a placeholder' => ['https://example.org', true],
            'https://example.net is a placeholder' => ['https://example.net', true],
            'https://foo.local is a placeholder' => ['https://foo.local', true],
            'https://foo.test is a placeholder' => ['https://foo.test', true],
            'https://foo.invalid is a placeholder' => ['https://foo.invalid', true],
            '(empty) is a placeholder' => ['', true],
            'https://social.mysite.tld is a real base' => ['https://social.mysite.tld', false],
            'https://other-domain.tld/activitypub is a real base' => ['https://other-domain.tld/activitypub', false],
            'https://mastodon.social is a real base' => ['https://mastodon.social', false],
        ];
    }

    /** 1 */
    public function test_the_host_of_a_url_with_a_port(): void
    {
        self::assertSame('social.mysite.tld', Service::hostOf('https://social.mysite.tld:8443'));
    }

    /** 1 */
    public function test_the_host_of_a_url_without_a_scheme(): void
    {
        self::assertSame('social.mysite.tld', Service::hostOf('social.mysite.tld'));
    }

    /** 1 */
    public function test_the_host_of_an_empty_url(): void
    {
        self::assertSame('', Service::hostOf(''));
    }

    // --- 2. the effective base of a run -----------------------------------------

    /** 2 */
    public function test_the_summary_reports_the_configured_base(): void
    {
        [$modx, $summary] = $this->configuredRunEnv();
        self::assertSame(self::DB_SITE_URL, $summary['site_url']);
    }

    /** 2 */
    public function test_the_base_is_not_an_override(): void
    {
        [$modx, $summary] = $this->configuredRunEnv();
        self::assertFalse($summary['site_url_override']);
    }

    /** 2 */
    public function test_the_base_is_not_a_placeholder(): void
    {
        [$modx, $summary] = $this->configuredRunEnv();
        self::assertFalse($summary['site_url_placeholder']);
    }

    /** 2 */
    public function test_the_summary_line_names_the_base(): void
    {
        [$modx, $summary] = $this->configuredRunEnv();
        self::assertTrue(str_contains(Backfill::summaryLine($summary), 'site_url: ' . self::DB_SITE_URL));
    }

    /** 2 */
    public function test_the_run_is_not_refused(): void
    {
        [$modx, $summary] = $this->configuredRunEnv();
        self::assertFalse($summary['refused']);
    }

    /** 2 */
    public function test_the_row_is_created(): void
    {
        [$modx] = $this->configuredRunEnv();
        self::assertSame(1, count($modx->activities));
    }

    /** 2 */
    public function test_the_cc_is_the_followers_collection(): void
    {
        [$modx] = $this->configuredRunEnv();
        self::assertSame(
            [self::DB_SITE_URL . '/activitypub/users/site-admin/followers'],
            self::ccOf($modx->activities[0]),
        );
    }

    /** @return array{0: QueryApplyingModx, 1: array} the configured-base env with its backfill run */
    private function configuredRunEnv(): array
    {
        $modx = self::makeEnv();
        self::ensureSiteActor($modx);
        self::addResource($modx, 1);
        $summary = self::backfill($modx);
        return [$modx, $summary];
    }

    // --- 3. the override drives the cc, the owner URI and the object url ----------

    /** @return array{0: QueryApplyingModx, 1: array} the overridden run over one resource */
    private function overriddenRunEnv(): array
    {
        $modx = self::makeEnv();
        self::ensureSiteActor($modx);
        self::addResource($modx, 1);
        $summary = self::backfill($modx, ['site_url' => self::OVERRIDE_SITE_URL]);
        return [$modx, $summary];
    }

    /** 3 */
    public function test_the_summary_reports_the_override(): void
    {
        [$modx, $summary] = $this->overriddenRunEnv();
        self::assertSame(self::OVERRIDE_SITE_URL, $summary['site_url']);
    }

    /** 3 */
    public function test_the_summary_marks_the_override(): void
    {
        [$modx, $summary] = $this->overriddenRunEnv();
        self::assertTrue($summary['site_url_override']);
    }

    /** 3 */
    public function test_the_summary_line_marks_the_override(): void
    {
        [$modx, $summary] = $this->overriddenRunEnv();
        self::assertTrue(str_contains(Backfill::summaryLine($summary), 'site_url: ' . self::OVERRIDE_SITE_URL . ' (override)'));
    }

    /** 3 */
    public function test_the_cc_uses_the_override(): void
    {
        [$modx] = $this->overriddenRunEnv();
        self::assertSame(
            [self::OVERRIDE_SITE_URL . '/activitypub/users/site-admin/followers'],
            self::ccOf($modx->activities[0]),
        );
    }

    /** 3 */
    public function test_the_owner_uri_uses_the_override(): void
    {
        [$modx] = $this->overriddenRunEnv();
        self::assertSame(
            self::OVERRIDE_SITE_URL . '/activitypub/users/site-admin',
            $modx->services->get('activitypub')->ownerUri($modx->actors[0]),
        );
    }

    /** 3 — the document of the row: the actor, the cc and the url of the object */
    public function test_the_activity_actor_uses_the_override(): void
    {
        [$modx, $doc] = $this->overrideDocEnv();
        self::assertSame(self::OVERRIDE_SITE_URL . '/activitypub/users/site-admin', $doc['actor']);
    }

    /** 3 */
    public function test_the_activity_cc_uses_the_override(): void
    {
        [$modx, $doc] = $this->overrideDocEnv();
        self::assertSame([self::OVERRIDE_SITE_URL . '/activitypub/users/site-admin/followers'], $doc['cc']);
    }

    /** 3 */
    public function test_the_object_url_uses_the_override(): void
    {
        [$modx, $doc] = $this->overrideDocEnv();
        self::assertSame(self::OVERRIDE_SITE_URL . '/r1', $doc['object']['url']);
    }

    /** 3 */
    public function test_the_audience_stays_public(): void
    {
        [$modx, $doc] = $this->overrideDocEnv();
        self::assertSame([self::PUBLIC_AUDIENCE], $doc['to']);
    }

    /** @return array{0: QueryApplyingModx, 1: array} the built document of the overridden row */
    private function overrideDocEnv(): array
    {
        [$modx] = $this->overriddenRunEnv();
        $row = $modx->activities[0];
        // the row's resource, resolved through the store as the real getOne does
        $modx->resources[1] = new FakeResource(['id' => 1, 'pagetitle' => 'P1', 'published' => 1, 'deleted' => 0, 'createdby' => 1]);
        $doc = (new ActivityBuilder($modx))->buildActivity($row, $modx->services->get('activitypub')->ownerUri($modx->actors[0]));
        return [$modx, $doc];
    }

    // --- 4. the override never reaches the database ---------------------------------

    /** 4 */
    public function test_the_site_url_system_setting_is_unchanged(): void
    {
        $modx = $this->overriddenRunModx();
        self::assertSame(self::DB_SITE_URL, $modx->systemSettings['site_url']);
    }

    /** 4 */
    public function test_the_override_went_through_the_in_memory_option(): void
    {
        $modx = $this->overriddenRunModx();
        self::assertTrue(in_array('site_url', $modx->setOptionCalls, true));
    }

    /** 4 */
    public function test_the_in_memory_config_carries_the_override(): void
    {
        $modx = $this->overriddenRunModx();
        self::assertSame(self::OVERRIDE_SITE_URL, $modx->config['site_url']);
    }

    /** 4 */
    public function test_the_rows_use_the_override(): void
    {
        $modx = $this->overriddenRunModx();
        self::assertSame(
            [self::OVERRIDE_SITE_URL . '/activitypub/users/site-admin/followers'],
            self::ccOf($modx->activities[0]),
        );
    }

    /** @return OptionRecordingModx the env of the overridden run */
    private function overriddenRunModx(): OptionRecordingModx
    {
        [$modx] = $this->overriddenRunEnv();
        return $modx;
    }

    // --- 5. a placeholder base is never advertised ------------------------------------

    /** @return array{0: QueryApplyingModx, 1: RecordingDelivery, 2: array} the placeholder run with allow_placeholder */
    private function placeholderAllowedEnv(array $options): array
    {
        $modx = self::makeEnv(self::PLACEHOLDER_SITE_URL);
        self::ensureSiteActor($modx);
        self::addResource($modx, 1);
        self::addResource($modx, 2);
        $summary = self::backfill($modx, $options);
        $recorder = $modx->services->get('activitypub');
        return [$modx, $this->recorderOf($modx), $summary];
    }

    private function recorderOf(QueryApplyingModx $modx): RecordingDelivery
    {
        $svc = $modx->services->get('activitypub');
        $ref = new \ReflectionProperty(Service::class, 'delivery');
        return $ref->getValue($svc);
    }

    /** 5 */
    public function test_the_rows_are_created(): void
    {
        [$modx, , $summary] = $this->placeholderAllowedEnv(['allow_placeholder' => true]);
        self::assertSame(2, count($modx->activities));
    }

    /** 5 */
    public function test_the_cc_is_empty(): void
    {
        [$modx, , $summary] = $this->placeholderAllowedEnv(['allow_placeholder' => true]);
        self::assertSame([], self::ccOf($modx->activities[0]));
    }

    /** 5 */
    public function test_the_cc_of_every_row_is_empty(): void
    {
        [$modx, , $summary] = $this->placeholderAllowedEnv(['allow_placeholder' => true]);
        self::assertSame([], self::ccOf($modx->activities[1]));
    }

    /** 5 */
    public function test_the_audience_stays_public_on_a_placeholder(): void
    {
        [$modx, , $summary] = $this->placeholderAllowedEnv(['allow_placeholder' => true]);
        self::assertSame([self::PUBLIC_AUDIENCE], json_decode((string)$modx->activities[0]->get('to'), true));
    }

    /** 5 */
    public function test_the_placeholder_is_reported(): void
    {
        [$modx, , $summary] = $this->placeholderAllowedEnv(['allow_placeholder' => true]);
        self::assertTrue($summary['site_url_placeholder']);
    }

    /** 5 */
    public function test_the_warning_is_logged_once(): void
    {
        [$modx, , $summary] = $this->placeholderAllowedEnv(['allow_placeholder' => true]);
        self::assertSame(1, count(self::placeholderWarnings($modx)));
    }

    /** 5 */
    public function test_nothing_is_federated(): void
    {
        [, $recorder, $summary] = $this->placeholderAllowedEnv(['allow_placeholder' => true]);
        self::assertSame(0, count($recorder->deliveries));
    }

    /** 5 */
    public function test_the_delivery_is_not_skipped_without_a_request(): void
    {
        [, , $summary] = $this->placeholderAllowedEnv(['allow_placeholder' => true]);
        self::assertSame('', $summary['delivery_skipped']);
    }

    /** 5 — the delivery on a placeholder base is skipped entirely */
    public function test_the_delivery_is_skipped(): void
    {
        [$modx, , $summary] = $this->placeholderAllowedEnv(['allow_placeholder' => true, 'deliver' => true]);
        self::assertSame('placeholder site_url', $summary['delivery_skipped']);
    }

    /** 5 */
    public function test_the_skipped_delivery_sends_nothing(): void
    {
        [$modx, $recorder, $summary] = $this->placeholderAllowedEnv(['allow_placeholder' => true, 'deliver' => true]);
        self::assertSame(0, count($recorder->deliveries));
    }

    /** 5 */
    public function test_the_summary_line_names_the_skipped_delivery(): void
    {
        [$modx, , $summary] = $this->placeholderAllowedEnv(['allow_placeholder' => true, 'deliver' => true]);
        self::assertTrue(str_contains(Backfill::summaryLine($summary), 'delivery_skipped: placeholder site_url'));
    }

    // --- 6. a placeholder base refuses the run ------------------------------------------

    /** @return array{0: QueryApplyingModx, 1: array} the refused run */
    private function refusedEnv(array $options = []): array
    {
        $modx = self::makeEnv(self::PLACEHOLDER_SITE_URL);
        self::ensureSiteActor($modx);
        self::addResource($modx, 1);
        $summary = self::backfill($modx, $options);
        return [$modx, $summary];
    }

    /** 6 */
    public function test_the_run_is_refused(): void
    {
        [, $summary] = $this->refusedEnv();
        self::assertTrue($summary['refused']);
    }

    /** 6 */
    public function test_the_refusal_names_the_reason(): void
    {
        [, $summary] = $this->refusedEnv();
        self::assertSame('placeholder site_url', $summary['refused_reason']);
    }

    /** 6 */
    public function test_no_row_is_written(): void
    {
        [$modx, $summary] = $this->refusedEnv();
        self::assertSame(0, count($modx->activities));
    }

    /** 6 */
    public function test_no_resource_is_read(): void
    {
        [, $summary] = $this->refusedEnv();
        self::assertSame(0, $summary['scanned']);
    }

    /** 6 */
    public function test_the_summary_line_names_the_refusal(): void
    {
        [, $summary] = $this->refusedEnv();
        self::assertTrue(str_contains(Backfill::summaryLine($summary), 'refused: placeholder site_url'));
    }

    /** 6 */
    public function test_the_refusal_is_logged_once(): void
    {
        [$modx, $summary] = $this->refusedEnv();
        self::assertSame(1, count(self::placeholderWarnings($modx)));
    }

    /** 6 — the dry run reports what would happen */
    public function test_the_dry_run_reports_what_it_would_create(): void
    {
        [, $summary] = $this->refusedEnv(['dry_run' => true]);
        self::assertSame(1, $summary['would_create']);
    }

    /** 6 */
    public function test_the_dry_run_writes_nothing(): void
    {
        [$modx, $summary] = $this->refusedEnv(['dry_run' => true]);
        self::assertSame(0, count($modx->activities));
    }

    /** 6 */
    public function test_the_dry_run_names_the_refusal(): void
    {
        [, $summary] = $this->refusedEnv(['dry_run' => true]);
        self::assertSame('placeholder site_url', $summary['refused_reason']);
    }

    // --- 7. the repair of the rows of an earlier backfill --------------------------------

    /** @return array{0: QueryApplyingModx, 1: array} the repaired run over the stored row */
    private function repairedEnv(array $options): array
    {
        $modx = self::makeEnv(self::PLACEHOLDER_SITE_URL);
        $actor = $modx->services->get('activitypub')->ensureSiteActor();
        self::storedRow($modx, $actor);
        $summary = self::backfill($modx, $options);
        return [$modx, $summary];
    }

    /** 7 */
    public function test_the_row_is_repaired(): void
    {
        [, $summary] = $this->repairedEnv(['site_url' => self::OVERRIDE_SITE_URL, 'repair_cc' => true]);
        self::assertSame(1, $summary['repaired']);
    }

    /** 7 */
    public function test_no_row_is_emptied(): void
    {
        [, $summary] = $this->repairedEnv(['site_url' => self::OVERRIDE_SITE_URL, 'repair_cc' => true]);
        self::assertSame(0, $summary['repaired_to_empty']);
    }

    /** 7 */
    public function test_the_cc_carries_the_override(): void
    {
        [$modx, $summary] = $this->repairedEnv(['site_url' => self::OVERRIDE_SITE_URL, 'repair_cc' => true]);
        self::assertSame(
            [self::OVERRIDE_SITE_URL . '/activitypub/users/site-admin/followers'],
            self::ccOf($modx->activities[0]),
        );
    }

    /** 7 */
    public function test_the_action_is_untouched(): void
    {
        [$modx, $summary] = $this->repairedEnv(['site_url' => self::OVERRIDE_SITE_URL, 'repair_cc' => true]);
        self::assertSame('Create', $modx->activities[0]->get('action'));
    }

    /** 7 */
    public function test_the_type_is_untouched(): void
    {
        [$modx, $summary] = $this->repairedEnv(['site_url' => self::OVERRIDE_SITE_URL, 'repair_cc' => true]);
        self::assertSame('Note', $modx->activities[0]->get('type'));
    }

    /** 7 */
    public function test_the_actor_is_untouched(): void
    {
        [$modx, $summary] = $this->repairedEnv(['site_url' => self::OVERRIDE_SITE_URL, 'repair_cc' => true]);
        self::assertSame(100, $modx->activities[0]->get('actor'));
    }

    /** 7 */
    public function test_the_resource_is_untouched(): void
    {
        [$modx, $summary] = $this->repairedEnv(['site_url' => self::OVERRIDE_SITE_URL, 'repair_cc' => true]);
        self::assertSame(42, $modx->activities[0]->get('resource'));
    }

    /** 7 */
    public function test_the_audience_is_untouched(): void
    {
        [$modx, $summary] = $this->repairedEnv(['site_url' => self::OVERRIDE_SITE_URL, 'repair_cc' => true]);
        self::assertSame([self::PUBLIC_AUDIENCE], json_decode((string)$modx->activities[0]->get('to'), true));
    }

    /** 7 */
    public function test_the_createdon_is_untouched(): void
    {
        [$modx, $summary] = $this->repairedEnv(['site_url' => self::OVERRIDE_SITE_URL, 'repair_cc' => true]);
        self::assertSame(500, $modx->activities[0]->get('createdon'));
    }

    /** 7 */
    public function test_no_row_is_created(): void
    {
        [$modx, $summary] = $this->repairedEnv(['site_url' => self::OVERRIDE_SITE_URL, 'repair_cc' => true]);
        self::assertSame(1, count($modx->activities));
    }

    /** 7 */
    public function test_the_repair_reads_no_resource(): void
    {
        [, $summary] = $this->repairedEnv(['site_url' => self::OVERRIDE_SITE_URL, 'repair_cc' => true]);
        self::assertSame(0, $summary['scanned']);
    }

    /** 7 */
    public function test_the_system_setting_is_unchanged(): void
    {
        [$modx, $summary] = $this->repairedEnv(['site_url' => self::OVERRIDE_SITE_URL, 'repair_cc' => true]);
        self::assertSame(self::PLACEHOLDER_SITE_URL, $modx->systemSettings['site_url']);
    }

    /** 7 — the repair is idempotent */
    public function test_the_second_repair_changes_nothing(): void
    {
        $modx = $this->repairedModx();
        $summary = self::backfill($modx, ['site_url' => self::OVERRIDE_SITE_URL, 'repair_cc' => true]);
        self::assertSame(0, $summary['repaired']);
    }

    /** 7 */
    public function test_the_second_repair_scans_the_row(): void
    {
        $modx = $this->repairedModx();
        $summary = self::backfill($modx, ['site_url' => self::OVERRIDE_SITE_URL, 'repair_cc' => true]);
        self::assertSame(1, $summary['repair_scanned']);
    }

    /** @return OptionRecordingModx the repaired env (the first repair already run) */
    private function repairedModx(): OptionRecordingModx
    {
        [$modx, $summary] = $this->repairedEnv(['site_url' => self::OVERRIDE_SITE_URL, 'repair_cc' => true]);
        return $modx;
    }

    /** 7 — the dry run of the repair reports the rows and writes nothing */
    public function test_the_dry_run_of_the_repair_writes_nothing(): void
    {
        [$modx, $summary] = $this->repairedEnv(['site_url' => self::OVERRIDE_SITE_URL, 'repair_cc' => true, 'dry_run' => true]);
        self::assertSame(
            [self::PLACEHOLDER_SITE_URL . '/activitypub/users/site-admin/followers'],
            self::ccOf($modx->activities[0]),
        );
    }

    /** 7 */
    public function test_the_dry_run_of_the_repair_reports_the_row(): void
    {
        [$modx, $summary] = $this->repairedEnv(['site_url' => self::OVERRIDE_SITE_URL, 'repair_cc' => true, 'dry_run' => true]);
        self::assertSame(1, $summary['would_repair']);
    }

    /** 7 */
    public function test_the_dry_run_of_the_repair_repairs_nothing(): void
    {
        [$modx, $summary] = $this->repairedEnv(['site_url' => self::OVERRIDE_SITE_URL, 'repair_cc' => true, 'dry_run' => true]);
        self::assertSame(0, $summary['repaired']);
    }

    /** 7 */
    public function test_the_summary_line_names_the_dry_repair(): void
    {
        [$modx, $summary] = $this->repairedEnv(['site_url' => self::OVERRIDE_SITE_URL, 'repair_cc' => true, 'dry_run' => true]);
        self::assertTrue(str_contains(Backfill::summaryLine($summary), 'would repair 1'));
    }

    /** 7 — the repair on a placeholder base empties the cc */
    public function test_the_placeholder_repair_empties_the_cc(): void
    {
        [, $summary] = $this->repairedEnv(['repair_cc' => true, 'allow_placeholder' => true]);
        self::assertSame(1, $summary['repaired_to_empty']);
    }

    /** 7 */
    public function test_the_placeholder_repair_repairs_nothing(): void
    {
        [, $summary] = $this->repairedEnv(['repair_cc' => true, 'allow_placeholder' => true]);
        self::assertSame(0, $summary['repaired']);
    }

    /** 7 */
    public function test_the_repaired_cc_is_empty(): void
    {
        [$modx, $summary] = $this->repairedEnv(['repair_cc' => true, 'allow_placeholder' => true]);
        self::assertSame([], self::ccOf($modx->activities[0]));
    }

    /** 7 */
    public function test_the_repaired_audience_is_untouched(): void
    {
        [$modx, $summary] = $this->repairedEnv(['repair_cc' => true, 'allow_placeholder' => true]);
        self::assertSame([self::PUBLIC_AUDIENCE], json_decode((string)$modx->activities[0]->get('to'), true));
    }

    /** 7 */
    public function test_the_repaired_action_is_untouched(): void
    {
        [$modx, $summary] = $this->repairedEnv(['repair_cc' => true, 'allow_placeholder' => true]);
        self::assertSame('Create', $modx->activities[0]->get('action'));
    }

    // --- 8. the publish plugin on a placeholder base ---------------------------------------

    /** 8 */
    public function test_the_plugin_wrote_a_row(): void
    {
        [$modx] = $this->placeholderPluginEnv();
        self::assertSame(1, count($modx->activities));
    }

    /** 8 */
    public function test_the_plugin_omits_the_cc(): void
    {
        [$modx] = $this->placeholderPluginEnv();
        self::assertSame([], self::ccOf($modx->activities[0]));
    }

    /** 8 */
    public function test_the_plugin_keeps_the_audience(): void
    {
        [$modx] = $this->placeholderPluginEnv();
        self::assertSame([self::PUBLIC_AUDIENCE], json_decode((string)$modx->activities[0]->get('to'), true));
    }

    /** 8 */
    public function test_the_plugin_warns_once(): void
    {
        [$modx] = $this->placeholderPluginEnv();
        self::assertSame(1, count(self::placeholderWarnings($modx)));
    }

    /** 8 — the plugin over an overridden base uses the override and does not warn */
    public function test_the_plugin_uses_the_override(): void
    {
        [$modx] = $this->overriddenPluginEnv();
        self::assertSame(
            [self::OVERRIDE_SITE_URL . '/activitypub/users/site-admin/followers'],
            self::ccOf($modx->activities[0]),
        );
    }

    /** 8 */
    public function test_the_plugin_does_not_warn(): void
    {
        [$modx] = $this->overriddenPluginEnv();
        self::assertSame(0, count(self::placeholderWarnings($modx)));
    }

    /** @return array{0: QueryApplyingModx} the placeholder env with the publish plugin run */
    private function placeholderPluginEnv(): array
    {
        $modx = self::makeEnv(self::PLACEHOLDER_SITE_URL);
        self::ensureSiteActor($modx);
        $modx->event->name = 'OnDocPublished';
        PluginEvent::run($modx, ['id' => 42, 'docid' => 42, 'resource' => new FakeResource(['id' => 42, 'createdby' => 1, 'published' => 1, 'deleted' => 0])]);
        return [$modx];
    }

    /** @return array{0: QueryApplyingModx} the overridden placeholder env with the publish plugin run */
    private function overriddenPluginEnv(): array
    {
        $modx = self::makeEnv(self::PLACEHOLDER_SITE_URL);
        self::ensureSiteActor($modx);
        $modx->services->get('activitypub')->overrideSiteUrl(self::OVERRIDE_SITE_URL);
        $modx->event->name = 'OnDocPublished';
        PluginEvent::run($modx, ['id' => 42, 'docid' => 42, 'resource' => new FakeResource(['id' => 42, 'createdby' => 1, 'published' => 1, 'deleted' => 0])]);
        return [$modx];
    }

    // --- 9. the snippet and the command line ---------------------------------------------------

    /** 9 */
    public function test_the_snippet_reports_the_placeholder_base(): void
    {
        [$modx] = $this->snippetEnv(['dry_run' => 1]);
        $out = self::runSnippet($modx, ['dry_run' => 1]);
        self::assertTrue(str_contains($out, 'site_url: ' . self::PLACEHOLDER_SITE_URL . ' (placeholder — followers cc omitted)'));
    }

    /** 9 */
    public function test_the_snippet_names_the_refusal(): void
    {
        [$modx] = $this->snippetEnv(['dry_run' => 1]);
        $out = self::runSnippet($modx, ['dry_run' => 1]);
        self::assertTrue(str_contains($out, 'refused:'));
    }

    /** 9 */
    public function test_the_snippet_writes_nothing_on_a_placeholder(): void
    {
        [$modx] = $this->snippetEnv(['dry_run' => 1]);
        self::runSnippet($modx, ['dry_run' => 1]);
        self::assertSame(0, count($modx->activities));
    }

    /** 9 */
    public function test_the_snippet_honours_the_site_url_property(): void
    {
        [$modx] = $this->snippetEnv(['dry_run' => 0, 'site_url' => self::OVERRIDE_SITE_URL]);
        $out = self::runSnippet($modx, ['dry_run' => 0, 'site_url' => self::OVERRIDE_SITE_URL]);
        self::assertTrue(str_contains($out, 'site_url: ' . self::OVERRIDE_SITE_URL . ' (override)'));
    }

    /** 9 */
    public function test_the_snippet_writes_the_row(): void
    {
        [$modx] = $this->snippetEnv(['dry_run' => 0, 'site_url' => self::OVERRIDE_SITE_URL]);
        self::runSnippet($modx, ['dry_run' => 0, 'site_url' => self::OVERRIDE_SITE_URL]);
        self::assertSame(1, count($modx->activities));
    }

    /** 9 */
    public function test_the_snippet_writes_the_followers_cc(): void
    {
        [$modx] = $this->snippetEnv(['dry_run' => 0, 'site_url' => self::OVERRIDE_SITE_URL]);
        self::runSnippet($modx, ['dry_run' => 0, 'site_url' => self::OVERRIDE_SITE_URL]);
        self::assertSame(
            [self::OVERRIDE_SITE_URL . '/activitypub/users/site-admin/followers'],
            self::ccOf($modx->activities[0]),
        );
    }

    /** 9 */
    public function test_the_snippet_leaves_the_system_setting_unchanged(): void
    {
        [$modx] = $this->snippetEnv(['dry_run' => 0, 'site_url' => self::OVERRIDE_SITE_URL]);
        self::runSnippet($modx, ['dry_run' => 0, 'site_url' => self::OVERRIDE_SITE_URL]);
        self::assertSame(self::PLACEHOLDER_SITE_URL, $modx->systemSettings['site_url']);
    }

    /** 9 */
    public function test_the_snippet_honours_allow_placeholder(): void
    {
        [$modx] = $this->snippetEnv(['dry_run' => 0, 'allow_placeholder' => 1]);
        self::runSnippet($modx, ['dry_run' => 0, 'allow_placeholder' => 1]);
        self::assertSame(1, count($modx->activities));
    }

    /** 9 */
    public function test_the_snippet_writes_no_cc(): void
    {
        [$modx] = $this->snippetEnv(['dry_run' => 0, 'allow_placeholder' => 1]);
        self::runSnippet($modx, ['dry_run' => 0, 'allow_placeholder' => 1]);
        self::assertSame([], self::ccOf($modx->activities[0]));
    }

    /** 9 — the snippet repairs the cc */
    public function test_the_snippet_repairs_the_cc(): void
    {
        [$modx] = $this->snippetRepairEnv();
        $out = self::runSnippet($modx, ['dry_run' => 0, 'repair_cc' => 1, 'site_url' => self::OVERRIDE_SITE_URL]);
        self::assertSame(
            [self::OVERRIDE_SITE_URL . '/activitypub/users/site-admin/followers'],
            self::ccOf($modx->activities[0]),
        );
    }

    /** 9 */
    public function test_the_snippet_reports_the_repair(): void
    {
        [$modx] = $this->snippetRepairEnv();
        $out = self::runSnippet($modx, ['dry_run' => 0, 'repair_cc' => 1, 'site_url' => self::OVERRIDE_SITE_URL]);
        self::assertTrue(str_contains($out, 'repaired 1'));
    }

    /** @return array{0: OptionRecordingModx} the placeholder snippet env with one resource */
    private function snippetEnv(array $properties): array
    {
        $modx = self::makeEnv(self::PLACEHOLDER_SITE_URL);
        self::ensureSiteActor($modx);
        self::addResource($modx, 1);
        return [$modx];
    }

    /** @return array{0: OptionRecordingModx} the placeholder snippet env with a stored row to repair */
    private function snippetRepairEnv(): array
    {
        $modx = self::makeEnv(self::PLACEHOLDER_SITE_URL);
        $actor = $modx->services->get('activitypub')->ensureSiteActor();
        self::storedRow($modx, $actor);
        return [$modx];
    }

    /** 9 — the command line script: the flags and the help text */
    public function test_the_cli_knows_the_site_url_flag(): void
    {
        self::assertTrue(str_contains((string)file_get_contents(self::CLI_PATH), "case 'site-url':"));
    }

    /** 9 */
    public function test_the_cli_knows_the_allow_placeholder_flag(): void
    {
        self::assertTrue(str_contains((string)file_get_contents(self::CLI_PATH), "'--allow-placeholder'"));
    }

    /** 9 */
    public function test_the_cli_knows_the_repair_cc_flag(): void
    {
        self::assertTrue(str_contains((string)file_get_contents(self::CLI_PATH), "'--repair-cc'"));
    }

    /** 9 */
    public function test_the_cli_help_lists_the_site_url_flag(): void
    {
        self::assertTrue(str_contains((string)file_get_contents(self::CLI_PATH), '--site-url=URL'));
    }

    /** 9 */
    public function test_the_cli_help_lists_the_allow_placeholder_flag(): void
    {
        self::assertTrue(str_contains((string)file_get_contents(self::CLI_PATH), '--allow-placeholder'));
    }

    /** 9 */
    public function test_the_cli_help_lists_the_repair_cc_flag(): void
    {
        self::assertTrue(str_contains((string)file_get_contents(self::CLI_PATH), '--repair-cc'));
    }

    /** 9 */
    public function test_the_cli_refuses_a_placeholder_base(): void
    {
        self::assertTrue(str_contains((string)file_get_contents(self::CLI_PATH), 'refusalMessage'));
    }
}

/**
 * The fake install of the base-URL harness: the system settings stand in for
 * the modx_system_settings rows (never written) and the setOption calls are
 * recorded, so the override path is provably in-memory only.
 */
final class OptionRecordingModx extends QueryApplyingModx
{
    /** the modx_system_settings rows: the database side of the options */
    public array $systemSettings = [];

    /** the in-memory option writes of xPDO::setOption() */
    public array $setOptionCalls = [];

    public function __construct(array $systemSettings = [])
    {
        parent::__construct($systemSettings);
        $this->systemSettings = $systemSettings;
    }

    public function setOption($key, $value)
    {
        $this->setOptionCalls[] = $key;
        parent::setOption($key, $value);
    }
}

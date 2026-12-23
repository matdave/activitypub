<?php

namespace MatDave\ActivityPub\Tests\Unit\Utils;

use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Tests\Support\FakeModx;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActivity;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeResource;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeResourceData;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeUser;
use MatDave\ActivityPub\Tests\Support\Fakes\QueryApplyingModx;
use MatDave\ActivityPub\Tests\Support\SeamDelivery;
use MatDave\ActivityPub\Tests\Support\PluginEvent;
use MatDave\ActivityPub\Tests\Support\Seeds;
use MatDave\ActivityPub\Utils\Backfill;
use PHPUnit\Framework\TestCase;

/**
 * Phase 6.5: the backfill engine (Utils/Backfill.php) over a seeded set of
 * resources — the published/not-deleted selection, the context filter,
 * start_id/limit and the cursor resume, the ap_resource opt-out, the
 * idempotent re-run, the dry run, the attribution branches and the actor
 * override, one delivery per created row through the Service::setDelivery()
 * seam, a failing resource that does not abort the run, the exact summary
 * counters, the summary line, the pre-install table guard and the snippet
 * element — plus the proof that the publish plugin and the backfill write
 * an identical row.
 *
 * Port of tests/ap_phase65_test.php — one test method per old check(), the
 * old label (1, 2, 3, ...) named in a comment on the matching assertion.
 */
final class BackfillTest extends TestCase
{
    private const OWNER = 'https://social.mysite.tld/activitypub/users/site-admin';
    private const PUBLIC_AUDIENCE = 'https://www.w3.org/ns/activitystreams#Public';
    private const SNIPPET_PATH = __DIR__ . '/../../../elements/snippets/backfill.php';

    /**
     * The backfill environment: the site actor, users admin(1)/jane(2), the
     * service with the recording delivery seam, and the save-failure hook
     * for the unsaveable resources.
     *
     * @return array{0: QueryApplyingModx, 1: SeamDelivery, 2: Service}
     */
    private static function makeEnv(string $attribution = 'site'): array
    {
        $modx = new QueryApplyingModx([
            'site_url' => Seeds::SITE_URL,
            'activitypub.attribution' => $attribution,
            'activitypub.site_user' => 1,
            'activitypub.nodeName' => 'site admin',
        ]);
        $modx->users = [Seeds::user(1, 'admin'), Seeds::user(2, 'jane')];
        // the resources listed in unsaveable fail to store their row
        $modx->decorateRow = function ($row, string $class, array $fields) use ($modx) {
            $row->saveFailsWhen = fn($r) => in_array((int)$r->get('resource'), $modx->unsaveable ?? [], true);
        };
        $svc = (new \ReflectionClass(Service::class))->newInstanceWithoutConstructor();
        $svc->modx = $modx;
        $recorder = new SeamDelivery($modx);
        $svc->setDelivery($recorder);
        $modx->services->items['activitypub'] = $svc;
        return [$modx, $recorder, $svc];
    }

    private static function ensureSiteActor(FakeModx $modx): void
    {
        $modx->services->get('activitypub')->ensureSiteActor();
    }

    private static function addResource(QueryApplyingModx $modx, int $id, array $data = []): FakeResource
    {
        $row = new FakeResource($data + ['id' => $id, 'pagetitle' => 'P' . $id, 'published' => 1, 'deleted' => 0, 'createdby' => 1]);
        $modx->resources[] = $row;
        return $row;
    }

    private static function backfill(FakeModx $modx, array $options = []): array
    {
        return (new Backfill($modx->services->get('activitypub')))->run($options);
    }

    /** The snippet element, run the way MODX runs it. */
    private static function runSnippet(QueryApplyingModx $modx, array $scriptProperties = [])
    {
        return include self::SNIPPET_PATH;
    }

    /** The fields of an activity row, the comparable part of a row. */
    private static function rowFields($row): array
    {
        return [
            'action' => $row->get('action'),
            'type' => $row->get('type'),
            'resource' => $row->get('resource'),
            'actor' => $row->get('actor'),
            'sensitive' => $row->get('sensitive'),
            'public' => $row->get('public'),
            'to' => json_decode((string)$row->get('to'), true),
            'cc' => json_decode((string)$row->get('cc'), true),
        ];
    }

    // --- 1. the selection: published, not deleted ----------------------------

    public function test_approval_mode_refuses_backfill_without_creating_rows(): void
    {
        [$modx] = self::makeEnv();
        self::addResource($modx, 1);
        $modx->config['activitypub.require_approval'] = true;

        $summary = self::backfill($modx, ['deliver' => true]);

        self::assertTrue($summary['refused']);
        self::assertSame('outbound approval enabled', $summary['refused_reason']);
        self::assertSame([], $modx->activities);
    }

    /** 1 — the unpublished resource is not read */
    public function test_selection_scans_two(): void
    {
        [$modx, , $svc] = self::makeEnv();
        self::ensureSiteActor($modx);
        self::addResource($modx, 1, ['published' => 1, 'deleted' => 0]);
        self::addResource($modx, 2, ['published' => 0, 'deleted' => 0]); // unpublished
        self::addResource($modx, 3, ['published' => 1, 'deleted' => 1]); // deleted
        self::addResource($modx, 4, ['published' => 1, 'deleted' => 0]);
        $summary = self::backfill($modx);
        self::assertSame(2, $summary['scanned']);
    }

    /** 1 */
    public function test_selection_deleted_resource_is_not_read(): void
    {
        [$modx] = $this->selectionEnv();
        self::assertSame(2, count($modx->activities));
    }

    /** 1 */
    public function test_selection_published_resources_are_read(): void
    {
        [$modx] = $this->selectionEnv();
        self::assertSame([1, 4], array_map(fn($r) => $r->get('resource'), $modx->activities));
    }

    /** 1 */
    public function test_selection_created(): void
    {
        [$modx, $summary] = $this->selectionSummary();
        self::assertSame(2, $summary['created']);
    }

    /** 1 */
    public function test_selection_skipped_existing(): void
    {
        [$modx, $summary] = $this->selectionSummary();
        self::assertSame(0, $summary['skipped_existing']);
    }

    /** 1 */
    public function test_selection_skipped_excluded(): void
    {
        [$modx, $summary] = $this->selectionSummary();
        self::assertSame(0, $summary['skipped_excluded']);
    }

    /** 1 */
    public function test_selection_skipped_no_actor(): void
    {
        [$modx, $summary] = $this->selectionSummary();
        self::assertSame(0, $summary['skipped_no_actor']);
    }

    /** 1 */
    public function test_selection_failed(): void
    {
        [$modx, $summary] = $this->selectionSummary();
        self::assertSame(0, $summary['failed']);
    }

    /** 1 */
    public function test_selection_cursor_is_the_last_id(): void
    {
        [$modx, $summary] = $this->selectionSummary();
        self::assertSame(4, $summary['last_id']);
    }

    /** 1 */
    public function test_selection_rows_are_create_rows(): void
    {
        [$modx] = $this->selectionEnv();
        self::assertSame('Create', $modx->activities[0]->get('action'));
    }

    /** 1 */
    public function test_selection_rows_are_note_objects(): void
    {
        [$modx] = $this->selectionEnv();
        self::assertSame('Note', $modx->activities[0]->get('type'));
    }

    /** 1 */
    public function test_selection_rows_are_public(): void
    {
        [$modx] = $this->selectionEnv();
        self::assertSame(1, $modx->activities[0]->get('public'));
    }

    /** 1 */
    public function test_selection_rows_are_not_sensitive(): void
    {
        [$modx] = $this->selectionEnv();
        self::assertSame(0, $modx->activities[0]->get('sensitive'));
    }

    /** 1 */
    public function test_selection_audience_is_public(): void
    {
        [$modx] = $this->selectionEnv();
        self::assertSame([self::PUBLIC_AUDIENCE], json_decode((string)$modx->activities[0]->get('to'), true));
    }

    /** 1 */
    public function test_selection_followers_are_cc(): void
    {
        [$modx] = $this->selectionEnv();
        self::assertSame([self::OWNER . '/followers'], json_decode((string)$modx->activities[0]->get('cc'), true));
    }

    /** 1 */
    public function test_selection_createdon_is_set(): void
    {
        [$modx] = $this->selectionEnv();
        self::assertTrue((int)$modx->activities[0]->get('createdon') > 0);
    }

    /** @return array{0: QueryApplyingModx} the section-1 env with the backfill already run */
    private function selectionEnv(): array
    {
        [$modx, , ] = self::makeEnv();
        self::ensureSiteActor($modx);
        self::addResource($modx, 1, ['published' => 1, 'deleted' => 0]);
        self::addResource($modx, 2, ['published' => 0, 'deleted' => 0]); // unpublished
        self::addResource($modx, 3, ['published' => 1, 'deleted' => 1]); // deleted
        self::addResource($modx, 4, ['published' => 1, 'deleted' => 0]);
        self::backfill($modx);
        return [$modx];
    }

    /** @return array{0: QueryApplyingModx, 1: array} the section-1 summary */
    private function selectionSummary(): array
    {
        [$modx, , ] = self::makeEnv();
        self::ensureSiteActor($modx);
        self::addResource($modx, 1, ['published' => 1, 'deleted' => 0]);
        self::addResource($modx, 2, ['published' => 0, 'deleted' => 0]); // unpublished
        self::addResource($modx, 3, ['published' => 1, 'deleted' => 1]); // deleted
        self::addResource($modx, 4, ['published' => 1, 'deleted' => 0]);
        $summary = self::backfill($modx);
        return [$modx, $summary];
    }

    // --- 2. the context filter --------------------------------------------------

    /** 2 */
    public function test_only_the_web_context_is_read(): void
    {
        [$modx] = self::makeEnv();
        self::ensureSiteActor($modx);
        self::addResource($modx, 1, ['context_key' => 'web']);
        self::addResource($modx, 2, ['context_key' => 'api']);
        self::addResource($modx, 3, ['context_key' => 'web']);
        $summary = self::backfill($modx, ['context' => 'web']);
        self::assertSame(2, $summary['scanned']);
    }

    /** 2 */
    public function test_only_the_web_resources_get_a_row(): void
    {
        [$modx] = self::makeEnv();
        self::ensureSiteActor($modx);
        self::addResource($modx, 1, ['context_key' => 'web']);
        self::addResource($modx, 2, ['context_key' => 'api']);
        self::addResource($modx, 3, ['context_key' => 'web']);
        self::backfill($modx, ['context' => 'web']);
        self::assertSame([1, 3], array_map(fn($r) => $r->get('resource'), $modx->activities));
    }

    /** 2 */
    public function test_context_created(): void
    {
        [$modx] = self::makeEnv();
        self::ensureSiteActor($modx);
        self::addResource($modx, 1, ['context_key' => 'web']);
        self::addResource($modx, 2, ['context_key' => 'api']);
        self::addResource($modx, 3, ['context_key' => 'web']);
        self::assertSame(2, self::backfill($modx, ['context' => 'web'])['created']);
    }

    /** 2 */
    public function test_an_empty_context_reads_every_context(): void
    {
        [$modx] = self::makeEnv();
        self::ensureSiteActor($modx);
        self::addResource($modx, 1, ['context_key' => 'web']);
        self::addResource($modx, 2, ['context_key' => 'api']);
        self::assertSame(2, self::backfill($modx)['scanned']);
    }

    /** 2 */
    public function test_every_context_got_a_row(): void
    {
        [$modx] = self::makeEnv();
        self::ensureSiteActor($modx);
        self::addResource($modx, 1, ['context_key' => 'web']);
        self::addResource($modx, 2, ['context_key' => 'api']);
        self::backfill($modx);
        self::assertSame(2, count($modx->activities));
    }

    // --- 3. start_id, limit and the cursor -----------------------------------------

    /** @return array{0: QueryApplyingModx} the five-resource env of the cursor section */
    private function cursorEnv(): array
    {
        [$modx] = self::makeEnv();
        self::ensureSiteActor($modx);
        foreach ([1, 2, 3, 4, 5] as $id) {
            self::addResource($modx, $id);
        }
        return [$modx];
    }

    /** 3 */
    public function test_the_limit_caps_the_run(): void
    {
        [$modx] = $this->cursorEnv();
        self::assertSame(2, self::backfill($modx, ['limit' => 2])['scanned']);
    }

    /** 3 */
    public function test_the_limit_caps_the_rows(): void
    {
        [$modx] = $this->cursorEnv();
        self::backfill($modx, ['limit' => 2]);
        self::assertSame(2, count($modx->activities));
    }

    /** 3 */
    public function test_the_cursor_is_the_last_read_id(): void
    {
        [$modx] = $this->cursorEnv();
        self::assertSame(2, self::backfill($modx, ['limit' => 2])['last_id']);
    }

    /** 3 */
    public function test_the_first_rows_are_read(): void
    {
        [$modx] = $this->cursorEnv();
        self::backfill($modx, ['limit' => 2]);
        self::assertSame([1, 2], array_map(fn($r) => $r->get('resource'), $modx->activities));
    }

    /** 3 — the run resumes at the cursor */
    public function test_the_resumed_run_continues_after_the_cursor(): void
    {
        [$modx] = $this->cursorEnv();
        $summary = self::backfill($modx, ['limit' => 2]);
        self::backfill($modx, ['limit' => 2, 'start_id' => $summary['last_id']]);
        self::assertSame([1, 2, 3, 4], array_map(fn($r) => $r->get('resource'), $modx->activities));
    }

    /** 3 */
    public function test_the_resumed_cursor(): void
    {
        [$modx] = $this->cursorEnv();
        $summary = self::backfill($modx, ['limit' => 2]);
        self::assertSame(4, self::backfill($modx, ['limit' => 2, 'start_id' => $summary['last_id']])['last_id']);
    }

    /** 3 */
    public function test_the_last_batch_completes_the_set(): void
    {
        [$modx] = $this->cursorEnv();
        $summary = self::backfill($modx, ['limit' => 2]);
        $summary = self::backfill($modx, ['limit' => 2, 'start_id' => $summary['last_id']]);
        self::backfill($modx, ['limit' => 2, 'start_id' => $summary['last_id']]);
        self::assertSame(5, count($modx->activities));
    }

    /** 3 */
    public function test_the_last_cursor(): void
    {
        [$modx] = $this->cursorEnv();
        $summary = self::backfill($modx, ['limit' => 2]);
        $summary = self::backfill($modx, ['limit' => 2, 'start_id' => $summary['last_id']]);
        self::assertSame(5, self::backfill($modx, ['limit' => 2, 'start_id' => $summary['last_id']])['last_id']);
    }

    /** 3 */
    public function test_the_finished_run_read_one_resource(): void
    {
        [$modx] = $this->cursorEnv();
        $summary = self::backfill($modx, ['limit' => 2]);
        $summary = self::backfill($modx, ['limit' => 2, 'start_id' => $summary['last_id']]);
        self::assertSame(1, self::backfill($modx, ['limit' => 2, 'start_id' => $summary['last_id']])['scanned']);
    }

    /** 3 */
    public function test_the_finished_run_created_the_last_resource(): void
    {
        [$modx] = $this->cursorEnv();
        $summary = self::backfill($modx, ['limit' => 2]);
        $summary = self::backfill($modx, ['limit' => 2, 'start_id' => $summary['last_id']]);
        self::assertSame(1, self::backfill($modx, ['limit' => 2, 'start_id' => $summary['last_id']])['created']);
    }

    /** 3 */
    public function test_the_finished_run_skipped_nothing(): void
    {
        [$modx] = $this->cursorEnv();
        $summary = self::backfill($modx, ['limit' => 2]);
        $summary = self::backfill($modx, ['limit' => 2, 'start_id' => $summary['last_id']]);
        self::assertSame(0, self::backfill($modx, ['limit' => 2, 'start_id' => $summary['last_id']])['skipped_existing']);
    }

    // --- 4. the opt-out ---------------------------------------------------------------

    /** 4 */
    public function test_the_excluded_resource_is_skipped(): void
    {
        [$modx] = $this->optOutEnv();
        self::assertSame(1, self::backfill($modx)['skipped_excluded']);
    }

    /** 4 */
    public function test_the_excluded_resource_has_no_row(): void
    {
        [$modx] = $this->optOutEnv();
        self::backfill($modx);
        self::assertSame([1, 3, 4], array_map(fn($r) => $r->get('resource'), $modx->activities));
    }

    /** 4 */
    public function test_the_run_continues(): void
    {
        [$modx] = $this->optOutEnv();
        self::assertSame(3, self::backfill($modx)['created']);
    }

    /** 4 */
    public function test_the_excluded_resource_keeps_its_row(): void
    {
        [$modx] = $this->optOutEnv();
        self::backfill($modx);
        self::assertSame(1, count($modx->resourceData));
    }

    /** @return array{0: QueryApplyingModx} the opt-out env (resource 2 excluded) */
    private function optOutEnv(): array
    {
        [$modx] = self::makeEnv();
        self::ensureSiteActor($modx);
        self::addResource($modx, 1);
        self::addResource($modx, 2);
        $modx->resourceData[2] = new FakeResourceData(['resource' => 2, 'exclude' => 1]);
        self::addResource($modx, 3);
        self::addResource($modx, 4);
        return [$modx];
    }

    /** 4 — include_excluded ignores the opt-out */
    public function test_include_excluded_skips_nothing(): void
    {
        [$modx] = self::makeEnv();
        self::ensureSiteActor($modx);
        self::addResource($modx, 1);
        self::addResource($modx, 2);
        $modx->resourceData[2] = new FakeResourceData(['resource' => 2, 'exclude' => 1]);
        self::assertSame(0, self::backfill($modx, ['include_excluded' => true])['skipped_excluded']);
    }

    /** 4 */
    public function test_include_excluded_creates_the_row(): void
    {
        [$modx] = self::makeEnv();
        self::ensureSiteActor($modx);
        self::addResource($modx, 1);
        self::addResource($modx, 2);
        $modx->resourceData[2] = new FakeResourceData(['resource' => 2, 'exclude' => 1]);
        self::backfill($modx, ['include_excluded' => true]);
        self::assertSame(2, count($modx->activities));
    }

    // --- 5. an idempotent re-run ---------------------------------------------------------

    /** 5 */
    public function test_the_first_run_creates_the_rows(): void
    {
        [$modx] = $this->idempotentEnv();
        self::backfill($modx);
        self::assertSame(2, count($modx->activities));
    }

    /** 5 */
    public function test_the_second_run_creates_nothing(): void
    {
        [$modx] = $this->idempotentEnv();
        self::backfill($modx);
        self::assertSame(0, self::backfill($modx)['created']);
    }

    /** 5 */
    public function test_the_second_run_skips_the_existing_rows(): void
    {
        [$modx] = $this->idempotentEnv();
        self::backfill($modx);
        self::assertSame(2, self::backfill($modx)['skipped_existing']);
    }

    /** 5 */
    public function test_the_second_run_reads_the_resources(): void
    {
        [$modx] = $this->idempotentEnv();
        self::backfill($modx);
        self::assertSame(2, self::backfill($modx)['scanned']);
    }

    /** 5 */
    public function test_no_duplicate_rows(): void
    {
        [$modx] = $this->idempotentEnv();
        self::backfill($modx);
        self::backfill($modx);
        self::assertSame(2, count($modx->activities));
    }

    /** 5 */
    public function test_the_cursor_still_advances(): void
    {
        [$modx] = $this->idempotentEnv();
        self::backfill($modx);
        self::assertSame(2, self::backfill($modx)['last_id']);
    }

    /** @return array{0: QueryApplyingModx} the two-resource env */
    private function idempotentEnv(): array
    {
        [$modx] = self::makeEnv();
        self::ensureSiteActor($modx);
        self::addResource($modx, 1);
        self::addResource($modx, 2);
        return [$modx];
    }

    // --- 6. the dry run ---------------------------------------------------------------------

    /** @return array{0: QueryApplyingModx, 1: SeamDelivery, 2: array} the two-resource dry run */
    private function dryRunEnv(): array
    {
        [$modx, $recorder] = self::makeEnv();
        self::ensureSiteActor($modx);
        self::addResource($modx, 1);
        self::addResource($modx, 2);
        $summary = self::backfill($modx, ['dry_run' => true]);
        return [$modx, $recorder, $summary];
    }

    /** 6 */
    public function test_the_dry_run_writes_nothing(): void
    {
        [$modx] = $this->dryRunEnv();
        self::assertSame(0, count($modx->activities));
    }

    /** 6 */
    public function test_the_dry_run_creates_nothing(): void
    {
        [, , $summary] = $this->dryRunEnv();
        self::assertSame(0, $summary['created']);
    }

    /** 6 */
    public function test_the_dry_run_reports_what_it_would_create(): void
    {
        [, , $summary] = $this->dryRunEnv();
        self::assertSame(2, $summary['would_create']);
    }

    /** 6 */
    public function test_the_dry_run_flag(): void
    {
        [, , $summary] = $this->dryRunEnv();
        self::assertTrue($summary['dry_run']);
    }

    /** 6 */
    public function test_the_dry_run_reads_the_resources(): void
    {
        [, , $summary] = $this->dryRunEnv();
        self::assertSame(2, $summary['scanned']);
    }

    /** 6 */
    public function test_the_dry_run_names_the_resources(): void
    {
        [, , $summary] = $this->dryRunEnv();
        self::assertSame(
            [['id' => 1, 'pagetitle' => 'P1'], ['id' => 2, 'pagetitle' => 'P2']],
            $summary['details'],
        );
    }

    /** 6 */
    public function test_the_dry_run_delivers_nothing(): void
    {
        [, $recorder] = $this->dryRunEnv();
        self::assertSame(0, count($recorder->deliveries));
    }

    /** 6 — a dry run after a real run skips the existing rows */
    public function test_the_real_run_created_the_rows(): void
    {
        [$modx] = $this->dryRunEnv();
        self::backfill($modx);
        self::assertSame(2, count($modx->activities));
    }

    /** 6 */
    public function test_the_dry_run_skips_the_existing_rows(): void
    {
        [$modx] = $this->dryRunEnv();
        self::backfill($modx);
        self::assertSame(2, self::backfill($modx, ['dry_run' => true])['skipped_existing']);
    }

    /** 6 */
    public function test_the_dry_run_would_create_nothing(): void
    {
        [$modx] = $this->dryRunEnv();
        self::backfill($modx);
        self::assertSame(0, self::backfill($modx, ['dry_run' => true])['would_create']);
    }

    // --- 7. the attribution branches -----------------------------------------------------------

    /** 7 — site */
    public function test_site_owns_the_row(): void
    {
        [$modx, , $svc] = self::makeEnv('site');
        $siteActor = $svc->ensureSiteActor();
        self::addResource($modx, 1, ['createdby' => 2]);
        self::backfill($modx);
        self::assertSame($siteActor->get('id'), $modx->activities[0]->get('actor'));
    }

    /** 7 */
    public function test_site_creates_the_row(): void
    {
        [$modx] = self::makeEnv('site');
        $svc = $modx->services->get('activitypub');
        $svc->ensureSiteActor();
        self::addResource($modx, 1, ['createdby' => 2]);
        self::assertSame(1, self::backfill($modx)['created']);
    }

    /** 7 — author */
    public function test_the_author_owns_the_row(): void
    {
        [$modx, , $svc] = self::makeEnv('author');
        $authorActor = $svc->ensureUserActor($modx->users[1]);
        self::addResource($modx, 1, ['createdby' => 2]);
        self::backfill($modx);
        self::assertSame($authorActor->get('id'), $modx->activities[0]->get('actor'));
    }

    /** 7 */
    public function test_the_author_username(): void
    {
        [$modx, , $svc] = self::makeEnv('author');
        $authorActor = $svc->ensureUserActor($modx->users[1]);
        self::assertSame('jane', $authorActor->get('username'));
    }

    /** 7 — author without an author */
    public function test_a_missing_author_skips_the_resource(): void
    {
        [$modx] = self::makeEnv('author');
        self::addResource($modx, 1, ['createdby' => 999]);
        self::assertSame(1, self::backfill($modx)['skipped_no_actor']);
    }

    /** 7 */
    public function test_a_missing_author_creates_no_row(): void
    {
        [$modx] = self::makeEnv('author');
        self::addResource($modx, 1, ['createdby' => 999]);
        self::backfill($modx);
        self::assertSame(0, count($modx->activities));
    }

    /** 7 */
    public function test_a_missing_author_is_counted(): void
    {
        [$modx] = self::makeEnv('author');
        self::addResource($modx, 1, ['createdby' => 999]);
        self::assertSame(0, self::backfill($modx)['created']);
    }

    /** 7 — author_with_fallback */
    public function test_the_fallback_uses_the_author(): void
    {
        [$modx, , $svc] = self::makeEnv('author_with_fallback');
        $authorActor = $svc->ensureUserActor($modx->users[1]);
        self::addResource($modx, 1, ['createdby' => 2]);
        self::backfill($modx);
        self::assertSame($authorActor->get('id'), $modx->activities[0]->get('actor'));
    }

    /** 7 */
    public function test_the_fallback_uses_the_site_actor(): void
    {
        [$modx, , $svc] = self::makeEnv('author_with_fallback');
        $siteActor = $svc->ensureSiteActor();
        self::addResource($modx, 1, ['createdby' => 999]);
        self::backfill($modx);
        self::assertSame($siteActor->get('id'), $modx->activities[0]->get('actor'));
    }

    /** 7 */
    public function test_the_fallback_creates_the_row(): void
    {
        [$modx] = self::makeEnv('author_with_fallback');
        $svc = $modx->services->get('activitypub');
        $svc->ensureSiteActor();
        self::addResource($modx, 1, ['createdby' => 999]);
        self::assertSame(1, self::backfill($modx)['created']);
    }

    /** 7 — the actor option overrides the attribution */
    public function test_the_actor_option_wins(): void
    {
        [$modx, , $svc] = self::makeEnv('site');
        $svc->ensureSiteActor();
        $otherActor = $svc->ensureUserActor($modx->users[1]);
        self::addResource($modx, 1, ['createdby' => 2]);
        self::backfill($modx, ['actor' => $otherActor->get('id')]);
        self::assertSame($otherActor->get('id'), $modx->activities[0]->get('actor'));
    }

    /** 7 — an unknown actor id is reported */
    public function test_an_unknown_actor_creates_nothing(): void
    {
        [$modx, , $svc] = self::makeEnv('site');
        $svc->ensureSiteActor();
        self::addResource($modx, 1);
        self::assertSame(0, self::backfill($modx, ['actor' => 4242])['created']);
    }

    /** 7 */
    public function test_an_unknown_actor_is_reported(): void
    {
        [$modx, , $svc] = self::makeEnv('site');
        $svc->ensureSiteActor();
        self::addResource($modx, 1);
        self::assertSame(1, count(self::backfill($modx, ['actor' => 4242])['errors']));
    }

    // --- 8. the delivery ---------------------------------------------------------------------------

    /** @return array{0: QueryApplyingModx, 1: SeamDelivery, 2: array} the two-resource env without the deliver option */
    private function deliveryEnv(array $options): array
    {
        [$modx, $recorder] = self::makeEnv();
        self::ensureSiteActor($modx);
        self::addResource($modx, 1);
        self::addResource($modx, 2);
        $summary = self::backfill($modx, $options);
        return [$modx, $recorder, $summary];
    }

    /** 8 */
    public function test_no_delivery_without_the_option(): void
    {
        [, $recorder] = $this->deliveryEnv([]);
        self::assertSame(0, count($recorder->deliveries));
    }

    /** 8 */
    public function test_the_rows_are_created_anyway(): void
    {
        [, , $summary] = $this->deliveryEnv([]);
        self::assertSame(2, $summary['created']);
    }

    /** 8 */
    public function test_one_delivery_per_created_row(): void
    {
        [, $recorder] = $this->deliveryEnv(['deliver' => true]);
        self::assertSame(2, count($recorder->deliveries));
    }

    /** 8 */
    public function test_the_deliveries_carry_the_resources(): void
    {
        [, $recorder] = $this->deliveryEnv(['deliver' => true]);
        self::assertSame([1, 2], array_map(fn($d) => $d['resource'], $recorder->deliveries));
    }

    /** 8 */
    public function test_the_run_still_creates_the_rows(): void
    {
        [, , $summary] = $this->deliveryEnv(['deliver' => true]);
        self::assertSame(2, $summary['created']);
    }

    /** 8 — the skipped rows are not delivered */
    public function test_the_excluded_resource_is_not_delivered(): void
    {
        [$modx, $recorder] = self::makeEnv();
        self::ensureSiteActor($modx);
        self::addResource($modx, 1);
        self::addResource($modx, 2);
        $modx->resourceData[2] = new FakeResourceData(['resource' => 2, 'exclude' => 1]);
        self::backfill($modx, ['deliver' => true]);
        self::assertSame(1, count($recorder->deliveries));
    }

    // --- 9. a failing resource -------------------------------------------------------------------------

    /** @return array{0: QueryApplyingModx, 1: array} the run with resource 2 unsaveable */
    private function failingEnv(): array
    {
        [$modx] = self::makeEnv();
        self::ensureSiteActor($modx);
        self::addResource($modx, 1);
        self::addResource($modx, 2);
        self::addResource($modx, 3);
        $modx->unsaveable = [2];
        $summary = self::backfill($modx);
        return [$modx, $summary];
    }

    /** 9 */
    public function test_the_failing_resource_is_counted(): void
    {
        [, $summary] = $this->failingEnv();
        self::assertSame(1, $summary['failed']);
    }

    /** 9 */
    public function test_the_other_resources_are_created(): void
    {
        [, $summary] = $this->failingEnv();
        self::assertSame(2, $summary['created']);
    }

    /** 9 */
    public function test_the_run_continues_after_the_failure(): void
    {
        [$modx] = $this->failingEnv();
        self::assertSame(2, count($modx->activities));
    }

    /** 9 */
    public function test_the_failure_is_reported(): void
    {
        [, $summary] = $this->failingEnv();
        self::assertSame(1, count($summary['errors']));
    }

    /** 9 */
    public function test_the_failure_cursor_is_the_last_id(): void
    {
        [, $summary] = $this->failingEnv();
        self::assertSame(3, $summary['last_id']);
    }

    // --- 10. the plugin and the backfill write the same row ----------------------------------------------

    /** 10 — the plugin wrote a row */
    public function test_the_plugin_wrote_a_row(): void
    {
        [$pluginEnv] = $this->identicalRowsEnv();
        self::assertSame(1, count($pluginEnv->activities));
    }

    /** 10 */
    public function test_the_backfill_wrote_a_row(): void
    {
        [, $backfillEnv] = $this->identicalRowsEnv();
        self::assertSame(1, count($backfillEnv->activities));
    }

    /** 10 */
    public function test_the_rows_are_identical(): void
    {
        [$pluginEnv, $backfillEnv] = $this->identicalRowsEnv();
        self::assertSame(
            self::rowFields($pluginEnv->activities[0]),
            self::rowFields($backfillEnv->activities[0]),
        );
    }

    /** 10 */
    public function test_the_owners_are_identical(): void
    {
        [$pluginEnv, $backfillEnv] = $this->identicalRowsEnv();
        self::assertSame(
            json_decode((string)$backfillEnv->activities[0]->get('cc'), true),
            json_decode((string)$pluginEnv->activities[0]->get('cc'), true),
        );
    }

    /** 10 — the base_path setting builds the same owner in both */
    public function test_the_base_path_owner_is_identical(): void
    {
        [$pluginEnv, $backfillEnv] = $this->basePathRowsEnv();
        self::assertSame(
            json_decode((string)$backfillEnv->activities[0]->get('cc'), true),
            json_decode((string)$pluginEnv->activities[0]->get('cc'), true),
        );
    }

    /** 10 */
    public function test_the_base_path_owner(): void
    {
        [, $backfillEnv] = $this->basePathRowsEnv();
        self::assertSame(
            ['https://social.mysite.tld/fed/users/site-admin/followers'],
            json_decode((string)$backfillEnv->activities[0]->get('cc'), true),
        );
    }

    /** @return array{0: QueryApplyingModx, 1: QueryApplyingModx} the plugin env and the backfill env of one resource */
    private function identicalRowsEnv(): array
    {
        [$pluginEnv, , $svc] = self::makeEnv();
        $svc->ensureSiteActor();
        $pluginEnv->event->name = 'OnDocPublished';
        PluginEvent::run($pluginEnv, ['id' => 42, 'docid' => 42, 'resource' => Seeds::resource(['createdby' => 1])]);

        [$backfillEnv, , $svc2] = self::makeEnv();
        $svc2->ensureSiteActor();
        self::addResource($backfillEnv, 42, ['createdby' => 1]);
        self::backfill($backfillEnv);
        return [$pluginEnv, $backfillEnv];
    }

    /** @return array{0: QueryApplyingModx, 1: QueryApplyingModx} the fed-base plugin env and backfill env */
    private function basePathRowsEnv(): array
    {
        [$pluginEnv, , $svc] = self::makeEnv();
        $pluginEnv->config['activitypub.base_path'] = 'fed';
        $svc->ensureSiteActor();
        $pluginEnv->event->name = 'OnDocPublished';
        PluginEvent::run($pluginEnv, ['id' => 42, 'docid' => 42, 'resource' => Seeds::resource(['createdby' => 1])]);

        [$backfillEnv, , $svc2] = self::makeEnv();
        $backfillEnv->config['activitypub.base_path'] = 'fed';
        $svc2->ensureSiteActor();
        self::addResource($backfillEnv, 42, ['createdby' => 1]);
        self::backfill($backfillEnv);
        return [$pluginEnv, $backfillEnv];
    }

    // --- 11. the summary line and the table guard ----------------------------------------------------------

    /** 11 — the summary line of a dry run */
    public function test_the_summary_line_of_a_dry_run(): void
    {
        [$modx] = self::makeEnv();
        self::ensureSiteActor($modx);
        self::addResource($modx, 1);
        $summary = self::backfill($modx, ['dry_run' => true]);
        self::assertSame(
            'Dry run · site_url: https://social.mysite.tld · Scanned 1 · created 0 · would create 1 · skipped_existing 0 · skipped_excluded 0 · skipped_template 0 · skipped_no_actor 0 · failed 0 · next cursor: 1',
            Backfill::summaryLine($summary),
        );
    }

    /** 11 */
    public function test_the_summary_line(): void
    {
        [$modx] = self::makeEnv();
        self::ensureSiteActor($modx);
        self::addResource($modx, 1);
        self::addResource($modx, 2);
        $summary = self::backfill($modx);
        self::assertSame(
            'site_url: https://social.mysite.tld · Scanned 2 · created 2 · skipped_existing 0 · skipped_excluded 0 · skipped_template 0 · skipped_no_actor 0 · failed 0 · next cursor: 2',
            Backfill::summaryLine($summary),
        );
    }

    /** 11 — the tables do not exist yet: the run is a no-op */
    public function test_without_the_tables_nothing_is_read(): void
    {
        [$modx] = self::makeEnv();
        self::ensureSiteActor($modx);
        self::addResource($modx, 1);
        $modx->existingTables = [];
        self::assertSame(0, self::backfill($modx)['scanned']);
    }

    /** 11 */
    public function test_without_the_tables_nothing_is_created(): void
    {
        [$modx] = self::makeEnv();
        self::ensureSiteActor($modx);
        self::addResource($modx, 1);
        $modx->existingTables = [];
        self::backfill($modx);
        self::assertSame(0, count($modx->activities));
    }

    /** 11 */
    public function test_without_the_tables_the_run_is_reported(): void
    {
        [$modx] = self::makeEnv();
        self::ensureSiteActor($modx);
        self::addResource($modx, 1);
        $modx->existingTables = [];
        self::assertSame(1, count(self::backfill($modx)['errors']));
    }

    // --- 12. the snippet -------------------------------------------------------------------------------------

    /** 12 */
    public function test_the_snippet_reports_the_dry_run(): void
    {
        [$modx] = self::makeEnv();
        self::ensureSiteActor($modx);
        self::addResource($modx, 1);
        self::addResource($modx, 2);
        $out = self::runSnippet($modx, ['dry_run' => 1]);
        self::assertSame(
            'Dry run · site_url: https://social.mysite.tld · Scanned 2 · created 0 · would create 2 · skipped_existing 0 · skipped_excluded 0 · skipped_template 0 · skipped_no_actor 0 · failed 0 · next cursor: 2',
            $out,
        );
    }

    /** 12 */
    public function test_the_snippet_writes_nothing(): void
    {
        [$modx] = self::makeEnv();
        self::ensureSiteActor($modx);
        self::addResource($modx, 1);
        self::addResource($modx, 2);
        self::runSnippet($modx, ['dry_run' => 1]);
        self::assertSame(0, count($modx->activities));
    }

    /** 12 */
    public function test_the_snippet_honours_the_limit(): void
    {
        [$modx] = self::makeEnv();
        self::ensureSiteActor($modx);
        self::addResource($modx, 1);
        self::addResource($modx, 2);
        $out = self::runSnippet($modx, ['dry_run' => 0, 'limit' => 1]);
        self::assertSame(
            'site_url: https://social.mysite.tld · Scanned 1 · created 1 · skipped_existing 0 · skipped_excluded 0 · skipped_template 0 · skipped_no_actor 0 · failed 0 · next cursor: 1',
            $out,
        );
    }

    /** 12 */
    public function test_the_snippet_writes_the_row(): void
    {
        [$modx] = self::makeEnv();
        self::ensureSiteActor($modx);
        self::addResource($modx, 1);
        self::addResource($modx, 2);
        self::runSnippet($modx, ['dry_run' => 0, 'limit' => 1]);
        self::assertSame(1, count($modx->activities));
    }

    /** 12 — the dry run is the default of the snippet */
    public function test_the_snippet_defaults_to_a_dry_run(): void
    {
        [$modx] = self::makeEnv();
        self::ensureSiteActor($modx);
        self::addResource($modx, 1);
        self::runSnippet($modx);
        self::assertSame(0, count($modx->activities));
    }
}

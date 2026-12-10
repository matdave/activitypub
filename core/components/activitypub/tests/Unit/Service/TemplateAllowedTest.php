<?php

namespace MatDave\ActivityPub\Tests\Unit\Service;

use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Tests\Support\ConditionModx;
use MatDave\ActivityPub\Tests\Support\PluginEvent;
use MatDave\ActivityPub\Tests\Support\SeamDelivery;
use MatDave\ActivityPub\Tests\Support\Seeds;
use MatDave\ActivityPub\Utils\Backfill;
use PHPUnit\Framework\TestCase;

/**
 * The per-template publish filter (activitypub.templates): the
 * Service::templateAllowed() gate — empty publishes everything, a positive
 * list is an allowlist, any negative entry makes the list an exclusion
 * (template 0 supported), mixed lists and invalid entries are ignored with
 * one warning per problem, the parse is memoized per request — plus the
 * plugin parity (a filtered Create/Update skips silently, a retraction of a
 * previously published post is never gated, template 0 covered) and the
 * backfill parity (skipped_template, the dry run, include_excluded governs
 * the opt-out only, the identical-row proof for allowed templates and the
 * idempotent re-run).
 *
 * Port of tests/ap_template_filter_test.php — one test method per old
 * check(), the old label named in a comment on the matching assertion.
 * Byte-exact JSON stays byte-exact: assertSame over the decoded column,
 * never a canonicalizing json assertion.
 */
final class TemplateAllowedTest extends TestCase
{
    private const SITE = 'https://social.mysite.tld';

    private static ConditionModx $modx;

    private static SeamDelivery $delivery;

    private static function service(): Service
    {
        return self::$modx->services->get('activitypub');
    }

    /** The template-filter environment: the service registered, no delivery yet. */
    private static function env(string $templates = ''): ConditionModx
    {
        $modx = new ConditionModx([
            'site_url' => self::SITE . '/',
            'activitypub.attribution' => 'site',
            'activitypub.site_user' => 1,
            'activitypub.nodeName' => 'site admin',
            'activitypub.templates' => $templates,
        ]);
        $modx->users[] = ['id' => 1, 'username' => 'admin'];
        $svc = (new \ReflectionClass(Service::class))->newInstanceWithoutConstructor();
        $svc->modx = $modx;
        self::$delivery = new SeamDelivery($modx);
        $svc->setDelivery(self::$delivery);
        $modx->services->items['activitypub'] = $svc;
        return self::$modx = $modx;
    }

    /** The plugin include with a fresh POST, exactly like a MODX event invocation. */
    private static function runPlugin(ConditionModx $modx, array $scriptProperties, array $post = [])
    {
        $_POST = $post;
        try {
            return PluginEvent::run($modx, $scriptProperties);
        } finally {
            $_POST = [];
        }
    }

    private static function backfill(ConditionModx $modx, array $options = []): array
    {
        return (new Backfill(self::service()))->run($options);
    }

    private static function addResource(ConditionModx $modx, int $id, array $data = [])
    {
        return Seeds::addResourceRow($modx, $id, $data + ['pagetitle' => 'P' . $id, 'createdby' => 1]);
    }

    private static function warns(ConditionModx $modx): array
    {
        return array_values(array_filter($modx->logs, fn ($l) => $l[0] === \MODX\Revolution\modX::LOG_LEVEL_WARN && str_contains($l[1], 'activitypub.templates')));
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

    /** The memoized gate of the service, read through reflection. */
    private static function gateMemo(Service $svc): array
    {
        $ref = new \ReflectionClass($svc);
        return [
            'raw' => $ref->getProperty('templateGateRaw')->getValue($svc),
            'gate' => $ref->getProperty('templateGate')->getValue($svc),
        ];
    }

    // --- 1. the gate: an empty setting publishes every template ------------

    /** 1 unset publishes template 0 */
    public function test_unset_publishes_template_0(): void
    {
        self::env('');
        self::assertTrue(self::service()->templateAllowed(0));
    }

    /** 1 unset publishes template 1 */
    public function test_unset_publishes_template_1(): void
    {
        self::env('');
        self::assertTrue(self::service()->templateAllowed(1));
    }

    /** 1 unset publishes template 99 */
    public function test_unset_publishes_template_99(): void
    {
        self::env('');
        self::assertTrue(self::service()->templateAllowed(99));
    }

    /** 1 a whitespace-only setting publishes everything */
    public function test_a_whitespace_only_setting_publishes_everything(): void
    {
        self::env('   ');
        self::assertTrue(self::service()->templateAllowed(3));
    }

    // --- 2. the gate: a positive list is an allowlist ----------------------

    /** 2 template 1 publishes */
    public function test_template_1_publishes(): void
    {
        self::env('1, 3, 4');
        self::assertTrue(self::service()->templateAllowed(1));
    }

    /** 2 template 3 publishes */
    public function test_template_3_publishes(): void
    {
        self::env('1, 3, 4');
        self::assertTrue(self::service()->templateAllowed(3));
    }

    /** 2 template 4 publishes */
    public function test_template_4_publishes(): void
    {
        self::env('1, 3, 4');
        self::assertTrue(self::service()->templateAllowed(4));
    }

    /** 2 template 0 is filtered */
    public function test_template_0_is_filtered(): void
    {
        self::env('1, 3, 4');
        self::assertFalse(self::service()->templateAllowed(0));
    }

    /** 2 template 2 is filtered */
    public function test_template_2_is_filtered(): void
    {
        self::env('1, 3, 4');
        self::assertFalse(self::service()->templateAllowed(2));
    }

    /** 2 template 5 is filtered */
    public function test_template_5_is_filtered(): void
    {
        self::env('1, 3, 4');
        self::assertFalse(self::service()->templateAllowed(5));
    }

    /** 2 commas and whitespace both separate */
    public function test_commas_and_whitespace_both_separate(): void
    {
        $svc = self::env("1,3\n\t4");
        $svc = self::service();
        self::assertTrue($svc->templateAllowed(1) && $svc->templateAllowed(3) && $svc->templateAllowed(4));
    }

    /** 2 the unlisted template is filtered */
    public function test_the_unlisted_template_is_filtered(): void
    {
        self::env("1,3\n\t4");
        self::assertFalse(self::service()->templateAllowed(2));
    }

    /** 2 a duplicate id stays in the list */
    public function test_a_duplicate_id_stays_in_the_list(): void
    {
        $svc = self::env('1,1,3');
        $svc = self::service();
        self::assertTrue($svc->templateAllowed(1) && $svc->templateAllowed(3));
    }

    /** 2 a duplicate id adds nothing */
    public function test_a_duplicate_id_adds_nothing(): void
    {
        self::env('1,1,3');
        self::assertFalse(self::service()->templateAllowed(2));
    }

    // --- 3. the gate: any negative entry makes the list an exclusion -------

    /** 3 template 0 is excluded */
    public function test_template_0_is_excluded(): void
    {
        self::env('-0,-2,-5');
        self::assertFalse(self::service()->templateAllowed(0));
    }

    /** 3 template 2 is excluded */
    public function test_template_2_is_excluded(): void
    {
        self::env('-0,-2,-5');
        self::assertFalse(self::service()->templateAllowed(2));
    }

    /** 3 template 5 is excluded */
    public function test_template_5_is_excluded(): void
    {
        self::env('-0,-2,-5');
        self::assertFalse(self::service()->templateAllowed(5));
    }

    /** 3 template 1 publishes */
    public function test_template_1_publishes_in_exclusion_mode(): void
    {
        self::env('-0,-2,-5');
        self::assertTrue(self::service()->templateAllowed(1));
    }

    /** 3 template 3 publishes */
    public function test_template_3_publishes_in_exclusion_mode(): void
    {
        self::env('-0,-2,-5');
        self::assertTrue(self::service()->templateAllowed(3));
    }

    /** 3 template 99 publishes */
    public function test_template_99_publishes_in_exclusion_mode(): void
    {
        self::env('-0,-2,-5');
        self::assertTrue(self::service()->templateAllowed(99));
    }

    /** 3 the single exclusion works */
    public function test_the_single_exclusion_works(): void
    {
        self::env('-2');
        self::assertFalse(self::service()->templateAllowed(2));
    }

    /** 3 everything else publishes */
    public function test_everything_else_publishes(): void
    {
        $svc = self::env('-2');
        $svc = self::service();
        self::assertTrue($svc->templateAllowed(0) && $svc->templateAllowed(1));
    }

    /** 3 -0 excludes the templateless resources */
    public function test_minus_zero_excludes_the_templateless_resources(): void
    {
        self::env('-0');
        self::assertFalse(self::service()->templateAllowed(0));
    }

    /** 3 -0 leaves the rest alone */
    public function test_minus_zero_leaves_the_rest_alone(): void
    {
        self::env('-0');
        self::assertTrue(self::service()->templateAllowed(1));
    }

    /** 3 a duplicate exclusion works */
    public function test_a_duplicate_exclusion_works(): void
    {
        self::env('-2,-2');
        self::assertFalse(self::service()->templateAllowed(2));
    }

    /** 3 a duplicate exclusion adds nothing */
    public function test_a_duplicate_exclusion_adds_nothing(): void
    {
        self::env('-2,-2');
        self::assertTrue(self::service()->templateAllowed(1));
    }

    // --- 4. the gate: warnings fire once per problem per run ---------------

    /** 4 a mixed list still excludes the negated id */
    public function test_a_mixed_list_still_excludes_the_negated_id(): void
    {
        self::env('1, -2, 3');
        self::assertFalse(self::service()->templateAllowed(2));
    }

    /** 4 the ignored positives publish again */
    public function test_the_ignored_positives_publish_again(): void
    {
        $svc = self::env('1, -2, 3');
        $svc = self::service();
        self::assertTrue($svc->templateAllowed(1) && $svc->templateAllowed(3));
    }

    /** 4 exactly one mixed-list warning */
    public function test_exactly_one_mixed_list_warning(): void
    {
        $svc = self::env('1, -2, 3');
        $svc = self::service();
        $svc->templateAllowed(2);
        self::assertSame(1, count(self::warns(self::$modx)));
    }

    /** 4 the warning names the ignored positives */
    public function test_the_mixed_warning_names_the_ignored_positives(): void
    {
        $svc = self::env('1, -2, 3');
        $svc = self::service();
        $svc->templateAllowed(2);
        self::assertTrue(str_contains(self::warns(self::$modx)[0][1] ?? '', "'1', '3'"));
    }

    /** 4 the valid remainder still applies */
    public function test_the_valid_remainder_still_applies(): void
    {
        $svc = self::env('1, x, 3');
        $svc = self::service();
        self::assertTrue($svc->templateAllowed(1) && $svc->templateAllowed(3));
    }

    /** 4 the invalid entry filters nothing */
    public function test_the_invalid_entry_filters_nothing(): void
    {
        self::env('1, x, 3');
        self::assertFalse(self::service()->templateAllowed(2));
    }

    /** 4 exactly one invalid-entry warning */
    public function test_exactly_one_invalid_entry_warning(): void
    {
        $svc = self::env('1, x, 3');
        $svc = self::service();
        $svc->templateAllowed(2);
        self::assertSame(1, count(self::warns(self::$modx)));
    }

    /** 4 the warning names the invalid entry */
    public function test_the_invalid_warning_names_the_invalid_entry(): void
    {
        $svc = self::env('1, x, 3');
        $svc = self::service();
        $svc->templateAllowed(2);
        self::assertTrue(str_contains(self::warns(self::$modx)[0][1] ?? '', "'x'"));
    }

    /** 4 a list with no usable entry filters nothing */
    public function test_a_list_with_no_usable_entry_filters_nothing(): void
    {
        $svc = self::env('x, y');
        $svc = self::service();
        self::assertTrue($svc->templateAllowed(0) && $svc->templateAllowed(1) && $svc->templateAllowed(2));
    }

    /** 4 one warning for it */
    public function test_one_warning_for_the_unusable_list(): void
    {
        $svc = self::env('x, y');
        $svc = self::service();
        $svc->templateAllowed(0);
        self::assertSame(1, count(self::warns(self::$modx)));
    }

    /** 4 the two problems of one list */
    public function test_the_two_problems_of_one_list(): void
    {
        self::env('1, x, -2');
        self::assertFalse(self::service()->templateAllowed(2));
    }

    /** 4 two warnings, one per problem */
    public function test_two_warnings_one_per_problem(): void
    {
        $svc = self::env('1, x, -2');
        $svc = self::service();
        $svc->templateAllowed(2);
        self::assertSame(2, count(self::warns(self::$modx)));
    }

    /** 4 the invalid warning */
    public function test_the_invalid_warning_of_the_two_problem_list(): void
    {
        $svc = self::env('1, x, -2');
        $svc = self::service();
        $svc->templateAllowed(2);
        self::assertTrue((bool)array_filter(self::warns(self::$modx), fn ($l) => str_contains($l[1], "'x'")));
    }

    /** 4 the mixed warning */
    public function test_the_mixed_warning_of_the_two_problem_list(): void
    {
        $svc = self::env('1, x, -2');
        $svc = self::service();
        $svc->templateAllowed(2);
        self::assertTrue((bool)array_filter(self::warns(self::$modx), fn ($l) => str_contains($l[1], "'1'")));
    }

    /** 4 five calls, still two warnings */
    public function test_five_calls_still_two_warnings(): void
    {
        $svc = self::env('1, x, -2');
        $svc = self::service();
        $svc->templateAllowed(0);
        $svc->templateAllowed(1);
        $svc->templateAllowed(2);
        $svc->templateAllowed(3);
        $svc->templateAllowed(4);
        self::assertSame(2, count(self::warns(self::$modx)));
    }

    /** 4 the changed list still excludes its id */
    public function test_the_changed_list_still_excludes_its_id(): void
    {
        $svc = self::env('1, x, -2');
        $svc = self::service();
        $svc->templateAllowed(0);
        $svc->modx->config['activitypub.templates'] = '5, y, -7';
        self::assertFalse($svc->templateAllowed(7));
    }

    /** 4 the ignored positive of the new list publishes */
    public function test_the_ignored_positive_of_the_new_list_publishes(): void
    {
        $svc = self::env('1, x, -2');
        $svc = self::service();
        $svc->templateAllowed(0);
        $svc->modx->config['activitypub.templates'] = '5, y, -7';
        $svc->templateAllowed(7);
        self::assertTrue($svc->templateAllowed(5));
    }

    /** 4 the re-parse warns nothing */
    public function test_the_re_parse_warns_nothing(): void
    {
        $svc = self::env('1, x, -2');
        $svc = self::service();
        $svc->templateAllowed(0);
        $svc->modx->config['activitypub.templates'] = '5, y, -7';
        $svc->templateAllowed(7);
        $svc->templateAllowed(5);
        self::assertSame(2, count(self::warns(self::$modx)));
    }

    // --- 5. the gate: the parse is memoized per request --------------------

    /** 5 the memo holds the raw value */
    public function test_the_memo_holds_the_raw_value(): void
    {
        $svc = self::env('1, 3, 4');
        $svc = self::service();
        $svc->templateAllowed(1);
        self::assertSame('1, 3, 4', self::gateMemo($svc)['raw']);
    }

    /** 5 the memo holds the parsed allowlist */
    public function test_the_memo_holds_the_parsed_allowlist(): void
    {
        $svc = self::env('1, 3, 4');
        $svc = self::service();
        $svc->templateAllowed(1);
        self::assertSame(['mode' => 'allow', 'ids' => [1, 3, 4]], self::gateMemo($svc)['gate']);
    }

    /** 5 repeated calls keep the memo */
    public function test_repeated_calls_keep_the_memo(): void
    {
        $svc = self::env('1, 3, 4');
        $svc = self::service();
        $svc->templateAllowed(1);
        $svc->templateAllowed(2);
        $svc->templateAllowed(3);
        self::assertSame('1, 3, 4', self::gateMemo($svc)['raw']);
    }

    /** 5 a changed value is re-parsed */
    public function test_a_changed_value_is_re_parsed(): void
    {
        $svc = self::env('1, 3, 4');
        $svc = self::service();
        $svc->templateAllowed(1);
        $svc->modx->config['activitypub.templates'] = '-2';
        $svc->templateAllowed(2);
        self::assertSame(['raw' => '-2', 'gate' => ['mode' => 'exclude', 'ids' => [2]]], self::gateMemo($svc));
    }

    // --- 6. the plugin: the filter gates Create and Update -----------------

    /** 6 the filtered template saves no row */
    public function test_the_filtered_template_saves_no_row(): void
    {
        $m = self::env('1');
        self::service()->ensureSiteActor();
        $m->event->name = 'OnDocFormSave';
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => Seeds::resource(['id' => 42, 'template' => 2, 'createdby' => 1])]);
        self::assertSame(0, count($m->activities));
    }

    /** 6 the filtered template skips silently */
    public function test_the_filtered_template_skips_silently(): void
    {
        $m = self::env('1');
        self::service()->ensureSiteActor();
        $m->event->name = 'OnDocFormSave';
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => Seeds::resource(['id' => 42, 'template' => 2, 'createdby' => 1])]);
        self::assertSame(0, count($m->logs));
    }

    /** 6 the filtered template delivers nothing */
    public function test_the_filtered_template_delivers_nothing(): void
    {
        $m = self::env('1');
        self::service()->ensureSiteActor();
        $m->event->name = 'OnDocFormSave';
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => Seeds::resource(['id' => 42, 'template' => 2, 'createdby' => 1])]);
        self::assertSame(0, count(self::$delivery->deliveries));
    }

    /** 6 the allowed template saves a Create row */
    public function test_the_allowed_template_saves_a_create_row(): void
    {
        $m = self::env('1');
        self::service()->ensureSiteActor();
        $m->event->name = 'OnDocFormSave';
        self::runPlugin($m, ['mode' => 'new', 'id' => 43, 'resource' => Seeds::resource(['id' => 43, 'template' => 1, 'createdby' => 1])]);
        self::assertSame(1, count($m->activities));
    }

    /** 6 the row is a Create */
    public function test_the_allowed_row_is_a_create(): void
    {
        $m = self::env('1');
        self::service()->ensureSiteActor();
        $m->event->name = 'OnDocFormSave';
        self::runPlugin($m, ['mode' => 'new', 'id' => 43, 'resource' => Seeds::resource(['id' => 43, 'template' => 1, 'createdby' => 1])]);
        self::assertSame('Create', $m->activities[0]->get('action'));
    }

    /** 6 the row is delivered */
    public function test_the_allowed_row_is_delivered(): void
    {
        $m = self::env('1');
        self::service()->ensureSiteActor();
        $m->event->name = 'OnDocFormSave';
        self::runPlugin($m, ['mode' => 'new', 'id' => 43, 'resource' => Seeds::resource(['id' => 43, 'template' => 1, 'createdby' => 1])]);
        self::assertSame(1, count(self::$delivery->deliveries));
    }

    /** 6 the allowed template saves an Update row */
    public function test_the_allowed_template_saves_an_update_row(): void
    {
        $m = self::env('1');
        self::service()->ensureSiteActor();
        $m->event->name = 'OnDocFormSave';
        // the second save changes the title: the no-op Update suppression
        // would eat an unchanged save (the old harness's query fake never
        // matched the latestContentHash lookup, so its unchanged save was
        // never suppressed — the port keeps the assertion meaningful under
        // the correct fake)
        self::runPlugin($m, ['mode' => 'new', 'id' => 43, 'resource' => Seeds::resource(['id' => 43, 'template' => 1, 'createdby' => 1])]);
        self::runPlugin($m, ['mode' => 'upd', 'id' => 43, 'resource' => Seeds::resource(['id' => 43, 'template' => 1, 'createdby' => 1, 'pagetitle' => 'Hello changed'])]);
        self::assertSame(2, count($m->activities));
    }

    /** 6 the row is an Update */
    public function test_the_second_row_is_an_update(): void
    {
        $m = self::env('1');
        self::service()->ensureSiteActor();
        $m->event->name = 'OnDocFormSave';
        self::runPlugin($m, ['mode' => 'new', 'id' => 43, 'resource' => Seeds::resource(['id' => 43, 'template' => 1, 'createdby' => 1])]);
        self::runPlugin($m, ['mode' => 'upd', 'id' => 43, 'resource' => Seeds::resource(['id' => 43, 'template' => 1, 'createdby' => 1, 'pagetitle' => 'Hello changed'])]);
        self::assertSame('Update', $m->activities[1]->get('action'));
    }

    /** 6 an empty setting leaves the plugin unchanged */
    public function test_an_empty_setting_leaves_the_plugin_unchanged(): void
    {
        $m = self::env('');
        self::service()->ensureSiteActor();
        $m->event->name = 'OnDocFormSave';
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => Seeds::resource(['id' => 42, 'template' => 2, 'createdby' => 1])]);
        self::assertSame(1, count($m->activities));
    }

    // --- 7. the plugin: a retraction is never gated ------------------------

    /** 7 the pre-filter post exists */
    public function test_the_pre_filter_post_exists(): void
    {
        $m = self::env('');
        self::service()->ensureSiteActor();
        $m->event->name = 'OnDocFormSave';
        $resource = Seeds::resource(['id' => 42, 'template' => 2, 'createdby' => 1]);
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => $resource]);
        self::assertSame(1, count($m->activities));
    }

    /** 7 the unpublish still records the Delete */
    public function test_the_unpublish_still_records_the_delete(): void
    {
        $m = self::env('');
        self::service()->ensureSiteActor();
        $m->event->name = 'OnDocFormSave';
        $resource = Seeds::resource(['id' => 42, 'template' => 2, 'createdby' => 1]);
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => $resource]);
        $m->config['activitypub.templates'] = '-2';
        $resource->set('published', 0);
        $m->event->name = 'OnDocUnPublished';
        self::runPlugin($m, ['id' => 42, 'resource' => $resource]);
        self::assertSame('Delete', $m->activities[1]->get('action'));
    }

    /** 7 the Delete carries a Tombstone */
    public function test_the_delete_carries_a_tombstone(): void
    {
        $m = self::env('');
        self::service()->ensureSiteActor();
        $m->event->name = 'OnDocFormSave';
        $resource = Seeds::resource(['id' => 42, 'template' => 2, 'createdby' => 1]);
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => $resource]);
        $m->config['activitypub.templates'] = '-2';
        $resource->set('published', 0);
        $m->event->name = 'OnDocUnPublished';
        self::runPlugin($m, ['id' => 42, 'resource' => $resource]);
        self::assertSame('Tombstone', $m->activities[1]->get('type'));
    }

    /** 7 the unpublish skips silently */
    public function test_the_unpublish_skips_silently(): void
    {
        $m = self::env('');
        self::service()->ensureSiteActor();
        $m->event->name = 'OnDocFormSave';
        $resource = Seeds::resource(['id' => 42, 'template' => 2, 'createdby' => 1]);
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => $resource]);
        $m->config['activitypub.templates'] = '-2';
        $resource->set('published', 0);
        $m->event->name = 'OnDocUnPublished';
        self::runPlugin($m, ['id' => 42, 'resource' => $resource]);
        self::assertSame(0, count($m->logs));
    }

    /** 7 the Delete is delivered */
    public function test_the_unpublish_delete_is_delivered(): void
    {
        $m = self::env('');
        self::service()->ensureSiteActor();
        $m->event->name = 'OnDocFormSave';
        $resource = Seeds::resource(['id' => 42, 'template' => 2, 'createdby' => 1]);
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => $resource]);
        $m->config['activitypub.templates'] = '-2';
        $resource->set('published', 0);
        $m->event->name = 'OnDocUnPublished';
        self::runPlugin($m, ['id' => 42, 'resource' => $resource]);
        self::assertSame(2, count(self::$delivery->deliveries));
    }

    /** 7 the delete of a filtered template still retracts */
    public function test_the_delete_of_a_filtered_template_still_retracts(): void
    {
        $m = self::env('-2');
        self::service()->ensureSiteActor();
        $m->activities[] = new \MatDave\ActivityPub\Tests\Support\Fakes\FakeActivity(['resource' => 42, 'action' => 'Create']);
        $m->event->name = 'OnDocFormDelete';
        self::runPlugin($m, ['id' => 42, 'resource' => Seeds::resource(['id' => 42, 'template' => 2, 'deleted' => 1, 'createdby' => 1])]);
        self::assertSame('Delete', $m->activities[1]->get('action'));
    }

    /** 7 a never published filtered resource retracts nothing */
    public function test_a_never_published_filtered_resource_retracts_nothing(): void
    {
        $m = self::env('-2');
        self::service()->ensureSiteActor();
        $m->event->name = 'OnDocUnPublished';
        self::runPlugin($m, ['id' => 42, 'resource' => Seeds::resource(['id' => 42, 'template' => 2, 'published' => 0, 'createdby' => 1])]);
        self::assertSame(0, count($m->activities));
    }

    // --- 8. the plugin: template 0 -----------------------------------------

    /** 8 a templateless resource is filtered */
    public function test_a_templateless_resource_is_filtered(): void
    {
        $m = self::env('-0');
        self::service()->ensureSiteActor();
        $m->event->name = 'OnDocFormSave';
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => Seeds::resource(['id' => 42, 'createdby' => 1])]);
        self::assertSame(0, count($m->activities));
    }

    /** 8 the filter skips silently */
    public function test_the_template0_filter_skips_silently(): void
    {
        $m = self::env('-0');
        self::service()->ensureSiteActor();
        $m->event->name = 'OnDocFormSave';
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => Seeds::resource(['id' => 42, 'createdby' => 1])]);
        self::assertSame(0, count($m->logs));
    }

    /** 8 a templated resource publishes */
    public function test_a_templated_resource_publishes(): void
    {
        $m = self::env('-0');
        self::service()->ensureSiteActor();
        $m->event->name = 'OnDocFormSave';
        self::runPlugin($m, ['mode' => 'new', 'id' => 43, 'resource' => Seeds::resource(['id' => 43, 'template' => 1, 'createdby' => 1])]);
        self::assertSame(1, count($m->activities));
    }

    /** 8 a templateless post still retracts */
    public function test_a_templateless_post_still_retracts(): void
    {
        $m = self::env('');
        self::service()->ensureSiteActor();
        $m->event->name = 'OnDocFormSave';
        $resource = Seeds::resource(['id' => 42, 'createdby' => 1]);
        self::runPlugin($m, ['mode' => 'new', 'id' => 42, 'resource' => $resource]);
        $m->config['activitypub.templates'] = '-0';
        $resource->set('published', 0);
        $m->event->name = 'OnDocUnPublished';
        self::runPlugin($m, ['id' => 42, 'resource' => $resource]);
        self::assertSame('Delete', $m->activities[1]->get('action'));
    }

    // --- 9. the backfill: skipped_template ---------------------------------

    /** 9 created */
    public function test_the_backfill_created_the_allowed_ones(): void
    {
        $m = self::env('1, 3');
        self::service()->ensureSiteActor();
        self::addResource($m, 1, ['template' => 1]);
        self::addResource($m, 2, ['template' => 2]);
        self::addResource($m, 3, ['template' => 3]);
        self::assertSame(2, self::backfill($m)['created']);
    }

    /** 9 skipped_template */
    public function test_the_backfill_counts_the_filtered_one(): void
    {
        $m = self::env('1, 3');
        self::service()->ensureSiteActor();
        self::addResource($m, 1, ['template' => 1]);
        self::addResource($m, 2, ['template' => 2]);
        self::addResource($m, 3, ['template' => 3]);
        self::assertSame(1, self::backfill($m)['skipped_template']);
    }

    /** 9 the filtered resource has no row */
    public function test_the_filtered_resource_has_no_row(): void
    {
        $m = self::env('1, 3');
        self::service()->ensureSiteActor();
        self::addResource($m, 1, ['template' => 1]);
        self::addResource($m, 2, ['template' => 2]);
        self::addResource($m, 3, ['template' => 3]);
        self::backfill($m);
        self::assertSame([1, 3], array_map(fn ($r) => $r->get('resource'), $m->activities));
    }

    /** 9 the filter skips silently */
    public function test_the_backfill_filter_skips_silently(): void
    {
        $m = self::env('1, 3');
        self::service()->ensureSiteActor();
        self::addResource($m, 1, ['template' => 1]);
        self::addResource($m, 2, ['template' => 2]);
        self::addResource($m, 3, ['template' => 3]);
        self::backfill($m);
        self::assertSame(0, count(self::warns($m)));
    }

    /** 9 the summary line counts the filter */
    public function test_the_summary_line_counts_the_filter(): void
    {
        $m = self::env('1, 3');
        self::service()->ensureSiteActor();
        self::addResource($m, 1, ['template' => 1]);
        self::addResource($m, 2, ['template' => 2]);
        self::addResource($m, 3, ['template' => 3]);
        $summary = self::backfill($m);
        self::assertTrue(str_contains(Backfill::summaryLine($summary), 'skipped_template 1'));
    }

    /** 9 the dry run counts the filter */
    public function test_the_dry_run_counts_the_filter(): void
    {
        $m = self::env('1, 3');
        self::service()->ensureSiteActor();
        self::addResource($m, 1, ['template' => 1]);
        self::addResource($m, 2, ['template' => 2]);
        self::addResource($m, 3, ['template' => 3]);
        self::assertSame(1, self::backfill($m, ['dry_run' => true])['skipped_template']);
    }

    /** 9 the dry run would create the allowed ones */
    public function test_the_dry_run_would_create_the_allowed_ones(): void
    {
        $m = self::env('1, 3');
        self::service()->ensureSiteActor();
        self::addResource($m, 1, ['template' => 1]);
        self::addResource($m, 2, ['template' => 2]);
        self::addResource($m, 3, ['template' => 3]);
        self::assertSame(2, self::backfill($m, ['dry_run' => true])['would_create']);
    }

    /** 9 the dry run writes nothing */
    public function test_the_dry_run_writes_nothing(): void
    {
        $m = self::env('1, 3');
        self::service()->ensureSiteActor();
        self::addResource($m, 1, ['template' => 1]);
        self::addResource($m, 2, ['template' => 2]);
        self::addResource($m, 3, ['template' => 3]);
        self::backfill($m, ['dry_run' => true]);
        self::assertSame(0, count($m->activities));
    }

    // --- 10. the backfill: exclusion mode, template 0, the TV stays TV-only ---

    /** 10 the excluded template is skipped */
    public function test_the_excluded_template_is_skipped(): void
    {
        $m = self::env('-2');
        self::service()->ensureSiteActor();
        self::addResource($m, 1, ['template' => 1]);
        self::addResource($m, 2, ['template' => 2]);
        self::assertSame(1, self::backfill($m)['skipped_template']);
    }

    /** 10 the rest is created */
    public function test_the_rest_is_created(): void
    {
        $m = self::env('-2');
        self::service()->ensureSiteActor();
        self::addResource($m, 1, ['template' => 1]);
        self::addResource($m, 2, ['template' => 2]);
        self::assertSame(1, self::backfill($m)['created']);
    }

    /** 10 the templateless resource is skipped */
    public function test_the_templateless_resource_is_skipped(): void
    {
        $m = self::env('-0');
        self::service()->ensureSiteActor();
        self::addResource($m, 1, ['template' => 0]);
        self::addResource($m, 2, ['template' => 1]);
        self::assertSame(1, self::backfill($m)['skipped_template']);
    }

    /** 10 the templated resource is created */
    public function test_the_templated_resource_is_created(): void
    {
        $m = self::env('-0');
        self::service()->ensureSiteActor();
        self::addResource($m, 1, ['template' => 0]);
        self::addResource($m, 2, ['template' => 1]);
        self::backfill($m);
        self::assertSame([2], array_map(fn ($r) => $r->get('resource'), $m->activities));
    }

    /** 10 the opt-out runs first */
    public function test_the_opt_out_runs_first(): void
    {
        $m = self::env('-2');
        self::service()->ensureSiteActor();
        self::addResource($m, 1, ['template' => 2]);
        $m->resourceData[1] = new \MatDave\ActivityPub\Tests\Support\Fakes\FakeResourceData(['resource' => 1, 'exclude' => 1]);
        self::addResource($m, 2, ['template' => 1]);
        self::assertSame(1, self::backfill($m)['skipped_excluded']);
    }

    /** 10 the opt-out skip is not a template skip */
    public function test_the_opt_out_skip_is_not_a_template_skip(): void
    {
        $m = self::env('-2');
        self::service()->ensureSiteActor();
        self::addResource($m, 1, ['template' => 2]);
        $m->resourceData[1] = new \MatDave\ActivityPub\Tests\Support\Fakes\FakeResourceData(['resource' => 1, 'exclude' => 1]);
        self::addResource($m, 2, ['template' => 1]);
        self::assertSame(0, self::backfill($m)['skipped_template']);
    }

    /** 10 the excluded resource gets no activity */
    public function test_the_excluded_resource_gets_no_activity(): void
    {
        $m = self::env('-2');
        self::service()->ensureSiteActor();
        self::addResource($m, 1, ['template' => 2]);
        $m->resourceData[1] = new \MatDave\ActivityPub\Tests\Support\Fakes\FakeResourceData(['resource' => 1, 'exclude' => 1]);
        self::addResource($m, 2, ['template' => 1]);
        self::backfill($m);
        self::assertSame([2], array_map(fn ($r) => $r->get('resource'), $m->activities));
    }

    /** 10 include_excluded frees the opt-out, never the template */
    public function test_include_excluded_frees_the_opt_out_never_the_template(): void
    {
        $m = self::env('-2');
        self::service()->ensureSiteActor();
        self::addResource($m, 1, ['template' => 2]);
        $m->resourceData[1] = new \MatDave\ActivityPub\Tests\Support\Fakes\FakeResourceData(['resource' => 1, 'exclude' => 1]);
        self::addResource($m, 2, ['template' => 1]);
        self::assertSame(1, self::backfill($m, ['include_excluded' => true])['skipped_template']);
    }

    /** 10 include_excluded counts no opt-out skip */
    public function test_include_excluded_counts_no_opt_out_skip(): void
    {
        $m = self::env('-2');
        self::service()->ensureSiteActor();
        self::addResource($m, 1, ['template' => 2]);
        $m->resourceData[1] = new \MatDave\ActivityPub\Tests\Support\Fakes\FakeResourceData(['resource' => 1, 'exclude' => 1]);
        self::addResource($m, 2, ['template' => 1]);
        self::assertSame(0, self::backfill($m, ['include_excluded' => true])['skipped_excluded']);
    }

    /** 10 an unusable setting backfills everything */
    public function test_an_unusable_setting_backfills_everything(): void
    {
        $m = self::env('x');
        self::service()->ensureSiteActor();
        self::addResource($m, 1);
        self::addResource($m, 2);
        self::addResource($m, 3);
        self::assertSame(3, self::backfill($m)['created']);
    }

    /** 10 one warning for the whole run */
    public function test_one_warning_for_the_whole_backfill_run(): void
    {
        $m = self::env('x');
        self::service()->ensureSiteActor();
        self::addResource($m, 1);
        self::addResource($m, 2);
        self::addResource($m, 3);
        self::backfill($m);
        self::assertSame(1, count(self::warns($m)));
    }

    // --- 11. the plugin and the backfill write the same row for an allowed template ---

    /** 11 the plugin wrote a row */
    public function test_the_plugin_wrote_a_row(): void
    {
        $pluginEnv = self::env('1');
        self::service()->ensureSiteActor();
        $pluginEnv->event->name = 'OnDocPublished';
        self::runPlugin($pluginEnv, ['id' => 42, 'docid' => 42, 'resource' => Seeds::resource(['id' => 42, 'template' => 1, 'createdby' => 1])]);
        self::assertSame(1, count($pluginEnv->activities));
    }

    /** 11 the backfill wrote a row */
    public function test_the_backfill_wrote_a_row(): void
    {
        $backfillEnv = self::env('1');
        self::service()->ensureSiteActor();
        self::addResource($backfillEnv, 42, ['template' => 1, 'createdby' => 1]);
        self::backfill($backfillEnv);
        self::assertSame(1, count($backfillEnv->activities));
    }

    /** 11 the rows are identical */
    public function test_the_plugin_and_backfill_rows_are_identical(): void
    {
        $pluginEnv = self::env('1');
        self::service()->ensureSiteActor();
        $pluginEnv->event->name = 'OnDocPublished';
        self::runPlugin($pluginEnv, ['id' => 42, 'docid' => 42, 'resource' => Seeds::resource(['id' => 42, 'template' => 1, 'createdby' => 1])]);

        $backfillEnv = self::env('1');
        self::service()->ensureSiteActor();
        self::addResource($backfillEnv, 42, ['template' => 1, 'createdby' => 1]);
        self::backfill($backfillEnv);

        self::assertSame(self::rowFields($backfillEnv->activities[0]), self::rowFields($pluginEnv->activities[0]));
    }

    // --- 12. the filter over an idempotent re-run --------------------------

    /** 12 the first run creates one row */
    public function test_the_first_run_creates_one_row(): void
    {
        $m = self::env('-2');
        self::service()->ensureSiteActor();
        self::addResource($m, 1, ['template' => 1]);
        self::addResource($m, 2, ['template' => 2]);
        self::assertSame(1, self::backfill($m)['created']);
    }

    /** 12 the re-run skips the existing row */
    public function test_the_re_run_skips_the_existing_row(): void
    {
        $m = self::env('-2');
        self::service()->ensureSiteActor();
        self::addResource($m, 1, ['template' => 1]);
        self::addResource($m, 2, ['template' => 2]);
        self::backfill($m);
        self::assertSame(1, self::backfill($m)['skipped_existing']);
    }

    /** 12 the re-run still counts the filter */
    public function test_the_re_run_still_counts_the_filter(): void
    {
        $m = self::env('-2');
        self::service()->ensureSiteActor();
        self::addResource($m, 1, ['template' => 1]);
        self::addResource($m, 2, ['template' => 2]);
        self::backfill($m);
        self::assertSame(1, self::backfill($m)['skipped_template']);
    }

    /** 12 the re-run reads both resources */
    public function test_the_re_run_reads_both_resources(): void
    {
        $m = self::env('-2');
        self::service()->ensureSiteActor();
        self::addResource($m, 1, ['template' => 1]);
        self::addResource($m, 2, ['template' => 2]);
        self::backfill($m);
        self::assertSame(2, self::backfill($m)['scanned']);
    }

    /** 12 the cursor advances past the filtered resource */
    public function test_the_cursor_advances_past_the_filtered_resource(): void
    {
        $m = self::env('-2');
        self::service()->ensureSiteActor();
        self::addResource($m, 1, ['template' => 1]);
        self::addResource($m, 2, ['template' => 2]);
        self::backfill($m);
        self::assertSame(2, self::backfill($m)['last_id']);
    }
}

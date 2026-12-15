<?php

namespace MatDave\ActivityPub\Tests\Unit\Plugin;

use GuzzleHttp\Psr7\ServerRequest;
use MatDave\ActivityPub\Api\Configuration;
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Outbox;
use MatDave\ActivityPub\Processors\Inbound\GetList as InboundGetList;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Tests\Support\ConditionModx;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActivity;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeResource;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeResourceData;
use MatDave\ActivityPub\Tests\Support\GpmYaml;
use MatDave\ActivityPub\Tests\Support\PluginEvent;
use MatDave\ActivityPub\Tests\Support\SeamDelivery;
use MatDave\ActivityPub\Tests\Support\Seeds;
use MatDave\ActivityPub\Utils\ActivityBuilder;
use MatDave\ActivityPub\Utils\Backfill;
use MODX\Revolution\modSystemEvent;
use PHPUnit\Framework\TestCase;

/** A plain actor row of the outbox env. */
class FakeActorAlias extends \MatDave\ActivityPub\Tests\Support\Fakes\FakeActor
{
}

/**
 * The ActivityPub resource tab of the resource edit form over the
 * ap_resource storage: the OnDocFormPrerender gating matrix (new resource,
 * missing resource, tables not ready, filtered template → no injection; a
 * row-excluded resource keeps its tab, with exclude in the config), the
 * config JSON of the resource's ap_resource row (audience/hashtags decoded
 * from the row, read-only, the missing-row defaults), the save-side
 * persistence of the tab POST (the audience fallback chain post → stored
 * row → public, the sanitized hashtags with the 25×100 caps, the exclude
 * checkbox round trip both ways, the tab asset's placeholder-free hashtags
 * input with the hint as a static desc paragraph — an emptyText placeholder
 * would post as a value through the raw form-DOM serialization, the combos
 * stay hiddenName-backed — one warning per request when the persistence
 * cannot complete, the posted audience still applied to that save's row, a
 * draft persisting without an activity row), the audience addressing matrix
 * of Service::audienceFor()/createActivityRow() (exact to/cc/public per
 * level, invalid level → public, the placeholder branches writing no bogus
 * followers URL on any branch), the backfill keeping the public default,
 * the builder's ap_resource hashtag merge (deduped case-insensitively
 * against the content-parsed tags, byte-identical output on an empty row, a
 * broken tags column never breaks a post, the per-page prime costing one
 * query and a repeat costing none), the Outbox excluding public=0 rows and
 * the _build/gpm.yaml conformance (no TVs, the ResourceData table, the six
 * plugin events, the version matching Service::VERSION).
 *
 * Port of tests/ap_resource_tab_test.php — one test method per old check(),
 * the old label named in a comment on the matching assertion.
 */
final class ResourceTabTest extends TestCase
{
    private const OWNER = 'https://social.mysite.tld/activitypub/users/site-admin';
    private const FOLLOWERS = self::OWNER . '/followers';
    private const PUBLIC_AUDIENCE = 'https://www.w3.org/ns/activitystreams#Public';
    private const SITE = 'https://social.mysite.tld';
    /** The actor id ensureSiteActor() assigns here (the first actor). */
    private const ACTOR_ID = 100;

    private static ConditionModx $modx;
    private static SeamDelivery $delivery;

    /** The modX of the tab harness: client-script registration + controller. */
    private static function newModx(): ConditionModx
    {
        return new class extends ConditionModx {
            /** the regClientStartupScript paths, in call order */
            public array $clientScripts = [];
            /** the regClientStartupHTMLBlock blocks, in call order */
            public array $htmlBlocks = [];
            /** the regClientCSS paths */
            public array $cssBlocks = [];
            public $controller;

            public function __construct(array $config = [])
            {
                parent::__construct($config);
                $this->controller = new class {
                    public array $topics = [];
                    public function addLexiconTopic($topic)
                    {
                        $this->topics[] = $topic;
                        return true;
                    }
                };
            }

            public function regClientStartupScript($script, $startupOffset = false)
            {
                $this->clientScripts[] = $script;
                return $script;
            }

            public function regClientStartupHTMLBlock($html, $startupOffset = false)
            {
                $this->htmlBlocks[] = $html;
                return $html;
            }

            public function regClientCSS($path, $media = '')
            {
                $this->cssBlocks[] = $path;
                return $path;
            }
        };
    }

    private static function env(array $options = []): ConditionModx
    {
        $m = self::newModx();
        $m->config = array_merge([
            'site_url' => self::SITE . '/',
            'activitypub.attribution' => 'site',
            'activitypub.site_user' => 1,
            'activitypub.nodeName' => 'site admin',
            'activitypub.templates' => $options['templates'] ?? '',
            'activitypub.lit' => 1730000000,
            'activitypub.jsUrl' => '/assets/components/activitypub/js/',
            'activitypub.connectorUrl' => self::SITE . '/connectors/index.php',
        ], $options['config'] ?? []);
        if (array_key_exists('pdo_tables', $options)) {
            $m->existingTables = $options['pdo_tables'];
        }
        $m->users[] = ['id' => 1, 'username' => 'admin'];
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

    private static function tabBlock(ConditionModx $m): ?string
    {
        foreach ($m->htmlBlocks as $html) {
            if (str_contains($html, 'modx-resource-tabs')) {
                return $html;
            }
        }
        return null;
    }

    private static function configBlock(ConditionModx $m): ?array
    {
        foreach ($m->htmlBlocks as $html) {
            if (!str_contains($html, 'activitypub.config')) {
                continue;
            }
            if (preg_match('~activitypub\.config = (\{.*?\});~s', $html, $matches)) {
                $decoded = json_decode($matches[1], true);
                return is_array($decoded) ? $decoded : null;
            }
        }
        return null;
    }

    private static function warns(ConditionModx $m): array
    {
        return array_values(array_filter($m->logs, fn ($l) => $l[0] === \MODX\Revolution\modX::LOG_LEVEL_WARN));
    }

    private static function tabJs(): string
    {
        return (string)file_get_contents(dirname(__DIR__, 6) . '/assets/components/activitypub/js/mgr/widgets/resource/tab.js');
    }

    private static function repoRoot(): string
    {
        return dirname(__DIR__, 6);
    }

    // =====================================================================
    // 1. the prerender: the gating matrix
    // =====================================================================

    /** 1 a new resource injects nothing */
    public function test_a_new_resource_injects_nothing(): void
    {
        $m = self::env();
        $m->event->name = 'OnDocFormPrerender';
        self::runPlugin($m, ['mode' => modSystemEvent::MODE_NEW, 'id' => 0, 'resource' => Seeds::resource(['id' => 0])]);
        self::assertSame([[], [], []], [$m->htmlBlocks, $m->clientScripts, $m->cssBlocks]);
    }

    /** 1 a missing resource injects nothing */
    public function test_a_missing_resource_injects_nothing(): void
    {
        $m = self::env();
        $m->event->name = 'OnDocFormPrerender';
        self::runPlugin($m, ['mode' => modSystemEvent::MODE_UPD, 'id' => 42]);
        self::assertSame([[], []], [$m->htmlBlocks, $m->clientScripts]);
    }

    /** 1 an install without tables injects nothing */
    public function test_an_install_without_tables_injects_nothing(): void
    {
        $m = self::env(['pdo_tables' => []]);
        $m->event->name = 'OnDocFormPrerender';
        self::runPlugin($m, ['mode' => modSystemEvent::MODE_UPD, 'id' => 42, 'resource' => Seeds::resource()]);
        self::assertSame([[], []], [$m->htmlBlocks, $m->clientScripts]);
    }

    /** 1 an ap_resource-excluded resource injects the tab */
    public function test_an_excluded_resource_injects_the_tab(): void
    {
        $m = self::env();
        $row = new FakeResourceData(['resource' => 42, 'exclude' => 1]);
        $row->modx = $m;
        $m->resourceData[42] = $row;
        $m->event->name = 'OnDocFormPrerender';
        self::runPlugin($m, ['mode' => modSystemEvent::MODE_UPD, 'id' => 42, 'resource' => Seeds::resource()]);
        self::assertSame(2, count($m->htmlBlocks));
    }

    /** 1 the excluded row config carries exclude */
    public function test_the_excluded_row_config_carries_exclude(): void
    {
        $m = self::env();
        $row = new FakeResourceData(['resource' => 42, 'exclude' => 1]);
        $row->modx = $m;
        $m->resourceData[42] = $row;
        $m->event->name = 'OnDocFormPrerender';
        self::runPlugin($m, ['mode' => modSystemEvent::MODE_UPD, 'id' => 42, 'resource' => Seeds::resource()]);
        self::assertTrue(self::configBlock($m)['resource']['exclude'] ?? null);
    }

    /** 1 a filtered template injects nothing */
    public function test_a_filtered_template_injects_nothing(): void
    {
        $m = self::env(['templates' => '1']);
        $m->event->name = 'OnDocFormPrerender';
        self::runPlugin($m, ['mode' => modSystemEvent::MODE_UPD, 'id' => 42, 'resource' => Seeds::resource(['template' => 2])]);
        self::assertSame([[], []], [$m->htmlBlocks, $m->clientScripts]);
    }

    /** 1 an allowed resource injects two blocks */
    public function test_an_allowed_resource_injects_two_blocks(): void
    {
        $m = self::env();
        $m->event->name = 'OnDocFormPrerender';
        self::runPlugin($m, ['mode' => 'not-new', 'id' => 42, 'resource' => Seeds::resource()]);
        self::assertSame(2, count($m->htmlBlocks));
    }

    /** 1 two scripts registered with the lit buster */
    public function test_two_scripts_registered_with_the_lit_buster(): void
    {
        $m = self::env();
        $m->event->name = 'OnDocFormPrerender';
        self::runPlugin($m, ['mode' => 'not-new', 'id' => 42, 'resource' => Seeds::resource()]);
        self::assertSame([
            '/assets/components/activitypub/js/mgr/activitypub.js?lit=1730000000',
            '/assets/components/activitypub/js/mgr/widgets/resource/tab.js?lit=1730000000',
        ], $m->clientScripts);
    }

    /** 1 no CSS is registered */
    public function test_no_css_is_registered(): void
    {
        $m = self::env();
        $m->event->name = 'OnDocFormPrerender';
        self::runPlugin($m, ['mode' => 'not-new', 'id' => 42, 'resource' => Seeds::resource()]);
        self::assertSame([], $m->cssBlocks);
    }

    /** 1 the lexicon topic loads */
    public function test_the_lexicon_topic_loads(): void
    {
        $m = self::env();
        $m->event->name = 'OnDocFormPrerender';
        self::runPlugin($m, ['mode' => 'not-new', 'id' => 42, 'resource' => Seeds::resource()]);
        self::assertSame(['activitypub:default'], $m->controller->topics);
    }

    /** 1 an error is never logged */
    public function test_an_error_is_never_logged(): void
    {
        $m = self::env();
        $m->event->name = 'OnDocFormPrerender';
        self::runPlugin($m, ['mode' => 'not-new', 'id' => 42, 'resource' => Seeds::resource()]);
        self::assertSame(0, count($m->logs));
    }

    // =====================================================================
    // 2. the prerender: the config blob and the tab skeleton
    // =====================================================================

    private static function prerenderWithRow(array $row): ConditionModx
    {
        $m = self::env();
        $rowObj = new FakeResourceData($row);
        $rowObj->modx = $m;
        $m->resourceData[(int)$rowObj->get('resource')] = $rowObj;
        $m->event->name = 'OnDocFormPrerender';
        self::runPlugin($m, ['mode' => modSystemEvent::MODE_UPD, 'id' => 42, 'resource' => Seeds::resource()]);
        return $m;
    }

    /** 2 the config carries the resource */
    public function test_the_config_carries_the_resource(): void
    {
        $m = self::prerenderWithRow(['resource' => 42, 'audience' => 'followers', 'hashtags' => json_encode(['modx', 'web'])]);
        self::assertSame(['id' => 42, 'audience' => 'followers', 'hashtags' => 'modx, web', 'exclude' => false], self::configBlock($m)['resource'] ?? null);
    }

    /** 2 the config carries the connector */
    public function test_the_config_carries_the_connector(): void
    {
        $m = self::prerenderWithRow(['resource' => 42]);
        self::assertSame(self::SITE . '/connectors/index.php', self::configBlock($m)['connectorUrl'] ?? null);
    }

    /** 2 the config carries the actions */
    public function test_the_config_carries_the_actions(): void
    {
        $m = self::prerenderWithRow(['resource' => 42]);
        self::assertSame(['inbound' => 'MatDave\\ActivityPub\\Processors\\Inbound\\GetList'], self::configBlock($m)['actions'] ?? null);
    }

    /** 2 a missing row reads the public default */
    public function test_a_missing_row_reads_the_public_default(): void
    {
        $m = self::env();
        $m->event->name = 'OnDocFormPrerender';
        self::runPlugin($m, ['mode' => modSystemEvent::MODE_UPD, 'id' => 42, 'resource' => Seeds::resource()]);
        self::assertSame('public', self::configBlock($m)['resource']['audience']);
    }

    /** 2 a missing row reads empty hashtags */
    public function test_a_missing_row_reads_empty_hashtags(): void
    {
        $m = self::env();
        $m->event->name = 'OnDocFormPrerender';
        self::runPlugin($m, ['mode' => modSystemEvent::MODE_UPD, 'id' => 42, 'resource' => Seeds::resource()]);
        self::assertSame('', self::configBlock($m)['resource']['hashtags']);
    }

    /** 2 a missing row reads not-excluded */
    public function test_a_missing_row_reads_not_excluded(): void
    {
        $m = self::env();
        $m->event->name = 'OnDocFormPrerender';
        self::runPlugin($m, ['mode' => modSystemEvent::MODE_UPD, 'id' => 42, 'resource' => Seeds::resource()]);
        self::assertFalse(self::configBlock($m)['resource']['exclude']);
    }

    /** 2 the prerender writes no row */
    public function test_the_prerender_writes_no_row(): void
    {
        $m = self::env();
        $m->event->name = 'OnDocFormPrerender';
        self::runPlugin($m, ['mode' => modSystemEvent::MODE_UPD, 'id' => 42, 'resource' => Seeds::resource()]);
        self::assertSame(0, count($m->resourceData));
    }

    /** 2 the excluded row shows in the config */
    public function test_the_excluded_row_shows_in_the_config(): void
    {
        $m = self::prerenderWithRow(['resource' => 42, 'exclude' => 1]);
        self::assertTrue(self::configBlock($m)['resource']['exclude']);
    }

    /** 2 the tab block exists */
    public function test_the_tab_block_exists(): void
    {
        $m = self::prerenderWithRow(['resource' => 42, 'exclude' => 1]);
        self::assertTrue(is_string(self::tabBlock($m)));
    }

    /** 2 the tab targets the resource tabs */
    public function test_the_tab_targets_the_resource_tabs(): void
    {
        $m = self::prerenderWithRow(['resource' => 42, 'exclude' => 1]);
        $tab = self::tabBlock($m);
        self::assertTrue($tab !== null && str_contains($tab, 'Ext.getCmp("modx-resource-tabs")'));
    }

    /** 2 the tab carries the lexicon title */
    public function test_the_tab_carries_the_lexicon_title(): void
    {
        $m = self::prerenderWithRow(['resource' => 42, 'exclude' => 1]);
        $tab = self::tabBlock($m);
        self::assertTrue($tab !== null && str_contains($tab, '_("activitypub")'));
    }

    /** 2 the tab carries the tab widget */
    public function test_the_tab_carries_the_tab_widget(): void
    {
        $m = self::prerenderWithRow(['resource' => 42, 'exclude' => 1]);
        $tab = self::tabBlock($m);
        self::assertTrue($tab !== null && str_contains($tab, 'xtype: "activitypub-resource-tab"'));
    }

    /** 2 the tab wires the resource of the config */
    public function test_the_tab_wires_the_resource_of_the_config(): void
    {
        $m = self::prerenderWithRow(['resource' => 42, 'exclude' => 1]);
        $tab = self::tabBlock($m);
        self::assertTrue($tab !== null && str_contains($tab, 'activitypub.config.resource.id'));
    }

    /** 2 the tab wires the audience of the config */
    public function test_the_tab_wires_the_audience_of_the_config(): void
    {
        $m = self::prerenderWithRow(['resource' => 42, 'exclude' => 1]);
        $tab = self::tabBlock($m);
        self::assertTrue($tab !== null && str_contains($tab, 'activitypub.config.resource.audience'));
    }

    /** 2 the tab wires the hashtags of the config */
    public function test_the_tab_wires_the_hashtags_of_the_config(): void
    {
        $m = self::prerenderWithRow(['resource' => 42, 'exclude' => 1]);
        $tab = self::tabBlock($m);
        self::assertTrue($tab !== null && str_contains($tab, 'activitypub.config.resource.hashtags'));
    }

    /** 2 the tab wires the exclude of the config */
    public function test_the_tab_wires_the_exclude_of_the_config(): void
    {
        $m = self::prerenderWithRow(['resource' => 42, 'exclude' => 1]);
        $tab = self::tabBlock($m);
        self::assertTrue($tab !== null && str_contains($tab, 'activitypub.config.resource.exclude'));
    }

    /** 2 the tab carries the description key */
    public function test_the_tab_carries_the_description_key(): void
    {
        $m = self::prerenderWithRow(['resource' => 42, 'exclude' => 1]);
        $tab = self::tabBlock($m);
        self::assertTrue($tab !== null && str_contains($tab, 'activitypub.resource.tab_desc'));
    }

    /** 2 the config block precedes the tab block */
    public function test_the_config_block_precedes_the_tab_block(): void
    {
        $m = self::prerenderWithRow(['resource' => 42, 'exclude' => 1]);
        self::assertSame([true, true], [
            (bool)str_contains($m->htmlBlocks[0] ?? '', 'activitypub.config'),
            (bool)str_contains($m->htmlBlocks[1] ?? '', 'modx-resource-tabs'),
        ]);
    }

    /** 2 the tab asset defines the resource activity grid */
    public function test_the_tab_asset_defines_the_resource_activity_grid(): void
    {
        self::assertStringContainsString('activitypub-grid-resource-activity', self::tabJs());
    }

    /** 2 the tab asset calls Inbound GetList */
    public function test_the_tab_asset_calls_inbound_getlist(): void
    {
        self::assertStringContainsString('MatDave\\\\ActivityPub\\\\Processors\\\\Inbound\\\\GetList', self::tabJs());
    }

    /** 2 the tab asset registers the type filter combo */
    public function test_the_tab_asset_registers_the_type_filter_combo(): void
    {
        self::assertStringContainsString('activitypub-combo-resource-activity-type', self::tabJs());
    }

    /** 2 the tab asset handles no_activity emptyText */
    public function test_the_tab_asset_handles_no_activity_empty_text(): void
    {
        self::assertStringContainsString('activitypub.resource.no_activity', self::tabJs());
    }

    /** 2 the tab asset submits the exclude in a hidden input */
    public function test_the_tab_asset_submits_the_exclude_in_a_hidden_input(): void
    {
        self::assertStringContainsString("name: 'activitypub_exclude'", self::tabJs());
    }

    /** 2 the tab asset shows the excluded banner */
    public function test_the_tab_asset_shows_the_excluded_banner(): void
    {
        self::assertStringContainsString('activitypub.resource.excluded', self::tabJs());
    }

    /** 2 the hashtags field keeps its name and carries no emptyText config */
    public function test_the_hashtags_field_keeps_its_name_and_carries_no_empty_text(): void
    {
        $tabJs = self::tabJs();
        $hashtagsFieldStart = strpos($tabJs, 'activitypub.field.Hashtags = function');
        $hashtagsFieldEnd = strpos($tabJs, "Ext.reg('activitypub-field-hashtags'");
        $hashtagsField = $hashtagsFieldStart !== false && $hashtagsFieldEnd !== false
            ? substr($tabJs, $hashtagsFieldStart, $hashtagsFieldEnd - $hashtagsFieldStart) : '';
        self::assertSame([true, false], [
            str_contains($hashtagsField, "name: 'activitypub_hashtags'"),
            str_contains($hashtagsField, 'emptyText'),
        ]);
    }

    /** 2 the hashtags hint is a static desc paragraph above the field */
    public function test_the_hashtags_hint_is_a_static_desc_paragraph_above_the_field(): void
    {
        $tabJs = self::tabJs();
        $hashtagsDesc = "html: '<p>' + _('activitypub.resource.hashtags_desc') + '</p>'";
        $hashtagsDescPos = strpos($tabJs, $hashtagsDesc);
        self::assertSame([true, true], [
            $hashtagsDescPos !== false,
            $hashtagsDescPos !== false && $hashtagsDescPos < (int)strpos($tabJs, "xtype: 'activitypub-field-hashtags'"),
        ]);
    }

    /** 2 the combo emptyTexts stay behind hiddenName inputs that carry the value */
    public function test_the_combo_empty_texts_stay_behind_hidden_name_inputs(): void
    {
        $tabJs = self::tabJs();
        self::assertSame([true, true], [
            str_contains($tabJs, "hiddenName: 'activitypub_audience'"),
            str_contains($tabJs, "hiddenName: 'activitypub_type_filter'"),
        ]);
    }

    /** 2 Inbound GetList dynamicFilter supports resource */
    public function test_inbound_getlist_dynamic_filter_supports_resource(): void
    {
        $inboundGetList = new InboundGetList(self::$modx);
        self::assertSame('resource', $inboundGetList->dynamicFilter['resource'] ?? null);
    }

    // =====================================================================
    // 3. the save side: the audience resolution and persistence
    // =====================================================================

    /** 3 the ap_resource row keeps the posted level */
    public function test_the_ap_resource_row_keeps_the_posted_level(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $m->event->name = 'OnDocFormSave';
        self::runPlugin($m, ['mode' => modSystemEvent::MODE_UPD, 'id' => 42, 'resource' => Seeds::resource()], [
            'activitypub_audience' => 'followers',
            'activitypub_hashtags' => '#ModX, webdev, #modx, , sp ace, #' . str_repeat('x', 150),
        ]);
        self::assertSame('followers', $m->resourceData[42]->get('audience'));
    }

    /** 3 the ap_resource row keeps the sanitized list */
    public function test_the_ap_resource_row_keeps_the_sanitized_list(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $m->event->name = 'OnDocFormSave';
        self::runPlugin($m, ['mode' => modSystemEvent::MODE_UPD, 'id' => 42, 'resource' => Seeds::resource()], [
            'activitypub_audience' => 'followers',
            'activitypub_hashtags' => '#ModX, webdev, #modx, , sp ace, #' . str_repeat('x', 150),
        ]);
        self::assertSame(['ModX', 'webdev', str_repeat('x', 100)], json_decode((string)$m->resourceData[42]->get('hashtags'), true));
    }

    /** 3 the row is a Create */
    public function test_the_save_side_row_is_a_create(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $m->event->name = 'OnDocFormSave';
        self::runPlugin($m, ['mode' => modSystemEvent::MODE_UPD, 'id' => 42, 'resource' => Seeds::resource()], [
            'activitypub_audience' => 'followers',
            'activitypub_hashtags' => '#ModX, webdev, #modx, , sp ace, #' . str_repeat('x', 150),
        ]);
        self::assertSame('Create', $m->activities[0]->get('action'));
    }

    /** 3 the row is addressed followers */
    public function test_the_row_is_addressed_followers(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $m->event->name = 'OnDocFormSave';
        self::runPlugin($m, ['mode' => modSystemEvent::MODE_UPD, 'id' => 42, 'resource' => Seeds::resource()], [
            'activitypub_audience' => 'followers',
            'activitypub_hashtags' => '#ModX, webdev, #modx, , sp ace, #' . str_repeat('x', 150),
        ]);
        self::assertSame([
            'action' => 'Create', 'type' => 'Note', 'resource' => 42, 'actor' => self::ACTOR_ID,
            'sensitive' => 0, 'public' => 0, 'to' => [self::FOLLOWERS], 'cc' => [],
        ], self::rowFields($m->activities[0]));
    }

    /** 3 the row is delivered */
    public function test_the_save_side_row_is_delivered(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $m->event->name = 'OnDocFormSave';
        self::runPlugin($m, ['mode' => modSystemEvent::MODE_UPD, 'id' => 42, 'resource' => Seeds::resource()], [
            'activitypub_audience' => 'followers',
            'activitypub_hashtags' => '#ModX, webdev, #modx, , sp ace, #' . str_repeat('x', 150),
        ]);
        self::assertSame(1, count(self::$delivery->deliveries));
    }

    /** 3 an invalid post keeps the stored level */
    public function test_an_invalid_post_keeps_the_stored_level(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $row = new FakeResourceData(['resource' => 42, 'audience' => 'unlisted']);
        $row->modx = $m;
        $m->resourceData[42] = $row;
        $m->event->name = 'OnDocFormSave';
        self::runPlugin($m, ['mode' => modSystemEvent::MODE_UPD, 'id' => 42, 'resource' => Seeds::resource()], [
            'activitypub_audience' => 'everyone',
            'activitypub_hashtags' => 'web',
        ]);
        self::assertSame('unlisted', $m->resourceData[42]->get('audience'));
    }

    /** 3 the row follows the stored level */
    public function test_the_row_follows_the_stored_level(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $row = new FakeResourceData(['resource' => 42, 'audience' => 'unlisted']);
        $row->modx = $m;
        $m->resourceData[42] = $row;
        $m->event->name = 'OnDocFormSave';
        self::runPlugin($m, ['mode' => modSystemEvent::MODE_UPD, 'id' => 42, 'resource' => Seeds::resource()], [
            'activitypub_audience' => 'everyone',
            'activitypub_hashtags' => 'web',
        ]);
        self::assertSame(1, $m->activities[0]->get('public'));
    }

    /** 3 the unlisted cc is the Public audience */
    public function test_the_unlisted_cc_is_the_public_audience(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $row = new FakeResourceData(['resource' => 42, 'audience' => 'unlisted']);
        $row->modx = $m;
        $m->resourceData[42] = $row;
        $m->event->name = 'OnDocFormSave';
        self::runPlugin($m, ['mode' => modSystemEvent::MODE_UPD, 'id' => 42, 'resource' => Seeds::resource()], [
            'activitypub_audience' => 'everyone',
            'activitypub_hashtags' => 'web',
        ]);
        self::assertSame([self::PUBLIC_AUDIENCE], json_decode((string)$m->activities[0]->get('cc'), true));
    }

    /** 3 the unlisted to is the followers */
    public function test_the_unlisted_to_is_the_followers(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $row = new FakeResourceData(['resource' => 42, 'audience' => 'unlisted']);
        $row->modx = $m;
        $m->resourceData[42] = $row;
        $m->event->name = 'OnDocFormSave';
        self::runPlugin($m, ['mode' => modSystemEvent::MODE_UPD, 'id' => 42, 'resource' => Seeds::resource()], [
            'activitypub_audience' => 'everyone',
            'activitypub_hashtags' => 'web',
        ]);
        self::assertSame([self::FOLLOWERS], json_decode((string)$m->activities[0]->get('to'), true));
    }

    /** 3 a missing row addresses public */
    public function test_a_missing_row_addresses_public(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $m->event->name = 'OnDocPublished';
        self::runPlugin($m, ['id' => 42, 'resource' => Seeds::resource()]);
        self::assertSame(1, self::rowFields($m->activities[0])['public']);
    }

    /** 3 a missing row keeps the default to */
    public function test_a_missing_row_keeps_the_default_to(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $m->event->name = 'OnDocPublished';
        self::runPlugin($m, ['id' => 42, 'resource' => Seeds::resource()]);
        self::assertSame([self::PUBLIC_AUDIENCE], json_decode((string)$m->activities[0]->get('to'), true));
    }

    /** 3 a default resource needs no row */
    public function test_a_default_resource_needs_no_row(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $m->event->name = 'OnDocPublished';
        self::runPlugin($m, ['id' => 42, 'resource' => Seeds::resource()]);
        self::assertSame(0, count($m->resourceData));
    }

    // =====================================================================
    // 3b. the save side: the exclude checkbox round-trip
    // =====================================================================

    /** 3b the checked box persists the exclusion */
    public function test_the_checked_box_persists_the_exclusion(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $m->event->name = 'OnDocFormSave';
        self::runPlugin($m, ['mode' => modSystemEvent::MODE_UPD, 'id' => 42, 'resource' => Seeds::resource()], [
            'activitypub_audience' => 'public',
            'activitypub_hashtags' => 'web',
            'activitypub_exclude' => '1',
        ]);
        self::assertSame(1, (int)$m->resourceData[42]->get('exclude'));
    }

    /** 3b the excluded save federates nothing */
    public function test_the_excluded_save_federates_nothing(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $m->event->name = 'OnDocFormSave';
        self::runPlugin($m, ['mode' => modSystemEvent::MODE_UPD, 'id' => 42, 'resource' => Seeds::resource()], [
            'activitypub_audience' => 'public',
            'activitypub_hashtags' => 'web',
            'activitypub_exclude' => '1',
        ]);
        self::assertSame(0, count($m->activities));
    }

    /** 3b the unchecked box clears the exclusion */
    public function test_the_unchecked_box_clears_the_exclusion(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $m->event->name = 'OnDocFormSave';
        self::runPlugin($m, ['mode' => modSystemEvent::MODE_UPD, 'id' => 42, 'resource' => Seeds::resource()], [
            'activitypub_audience' => 'public',
            'activitypub_hashtags' => 'web',
            'activitypub_exclude' => '1',
        ]);
        self::runPlugin($m, ['mode' => modSystemEvent::MODE_UPD, 'id' => 42, 'resource' => Seeds::resource()], [
            'activitypub_audience' => 'public',
            'activitypub_hashtags' => 'web',
            'activitypub_exclude' => '0',
        ]);
        self::assertSame(0, (int)$m->resourceData[42]->get('exclude'));
    }

    /** 3b the re-included save federates */
    public function test_the_re_included_save_federates(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $m->event->name = 'OnDocFormSave';
        self::runPlugin($m, ['mode' => modSystemEvent::MODE_UPD, 'id' => 42, 'resource' => Seeds::resource()], [
            'activitypub_audience' => 'public',
            'activitypub_hashtags' => 'web',
            'activitypub_exclude' => '1',
        ]);
        self::runPlugin($m, ['mode' => modSystemEvent::MODE_UPD, 'id' => 42, 'resource' => Seeds::resource()], [
            'activitypub_audience' => 'public',
            'activitypub_hashtags' => 'web',
            'activitypub_exclude' => '0',
        ]);
        self::assertSame(1, count($m->activities));
    }

    /** 3b the re-included row is a Create */
    public function test_the_re_included_row_is_a_create(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $m->event->name = 'OnDocFormSave';
        self::runPlugin($m, ['mode' => modSystemEvent::MODE_UPD, 'id' => 42, 'resource' => Seeds::resource()], [
            'activitypub_audience' => 'public',
            'activitypub_hashtags' => 'web',
            'activitypub_exclude' => '1',
        ]);
        self::runPlugin($m, ['mode' => modSystemEvent::MODE_UPD, 'id' => 42, 'resource' => Seeds::resource()], [
            'activitypub_audience' => 'public',
            'activitypub_hashtags' => 'web',
            'activitypub_exclude' => '0',
        ]);
        self::assertSame('Create', $m->activities[0]->get('action'));
    }

    // =====================================================================
    // 4. the save side: the missing table, the drafts and the opt-out
    // =====================================================================

    /** 4 the missing table still saves the resource */
    public function test_the_missing_table_still_saves_the_resource(): void
    {
        $m = self::env(['pdo_tables' => ['modx_ap_actor', 'modx_ap_activity', 'modx_ap_follower']]);
        self::service()->ensureSiteActor();
        $m->event->name = 'OnDocFormSave';
        self::runPlugin($m, ['mode' => modSystemEvent::MODE_UPD, 'id' => 42, 'resource' => Seeds::resource()], [
            'activitypub_audience' => 'followers',
            'activitypub_hashtags' => 'web',
        ]);
        self::assertSame(1, count($m->activities));
    }

    /** 4 the row keeps the posted audience */
    public function test_the_missing_table_row_keeps_the_posted_audience(): void
    {
        $m = self::env(['pdo_tables' => ['modx_ap_actor', 'modx_ap_activity', 'modx_ap_follower']]);
        self::service()->ensureSiteActor();
        $m->event->name = 'OnDocFormSave';
        self::runPlugin($m, ['mode' => modSystemEvent::MODE_UPD, 'id' => 42, 'resource' => Seeds::resource()], [
            'activitypub_audience' => 'followers',
            'activitypub_hashtags' => 'web',
        ]);
        self::assertSame(0, $m->activities[0]->get('public'));
    }

    /** 4 exactly one warning */
    public function test_the_missing_table_exactly_one_warning(): void
    {
        $m = self::env(['pdo_tables' => ['modx_ap_actor', 'modx_ap_activity', 'modx_ap_follower']]);
        self::service()->ensureSiteActor();
        $m->event->name = 'OnDocFormSave';
        self::runPlugin($m, ['mode' => modSystemEvent::MODE_UPD, 'id' => 42, 'resource' => Seeds::resource()], [
            'activitypub_audience' => 'followers',
            'activitypub_hashtags' => 'web',
        ]);
        self::assertSame(1, count(array_filter(self::warns($m), fn ($l) => str_contains($l[1], 'could not be saved'))));
    }

    /** 4 the warn is once per request */
    public function test_the_warn_is_once_per_request(): void
    {
        $m = self::env(['pdo_tables' => ['modx_ap_actor', 'modx_ap_activity', 'modx_ap_follower']]);
        self::service()->ensureSiteActor();
        $m->event->name = 'OnDocFormSave';
        self::runPlugin($m, ['mode' => modSystemEvent::MODE_UPD, 'id' => 42, 'resource' => Seeds::resource()], [
            'activitypub_audience' => 'followers',
            'activitypub_hashtags' => 'web',
        ]);
        $m->event->name = 'OnDocPublished';
        self::runPlugin($m, ['id' => 42, 'resource' => Seeds::resource()], [
            'activitypub_audience' => 'followers',
            'activitypub_hashtags' => 'web',
        ]);
        self::assertSame(1, count(array_filter(self::warns($m), fn ($l) => str_contains($l[1], 'could not be saved'))));
    }

    /** 4 a failing row save still saves */
    public function test_a_failing_row_save_still_saves(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $m->event->name = 'OnDocFormSave';
        self::runPlugin($m, ['mode' => modSystemEvent::MODE_UPD, 'id' => 42, 'resource' => Seeds::resource()], [
            'activitypub_audience' => 'public',
            'activitypub_hashtags' => 'web',
        ]);
        $failingRow = $m->resourceData[42];
        $failingRow->saveFailsWhen = fn () => true;
        self::runPlugin($m, ['mode' => modSystemEvent::MODE_UPD, 'id' => 42, 'resource' => Seeds::resource()], [
            'activitypub_audience' => 'followers',
            'activitypub_hashtags' => 'web2',
        ]);
        self::assertSame(2, count($m->activities));
    }

    /** 4 the failing row save follows the posted audience */
    public function test_the_failing_row_save_follows_the_posted_audience(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $m->event->name = 'OnDocFormSave';
        self::runPlugin($m, ['mode' => modSystemEvent::MODE_UPD, 'id' => 42, 'resource' => Seeds::resource()], [
            'activitypub_audience' => 'public',
            'activitypub_hashtags' => 'web',
        ]);
        $failingRow = $m->resourceData[42];
        $failingRow->saveFailsWhen = fn () => true;
        self::runPlugin($m, ['mode' => modSystemEvent::MODE_UPD, 'id' => 42, 'resource' => Seeds::resource()], [
            'activitypub_audience' => 'followers',
            'activitypub_hashtags' => 'web2',
        ]);
        self::assertSame(0, $m->activities[1]->get('public'));
    }

    /** 4 the failing row save warns */
    public function test_the_failing_row_save_warns(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $m->event->name = 'OnDocFormSave';
        self::runPlugin($m, ['mode' => modSystemEvent::MODE_UPD, 'id' => 42, 'resource' => Seeds::resource()], [
            'activitypub_audience' => 'public',
            'activitypub_hashtags' => 'web',
        ]);
        $failingRow = $m->resourceData[42];
        $failingRow->saveFailsWhen = fn () => true;
        self::runPlugin($m, ['mode' => modSystemEvent::MODE_UPD, 'id' => 42, 'resource' => Seeds::resource()], [
            'activitypub_audience' => 'followers',
            'activitypub_hashtags' => 'web2',
        ]);
        self::assertSame(1, count(array_filter(self::warns($m), fn ($l) => str_contains($l[1], 'could not be saved'))));
    }

    /** 4 a draft persists the audience in ap_resource */
    public function test_a_draft_persists_the_audience_in_ap_resource(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $m->event->name = 'OnDocFormSave';
        self::runPlugin($m, ['mode' => modSystemEvent::MODE_UPD, 'id' => 42, 'resource' => Seeds::resource(['published' => 0])], [
            'activitypub_audience' => 'unlisted',
            'activitypub_hashtags' => 'web',
        ]);
        self::assertSame('unlisted', $m->resourceData[42]->get('audience'));
    }

    /** 4 a draft persists the hashtags in ap_resource */
    public function test_a_draft_persists_the_hashtags_in_ap_resource(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $m->event->name = 'OnDocFormSave';
        self::runPlugin($m, ['mode' => modSystemEvent::MODE_UPD, 'id' => 42, 'resource' => Seeds::resource(['published' => 0])], [
            'activitypub_audience' => 'unlisted',
            'activitypub_hashtags' => 'web',
        ]);
        self::assertSame(['web'], json_decode((string)$m->resourceData[42]->get('hashtags'), true));
    }

    /** 4 a draft records no activity row */
    public function test_a_draft_records_no_activity_row(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $m->event->name = 'OnDocFormSave';
        self::runPlugin($m, ['mode' => modSystemEvent::MODE_UPD, 'id' => 42, 'resource' => Seeds::resource(['published' => 0])], [
            'activitypub_audience' => 'unlisted',
            'activitypub_hashtags' => 'web',
        ]);
        self::assertSame(0, count($m->activities));
    }

    /** 4 an excluded resource persists the tab */
    public function test_an_excluded_resource_persists_the_tab(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $row = new FakeResourceData(['resource' => 42, 'exclude' => 1]);
        $row->modx = $m;
        $m->resourceData[42] = $row;
        $m->event->name = 'OnDocFormSave';
        self::runPlugin($m, ['mode' => modSystemEvent::MODE_UPD, 'id' => 42, 'resource' => Seeds::resource()], [
            'activitypub_audience' => 'unlisted',
            'activitypub_hashtags' => 'web',
        ]);
        self::assertSame(1, count($m->resourceData));
    }

    /** 4 an excluded resource records no activity row */
    public function test_an_excluded_resource_records_no_activity_row(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $row = new FakeResourceData(['resource' => 42, 'exclude' => 1]);
        $row->modx = $m;
        $m->resourceData[42] = $row;
        $m->event->name = 'OnDocFormSave';
        self::runPlugin($m, ['mode' => modSystemEvent::MODE_UPD, 'id' => 42, 'resource' => Seeds::resource()], [
            'activitypub_audience' => 'unlisted',
            'activitypub_hashtags' => 'web',
        ]);
        self::assertSame(0, count($m->activities));
    }

    /** 4 the persisted audience of the excluded resource */
    public function test_the_persisted_audience_of_the_excluded_resource(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $row = new FakeResourceData(['resource' => 42, 'exclude' => 1]);
        $row->modx = $m;
        $m->resourceData[42] = $row;
        $m->event->name = 'OnDocFormSave';
        self::runPlugin($m, ['mode' => modSystemEvent::MODE_UPD, 'id' => 42, 'resource' => Seeds::resource()], [
            'activitypub_audience' => 'unlisted',
            'activitypub_hashtags' => 'web',
        ]);
        self::assertSame('unlisted', $m->resourceData[42]->get('audience'));
    }

    // =====================================================================
    // 5. the addressing: audienceFor
    // =====================================================================

    /** 5 public to */
    public function test_public_to(): void
    {
        self::env();
        $svc = self::service();
        self::assertSame([self::PUBLIC_AUDIENCE], $svc->audienceFor('public', self::OWNER)['to']);
    }

    /** 5 public cc */
    public function test_public_cc(): void
    {
        self::env();
        $svc = self::service();
        self::assertSame([self::FOLLOWERS], $svc->audienceFor('public', self::OWNER)['cc']);
    }

    /** 5 public flag */
    public function test_public_flag(): void
    {
        self::env();
        $svc = self::service();
        self::assertSame(1, $svc->audienceFor('public', self::OWNER)['public']);
    }

    /** 5 unlisted to */
    public function test_unlisted_to(): void
    {
        self::env();
        $svc = self::service();
        self::assertSame([self::FOLLOWERS], $svc->audienceFor('unlisted', self::OWNER)['to']);
    }

    /** 5 unlisted cc */
    public function test_unlisted_cc(): void
    {
        self::env();
        $svc = self::service();
        self::assertSame([self::PUBLIC_AUDIENCE], $svc->audienceFor('unlisted', self::OWNER)['cc']);
    }

    /** 5 unlisted flag */
    public function test_unlisted_flag(): void
    {
        self::env();
        $svc = self::service();
        self::assertSame(1, $svc->audienceFor('unlisted', self::OWNER)['public']);
    }

    /** 5 followers to */
    public function test_followers_to(): void
    {
        self::env();
        $svc = self::service();
        self::assertSame([self::FOLLOWERS], $svc->audienceFor('followers', self::OWNER)['to']);
    }

    /** 5 followers cc */
    public function test_followers_cc(): void
    {
        self::env();
        $svc = self::service();
        self::assertSame([], $svc->audienceFor('followers', self::OWNER)['cc']);
    }

    /** 5 followers flag */
    public function test_followers_flag(): void
    {
        self::env();
        $svc = self::service();
        self::assertSame(0, $svc->audienceFor('followers', self::OWNER)['public']);
    }

    /** 5 an invalid level falls back to public */
    public function test_an_invalid_level_falls_back_to_public(): void
    {
        self::env();
        $svc = self::service();
        self::assertSame(
            ['to' => [self::PUBLIC_AUDIENCE], 'cc' => [self::FOLLOWERS], 'public' => 1],
            $svc->audienceFor('bogus', self::OWNER),
        );
    }

    /** 5 the placeholder public cc is empty */
    public function test_the_placeholder_public_cc_is_empty(): void
    {
        $m = self::env(['config' => ['site_url' => 'http://localhost/']]);
        $svc = $m->services->get('activitypub');
        self::assertSame([], $svc->audienceFor('public', self::OWNER)['cc']);
    }

    /** 5 the placeholder public to is Public */
    public function test_the_placeholder_public_to_is_public(): void
    {
        $m = self::env(['config' => ['site_url' => 'http://localhost/']]);
        $svc = $m->services->get('activitypub');
        self::assertSame([self::PUBLIC_AUDIENCE], $svc->audienceFor('public', self::OWNER)['to']);
    }

    /** 5 the placeholder unlisted to is empty */
    public function test_the_placeholder_unlisted_to_is_empty(): void
    {
        $m = self::env(['config' => ['site_url' => 'http://localhost/']]);
        $svc = $m->services->get('activitypub');
        self::assertSame([], $svc->audienceFor('unlisted', self::OWNER)['to']);
    }

    /** 5 the placeholder unlisted cc is Public */
    public function test_the_placeholder_unlisted_cc_is_public(): void
    {
        $m = self::env(['config' => ['site_url' => 'http://localhost/']]);
        $svc = $m->services->get('activitypub');
        self::assertSame([self::PUBLIC_AUDIENCE], $svc->audienceFor('unlisted', self::OWNER)['cc']);
    }

    /** 5 the placeholder followers to is empty */
    public function test_the_placeholder_followers_to_is_empty(): void
    {
        $m = self::env(['config' => ['site_url' => 'http://localhost/']]);
        $svc = $m->services->get('activitypub');
        self::assertSame([], $svc->audienceFor('followers', self::OWNER)['to']);
    }

    /** 5 the placeholder followers cc is empty */
    public function test_the_placeholder_followers_cc_is_empty(): void
    {
        $m = self::env(['config' => ['site_url' => 'http://localhost/']]);
        $svc = $m->services->get('activitypub');
        self::assertSame([], $svc->audienceFor('followers', self::OWNER)['cc']);
    }

    /** 5 the placeholder followers flag is 0 */
    public function test_the_placeholder_followers_flag_is_0(): void
    {
        $m = self::env(['config' => ['site_url' => 'http://localhost/']]);
        $svc = $m->services->get('activitypub');
        self::assertSame(0, $svc->audienceFor('followers', self::OWNER)['public']);
    }

    /** 5 exactly one placeholder warning */
    public function test_exactly_one_placeholder_warning(): void
    {
        $m = self::env(['config' => ['site_url' => 'http://localhost/']]);
        $svc = $m->services->get('activitypub');
        $svc->audienceFor('public', self::OWNER);
        self::assertSame(1, count(array_filter(self::warns($m), fn ($l) => str_contains($l[1], 'placeholder'))));
    }

    // =====================================================================
    // 6. the addressing: createActivityRow
    // =====================================================================

    private static function rowEnv(): ConditionModx
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        return $m;
    }

    /** 6 the followers row is public 0 */
    public function test_the_followers_row_is_public_0(): void
    {
        $m = self::rowEnv();
        $actor = $m->actors[0];
        $row = self::service()->createActivityRow(42, $actor, ActivityBuilder::ACTION_CREATE, ActivityBuilder::OBJECT_TYPE, 'followers');
        self::assertSame(0, $row->get('public'));
    }

    /** 6 the followers row to */
    public function test_the_followers_row_to(): void
    {
        $m = self::rowEnv();
        $actor = $m->actors[0];
        $row = self::service()->createActivityRow(42, $actor, ActivityBuilder::ACTION_CREATE, ActivityBuilder::OBJECT_TYPE, 'followers');
        self::assertSame([self::FOLLOWERS], json_decode((string)$row->get('to'), true));
    }

    /** 6 the followers row cc */
    public function test_the_followers_row_cc(): void
    {
        $m = self::rowEnv();
        $actor = $m->actors[0];
        $row = self::service()->createActivityRow(42, $actor, ActivityBuilder::ACTION_CREATE, ActivityBuilder::OBJECT_TYPE, 'followers');
        self::assertSame([], json_decode((string)$row->get('cc'), true));
    }

    /** 6 the unlisted row is public 1 */
    public function test_the_unlisted_row_is_public_1(): void
    {
        $m = self::rowEnv();
        $actor = $m->actors[0];
        $row = self::service()->createActivityRow(43, $actor, ActivityBuilder::ACTION_UPDATE, ActivityBuilder::OBJECT_TYPE, 'unlisted');
        self::assertSame(1, $row->get('public'));
    }

    /** 6 the unlisted row to */
    public function test_the_unlisted_row_to(): void
    {
        $m = self::rowEnv();
        $actor = $m->actors[0];
        $row = self::service()->createActivityRow(43, $actor, ActivityBuilder::ACTION_UPDATE, ActivityBuilder::OBJECT_TYPE, 'unlisted');
        self::assertSame([self::FOLLOWERS], json_decode((string)$row->get('to'), true));
    }

    /** 6 the unlisted row cc */
    public function test_the_unlisted_row_cc(): void
    {
        $m = self::rowEnv();
        $actor = $m->actors[0];
        $row = self::service()->createActivityRow(43, $actor, ActivityBuilder::ACTION_UPDATE, ActivityBuilder::OBJECT_TYPE, 'unlisted');
        self::assertSame([self::PUBLIC_AUDIENCE], json_decode((string)$row->get('cc'), true));
    }

    /** 6 the default row is the historical public shape */
    public function test_the_default_row_is_the_historical_public_shape(): void
    {
        $m = self::rowEnv();
        $actor = $m->actors[0];
        $row = self::service()->createActivityRow(44, $actor);
        self::assertSame([
            'action' => 'Create', 'type' => 'Note', 'resource' => 44, 'actor' => self::ACTOR_ID,
            'sensitive' => 0, 'public' => 1, 'to' => [self::PUBLIC_AUDIENCE], 'cc' => [self::FOLLOWERS],
        ], self::rowFields($row));
    }

    /** 6 an invalid level writes the public shape */
    public function test_an_invalid_level_writes_the_public_shape(): void
    {
        $m = self::rowEnv();
        $actor = $m->actors[0];
        $row = self::service()->createActivityRow(45, $actor, ActivityBuilder::ACTION_CREATE, ActivityBuilder::OBJECT_TYPE, 'nonsense');
        self::assertSame(1, self::rowFields($row)['public']);
    }

    /** 6 an invalid level writes the public to */
    public function test_an_invalid_level_writes_the_public_to(): void
    {
        $m = self::rowEnv();
        $actor = $m->actors[0];
        $row = self::service()->createActivityRow(45, $actor, ActivityBuilder::ACTION_CREATE, ActivityBuilder::OBJECT_TYPE, 'nonsense');
        self::assertSame([self::PUBLIC_AUDIENCE], json_decode((string)$row->get('to'), true));
    }

    /** 6 the placeholder followers row addresses nothing */
    public function test_the_placeholder_followers_row_addresses_nothing(): void
    {
        $m = self::env(['config' => ['site_url' => 'http://localhost/']]);
        self::service()->ensureSiteActor();
        $actor = $m->actors[0];
        $row = self::service()->createActivityRow(42, $actor, ActivityBuilder::ACTION_CREATE, ActivityBuilder::OBJECT_TYPE, 'followers');
        self::assertSame([0, '[]', '[]'], [$row->get('public'), $row->get('to'), $row->get('cc')]);
    }

    /** 6 the placeholder unlisted row keeps Public in cc */
    public function test_the_placeholder_unlisted_row_keeps_public_in_cc(): void
    {
        $m = self::env(['config' => ['site_url' => 'http://localhost/']]);
        self::service()->ensureSiteActor();
        $actor = $m->actors[0];
        $row = self::service()->createActivityRow(43, $actor, ActivityBuilder::ACTION_CREATE, ActivityBuilder::OBJECT_TYPE, 'unlisted');
        self::assertSame([1, '[]', json_encode([self::PUBLIC_AUDIENCE])], [$row->get('public'), $row->get('to'), $row->get('cc')]);
    }

    /** 6 the placeholder public row keeps an empty cc */
    public function test_the_placeholder_public_row_keeps_an_empty_cc(): void
    {
        $m = self::env(['config' => ['site_url' => 'http://localhost/']]);
        self::service()->ensureSiteActor();
        $actor = $m->actors[0];
        $row = self::service()->createActivityRow(44, $actor);
        self::assertSame([1, json_encode([self::PUBLIC_AUDIENCE]), '[]'], [$row->get('public'), $row->get('to'), $row->get('cc')]);
    }

    // =====================================================================
    // 7. the backfill keeps the public default
    // =====================================================================

    /** 7 the backfill creates one row */
    public function test_the_backfill_creates_one_row(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $m->resources[42] = self::mergeResource();
        $summary = (new Backfill(self::service()))->run();
        self::assertSame(1, $summary['created']);
    }

    /** 7 the backfilled row is the public shape */
    public function test_the_backfilled_row_is_the_public_shape(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $m->resources[42] = self::mergeResource();
        (new Backfill(self::service()))->run();
        self::assertSame([
            'action' => 'Create', 'type' => 'Note', 'resource' => 42, 'actor' => self::ACTOR_ID,
            'sensitive' => 0, 'public' => 1, 'to' => [self::PUBLIC_AUDIENCE], 'cc' => [self::FOLLOWERS],
        ], self::rowFields($m->activities[0]));
    }

    /** 7 the plugin and the backfill rows are identical */
    public function test_the_plugin_and_the_backfill_rows_are_identical(): void
    {
        $m = self::env();
        self::service()->ensureSiteActor();
        $m->event->name = 'OnDocPublished';
        self::runPlugin($m, ['id' => 42, 'resource' => Seeds::resource()]);
        $pluginRow = self::rowFields($m->activities[0]);

        $m2 = self::env();
        self::service()->ensureSiteActor();
        $m2->resources[42] = Seeds::resource();
        (new Backfill($m2->services->get('activitypub')))->run();

        self::assertSame($pluginRow, self::rowFields($m2->activities[0]));
    }

    // =====================================================================
    // 8. the builder: the ap_resource hashtag merge
    // =====================================================================

    /** The resource of the merge scenarios: the old harness's seeded shape. */
    private static function mergeResource(): FakeResource
    {
        return Seeds::resource(['pagetitle' => 'Hello', 'description' => 'A page', 'publishedon' => 1000]);
    }

    private static function mergeRow(ConditionModx $m, FakeResource $resource, array $data = [], string $content = 'Hello'): FakeActivity
    {
        $row = new FakeActivity($data + ['id' => 7, 'action' => 'Create', 'type' => 'Note', 'resource' => 42, 'actor' => 101, 'createdon' => 500]);
        $row->modx = $m;
        $row->pinnedContent = $content;
        return $row;
    }

    /** 8 the row tags merge into the tag array */
    public function test_the_row_tags_merge_into_the_tag_array(): void
    {
        $m = self::env();
        $row = new FakeResourceData(['resource' => 42, 'hashtags' => json_encode(['ModX', 'web', 'web'])]);
        $row->modx = $m;
        $m->resourceData[42] = $row;
        $m->resources[42] = self::mergeResource();
        $object = (new ActivityBuilder($m))->buildObject(self::mergeRow($m, $m->resources[42]), self::OWNER);
        self::assertSame([
            ['type' => 'Hashtag', 'name' => '#ModX', 'href' => self::SITE . '?tag=ModX'],
            ['type' => 'Hashtag', 'name' => '#web', 'href' => self::SITE . '?tag=web'],
        ], $object['tag'] ?? null);
    }

    /** 8 the parsed tag keeps its place */
    public function test_the_parsed_tag_keeps_its_place(): void
    {
        $m = self::env();
        $row = new FakeResourceData(['resource' => 42, 'hashtags' => json_encode(['foo', 'Bar'])]);
        $row->modx = $m;
        $m->resourceData[42] = $row;
        $m->resources[42] = self::mergeResource();
        $object = (new ActivityBuilder($m))->buildObject(self::mergeRow($m, $m->resources[42], [], 'About #Foo here'), self::OWNER);
        self::assertSame(['type' => 'Hashtag', 'name' => '#Foo', 'href' => self::SITE . '?tag=Foo'], $object['tag'][0] ?? null);
    }

    /** 8 the row tags dedupe by the lowercased tag */
    public function test_the_row_tags_dedupe_by_the_lowercased_tag(): void
    {
        $m = self::env();
        $row = new FakeResourceData(['resource' => 42, 'hashtags' => json_encode(['foo', 'Bar'])]);
        $row->modx = $m;
        $m->resourceData[42] = $row;
        $m->resources[42] = self::mergeResource();
        $object = (new ActivityBuilder($m))->buildObject(self::mergeRow($m, $m->resources[42], [], 'About #Foo here'), self::OWNER);
        self::assertSame(2, count($object['tag']));
    }

    /** 8 the new row tag appends */
    public function test_the_new_row_tag_appends(): void
    {
        $m = self::env();
        $row = new FakeResourceData(['resource' => 42, 'hashtags' => json_encode(['foo', 'Bar'])]);
        $row->modx = $m;
        $m->resourceData[42] = $row;
        $m->resources[42] = self::mergeResource();
        $object = (new ActivityBuilder($m))->buildObject(self::mergeRow($m, $m->resources[42], [], 'About #Foo here'), self::OWNER);
        self::assertSame(['type' => 'Hashtag', 'name' => '#Bar', 'href' => self::SITE . '?tag=Bar'], $object['tag'][1] ?? null);
    }

    /** 8 an empty row keeps no tag key */
    public function test_an_empty_row_keeps_no_tag_key(): void
    {
        $m = self::env();
        $row = new FakeResourceData(['resource' => 42, 'hashtags' => json_encode([])]);
        $row->modx = $m;
        $m->resourceData[42] = $row;
        $m->resources[42] = self::mergeResource();
        $object = (new ActivityBuilder($m))->buildObject(self::mergeRow($m, $m->resources[42]), self::OWNER);
        self::assertFalse(array_key_exists('tag', $object));
    }

    /** 8 an empty row object is byte-identical */
    public function test_an_empty_row_object_is_byte_identical(): void
    {
        $m = self::env();
        $row = new FakeResourceData(['resource' => 42, 'hashtags' => json_encode([])]);
        $row->modx = $m;
        $m->resourceData[42] = $row;
        $m->resources[42] = self::mergeResource();
        $object = (new ActivityBuilder($m))->buildObject(self::mergeRow($m, $m->resources[42]), self::OWNER);
        self::assertSame([
            'id' => self::OWNER . '/posts/7',
            'type' => 'Note',
            'url' => self::SITE . '/r42',
            'name' => 'Hello',
            'summary' => 'A page',
            'content' => 'Hello',
            'published' => 'ISO(1000)',
            'sensitive' => 0,
            'to' => [ActivityBuilder::PUBLIC_AUDIENCE],
            'cc' => [self::SITE . '/activitypub/users/site-admin/followers'],
            'replies' => ['type' => 'Collection', 'totalItems' => 0, 'first' => self::OWNER . '/posts/7/replies'],
            'likes' => ['type' => 'Collection', 'totalItems' => 0, 'first' => self::OWNER . '/posts/7/likes'],
            'shares' => ['type' => 'Collection', 'totalItems' => 0, 'first' => self::OWNER . '/posts/7/shares'],
        ], $object);
    }

    /** 8 a missing row keeps the parsed tags only */
    public function test_a_missing_row_keeps_the_parsed_tags_only(): void
    {
        $m = self::env();
        $m->resources[42] = self::mergeResource();
        $object = (new ActivityBuilder($m))->buildObject(self::mergeRow($m, $m->resources[42], [], 'About #Foo here'), self::OWNER);
        self::assertSame([['type' => 'Hashtag', 'name' => '#Foo', 'href' => self::SITE . '?tag=Foo']], $object['tag']);
    }

    /** 8 a broken tags column keeps the post intact */
    public function test_a_broken_tags_column_keeps_the_post_intact(): void
    {
        $m = self::env();
        $row = new FakeResourceData(['resource' => 42, 'hashtags' => 'not-json[[']);
        $row->modx = $m;
        $m->resourceData[42] = $row;
        $m->resources[42] = self::mergeResource();
        $object = (new ActivityBuilder($m))->buildObject(self::mergeRow($m, $m->resources[42]), self::OWNER);
        self::assertFalse(array_key_exists('tag', $object));
    }

    /** 8 the tags of a page cost one query */
    public function test_the_tags_of_a_page_cost_one_query(): void
    {
        $m = self::env();
        $activities = [];
        foreach ([41, 42, 43] as $resourceId) {
            $row = new FakeResourceData(['resource' => $resourceId, 'hashtags' => json_encode(['tag' . $resourceId])]);
            $row->modx = $m;
            $m->resourceData[$resourceId] = $row;
            $m->resources[$resourceId] = Seeds::resource(['id' => $resourceId, 'pagetitle' => 'Hello', 'description' => 'A page', 'publishedon' => 1000]);
            $activities[] = self::mergeRow($m, $m->resources[$resourceId], ['resource' => $resourceId]);
        }
        $builder = new ActivityBuilder($m);
        $builder->primeResourceTags($activities);
        self::assertSame(1, count($m->queries));
    }

    /** 8 the repeated prime is free */
    public function test_the_repeated_prime_is_free(): void
    {
        $m = self::env();
        $activities = [];
        foreach ([41, 42, 43] as $resourceId) {
            $row = new FakeResourceData(['resource' => $resourceId, 'hashtags' => json_encode(['tag' . $resourceId])]);
            $row->modx = $m;
            $m->resourceData[$resourceId] = $row;
            $m->resources[$resourceId] = Seeds::resource(['id' => $resourceId, 'pagetitle' => 'Hello', 'description' => 'A page', 'publishedon' => 1000]);
            $activities[] = self::mergeRow($m, $m->resources[$resourceId], ['resource' => $resourceId]);
        }
        $builder = new ActivityBuilder($m);
        $builder->primeResourceTags($activities);
        $afterFirst = count($m->queries);
        $builder->primeResourceTags($activities);
        self::assertSame(0, count($m->queries) - $afterFirst);
    }

    // =====================================================================
    // 9. the outbox excludes followers-only rows
    // =====================================================================

    private static function outboxEnv(): ConditionModx
    {
        $m = self::env();
        $actor = new FakeActorAlias(['id' => 1, 'user' => 1, 'username' => 'site-admin']);
        $actor->modx = $m;
        $m->actors[] = $actor;
        $publicRow = new FakeActivity(['id' => 7, 'action' => 'Create', 'type' => 'Note', 'resource' => 42, 'actor' => 1, 'public' => 1, 'createdon' => 500]);
        $publicRow->modx = $m;
        $m->activities[] = $publicRow;
        $followersRow = new FakeActivity(['id' => 8, 'action' => 'Create', 'type' => 'Note', 'resource' => 43, 'actor' => 1, 'public' => 0, 'createdon' => 600]);
        $followersRow->modx = $m;
        $m->activities[] = $followersRow;
        $m->resources[42] = Seeds::resource(['id' => 42]);
        $m->resources[43] = Seeds::resource(['id' => 43]);
        return $m;
    }

    /** 9 the public envelope counts one row */
    public function test_the_public_envelope_counts_one_row(): void
    {
        $m = self::outboxEnv();
        $outbox = new Outbox($m, new \MatDave\ActivityPub\Tests\Support\Fakes\FakeFactory(), new Configuration(['base_path_manage' => '/activitypub']));
        $request = (new ServerRequest('GET', self::SITE . '/activitypub/users/site-admin/outbox'))
            ->withAttribute('alias', 'site-admin');
        $body = json_decode((string)$outbox->get($request)->getBody(), true);
        self::assertSame(1, $body['totalItems'] ?? null);
    }

    /** 9 the outbox query fetches every audience, then filters by the newest row */
    public function test_the_outbox_query_does_not_filter_public(): void
    {
        $m = self::outboxEnv();
        $outbox = new Outbox($m, new \MatDave\ActivityPub\Tests\Support\Fakes\FakeFactory(), new Configuration(['base_path_manage' => '/activitypub']));
        $request = (new ServerRequest('GET', self::SITE . '/activitypub/users/site-admin/outbox'))
            ->withAttribute('alias', 'site-admin');
        $outbox->get($request);
        $conds = $m->lastQuery->calls[0]['conds'] ?? [];
        self::assertFalse(array_key_exists('public', $conds));
    }

    /** 9 the outbox query still wants the actor and every lifecycle action */
    public function test_the_outbox_query_filters_actor_and_actions(): void
    {
        $m = self::outboxEnv();
        $outbox = new Outbox($m, new \MatDave\ActivityPub\Tests\Support\Fakes\FakeFactory(), new Configuration(['base_path_manage' => '/activitypub']));
        $request = (new ServerRequest('GET', self::SITE . '/activitypub/users/site-admin/outbox'))
            ->withAttribute('alias', 'site-admin');
        $outbox->get($request);
        $conds = $m->lastQuery->calls[0]['conds'] ?? [];
        self::assertSame(1, $conds['actor'] ?? null);
        self::assertSame(['Create', 'Update', 'Delete'], $conds['action:IN'] ?? null);
    }

    // =====================================================================
    // 10. the build config: no TVs, the tables, the version
    // =====================================================================

    private static function gpmConfig(): array
    {
        return GpmYaml::readYaml(self::repoRoot() . '/_build/gpm.yaml');
    }

    /** 10 no TV ships since 0.6.0 */
    public function test_no_tv_ships_since_060(): void
    {
        self::assertSame([], self::gpmConfig()['tvs'] ?? []);
    }

    /** 10 the plugin carries the prerender event */
    public function test_the_plugin_carries_the_prerender_event(): void
    {
        $events = self::gpmConfig()['plugins'][0]['events'] ?? [];
        self::assertTrue(in_array('OnDocFormPrerender', $events, true));
    }

    /** 10 the plugin carries all six events */
    public function test_the_plugin_carries_all_six_events(): void
    {
        $events = self::gpmConfig()['plugins'][0]['events'] ?? [];
        self::assertSame(['OnPageNotFound', 'OnDocFormSave', 'OnDocFormDelete', 'OnDocPublished', 'OnDocUnPublished', 'OnDocFormPrerender'], $events);
    }

    /** 10 the ap_resource table ships */
    public function test_the_ap_resource_table_ships(): void
    {
        $tables = self::gpmConfig()['database']['tables'] ?? [];
        self::assertTrue(in_array('MatDave\\ActivityPub\\Model\\ResourceData', $tables, true));
    }

    /** 10 the yaml version is 0.13.0 */
    public function test_the_yaml_version_is_0101(): void
    {
        self::assertSame('0.13.0', self::gpmConfig()['version'] ?? null);
    }

    /** 10 the service version matches the yaml */
    public function test_the_service_version_matches_the_yaml(): void
    {
        $yamlVersion = self::gpmConfig()['version'] ?? null;
        $php = (string)file_get_contents(__DIR__ . '/../../../src/Service.php');
        preg_match("~const VERSION = '([^']+)';~", $php, $mVersion);
        self::assertSame($yamlVersion, $mVersion[1] ?? null);
    }
}

<?php

namespace MatDave\ActivityPub\Tests\Unit\Install;

use MatDave\ActivityPub\Processors\Status\Create;
use MatDave\ActivityPub\Processors\Status\Delete;
use MatDave\ActivityPub\Processors\Status\Get;
use MatDave\ActivityPub\Processors\Status\GetList;
use MatDave\ActivityPub\Processors\Status\Update;
use PHPUnit\Framework\TestCase;

/**
 * The wiring of the Posts section: the composer field, the audience select,
 * the counter limit, the processor FQCNs, the edit/delete handlers and the
 * controller config blob. Text assertions only, in the repo's manager-test
 * style; the processors themselves are covered by StatusProcessorsTest.
 */
final class StatusPageTest extends TestCase
{
    private static function componentRoot(): string
    {
        return dirname(__DIR__, 3);
    }

    private static function repoRoot(): string
    {
        return dirname(__DIR__, 6);
    }

    private static function read(string $path): string
    {
        $contents = file_get_contents($path);
        self::assertIsString($contents, $path);
        return $contents;
    }

    private static function postsJs(): string
    {
        return self::read(self::repoRoot() . '/assets/components/activitypub/js/mgr/widgets/account/posts.js');
    }

    // --- the section ---------------------------------------------------------

    public function test_the_panel_carries_the_posts_section(): void
    {
        $panel = self::read(self::repoRoot() . '/assets/components/activitypub/js/mgr/widgets/account/panel.js');

        self::assertStringContainsString("_('activitypub.status.tab_posts')", $panel);
        self::assertStringContainsString("xtype: 'activitypub-account-posts'", $panel);
    }

    public function test_the_controller_loads_posts_between_grids_and_panel(): void
    {
        $source = self::read(self::componentRoot() . '/src/Controllers/Account.php');
        $grids = strpos($source, 'widgets/account/grids.js');
        $posts = strpos($source, 'widgets/account/posts.js');
        $panel = strpos($source, 'widgets/account/panel.js');

        self::assertTrue($grids !== false && $posts !== false && $panel !== false && $grids < $posts && $posts < $panel);
    }

    // --- the composer --------------------------------------------------------

    public function test_the_composer_is_a_plain_textarea(): void
    {
        $js = self::postsJs();

        self::assertStringContainsString("xtype: 'textarea'", $js);
        self::assertStringNotContainsString('modx-texteditor', $js);
    }

    public function test_the_composer_has_the_audience_select(): void
    {
        $js = self::postsJs();

        self::assertStringContainsString("Ext.reg('activitypub-combo-status-audience'", $js);
        self::assertStringContainsString("_('activitypub.resource.audience')", $js);
        self::assertStringContainsString('activitypub.config.account', $js);
        self::assertStringContainsString('.audiences', $js);
    }

    public function test_the_counter_uses_the_config_provided_max_length(): void
    {
        $js = self::postsJs();

        self::assertStringContainsString('parseInt(account.maxLength, 10)', $js);
        self::assertStringContainsString("_('activitypub.status.counter')", $js);
        self::assertStringContainsString('this.maxLength - length', $js);
    }

    public function test_the_client_mirrors_the_server_validation(): void
    {
        $js = self::postsJs();

        self::assertStringContainsString("content.trim() === ''", $js);
        self::assertStringContainsString('content.length > this.maxLength', $js);
    }

    /** @return array<string, array{0: string}> */
    public static function processorWiringProvider(): array
    {
        return [
            'Create' => [Create::class],
            'Update' => [Update::class],
            'Delete' => [Delete::class],
            'Get' => [Get::class],
            'GetList' => [GetList::class],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('processorWiringProvider')]
    public function test_the_js_calls_the_processor_by_fqcn(string $class): void
    {
        self::assertTrue(class_exists($class), $class);
        self::assertStringContainsString(str_replace('\\', '\\\\', $class), self::postsJs());
    }

    public function test_the_edit_and_delete_handlers_are_wired(): void
    {
        $js = self::postsJs();

        self::assertStringContainsString('editStatus: function', $js);
        self::assertStringContainsString('deleteStatus: function', $js);
        self::assertStringContainsString('loadStatus: function', $js);
        self::assertStringContainsString("params.id = this.editingId", $js);
        self::assertStringContainsString('MODx.msg.confirm', $js);
        self::assertStringContainsString("_('activitypub.status.delete_confirm')", $js);
    }

    public function test_no_change_is_reported_without_claiming_an_update(): void
    {
        $js = self::postsJs();

        self::assertStringContainsString('object.changed === false', $js);
        self::assertStringContainsString("_('activitypub.status.msg_unchanged')", $js);
    }

    public function test_the_posts_js_does_not_poll(): void
    {
        $js = self::postsJs();

        self::assertStringNotContainsString('setInterval', $js);
        self::assertStringNotContainsString('setTimeout', $js);
        self::assertStringNotContainsString('Ext.TaskManager', $js);
    }

    // --- the server-driven config -------------------------------------------

    public function test_the_controller_config_blob_carries_the_composer_inputs(): void
    {
        $source = self::read(self::componentRoot() . '/src/Controllers/Account.php');

        self::assertStringContainsString("'actorId' =>", $source);
        self::assertStringContainsString("'actorName' =>", $source);
        self::assertStringContainsString("'maxLength' => StatusContent::MAX_LENGTH", $source);
        self::assertStringContainsString("'audiences' => self::audiences", $source);
        self::assertStringContainsString('Service::AUDIENCES', $source);
    }

    // --- the activity grid ---------------------------------------------------

    /** @return array<string, array{0: string}> */
    public static function activityGridProvider(): array
    {
        return [
            'admin' => ['/assets/components/activitypub/js/mgr/widgets/activity/grid.js'],
            'account' => ['/assets/components/activitypub/js/mgr/widgets/account/grids.js'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('activityGridProvider')]
    public function test_the_activity_grid_falls_back_to_the_status_excerpt(string $file): void
    {
        $js = self::read(self::repoRoot() . $file);

        self::assertStringContainsString("'status_excerpt'", $js);
        self::assertStringContainsString("record.get('status_excerpt')", $js);
        self::assertStringContainsString("_('activitypub.status.title')", $js);
    }

    // --- the lexicon --------------------------------------------------------

    /** @return array<string, array{0: string}> */
    public static function lexiconProvider(): array
    {
        return array_map(fn (string $key) => [$key], [
            'activitypub.status.tab_posts',
            'activitypub.status.title',
            'activitypub.status.composer_desc',
            'activitypub.status.content',
            'activitypub.status.column_excerpt',
            'activitypub.status.empty',
            'activitypub.status.post',
            'activitypub.status.update',
            'activitypub.status.cancel',
            'activitypub.status.edit',
            'activitypub.status.delete',
            'activitypub.status.counter',
            'activitypub.status.delete_confirm',
            'activitypub.status.audience_public',
            'activitypub.status.audience_unlisted',
            'activitypub.status.audience_followers',
            'activitypub.status.msg_created',
            'activitypub.status.msg_updated',
            'activitypub.status.msg_unchanged',
            'activitypub.status.msg_deleted',
            'activitypub.status.msg_already_deleted',
            'activitypub.status.err_no_actor',
            'activitypub.status.err_empty',
            'activitypub.status.err_too_long',
            'activitypub.status.err_audience',
            'activitypub.status.err_ns',
            'activitypub.status.err_nfs',
            'activitypub.status.err_deleted',
            'activitypub.status.err_save',
            'activitypub.status.err_service',
            'activitypub.field.editedon',
        ]);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('lexiconProvider')]
    public function test_the_status_lexicon_key_exists(string $key): void
    {
        $file = self::componentRoot() . '/lexicon/en/default.inc.php';
        $lexicon = (static function () use ($file): array {
            require $file;
            return $_lang;
        })();

        self::assertArrayHasKey($key, $lexicon);
    }
}

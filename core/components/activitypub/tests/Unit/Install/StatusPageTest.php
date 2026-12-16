<?php

namespace MatDave\ActivityPub\Tests\Unit\Install;

use PHPUnit\Framework\TestCase;

/**
 * The wiring of the Posts section that lives in PHP: the controller's script
 * registration order, the server-driven config blob of the composer and the
 * lexicon. The processors themselves are covered by StatusProcessorsTest.
 */
final class StatusPageTest extends TestCase
{
    private static function componentRoot(): string
    {
        return dirname(__DIR__, 3);
    }

    private static function read(string $path): string
    {
        $contents = file_get_contents($path);
        self::assertIsString($contents, $path);
        return $contents;
    }

    // --- the section ---------------------------------------------------------

    public function test_the_controller_loads_posts_between_grids_and_panel(): void
    {
        $source = self::read(self::componentRoot() . '/src/Controllers/Account.php');
        $grids = strpos($source, 'widgets/account/grids.js');
        $posts = strpos($source, 'widgets/account/posts.js');
        $panel = strpos($source, 'widgets/account/panel.js');

        self::assertTrue($grids !== false && $posts !== false && $panel !== false && $grids < $posts && $posts < $panel);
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

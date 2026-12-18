<?php

namespace MatDave\ActivityPub\Tests\Unit\Install;

use MatDave\ActivityPub\Controllers\Account;
use MatDave\ActivityPub\Tests\Support\ConditionModx;
use MatDave\ActivityPub\Tests\Support\GpmYaml;
use MatDave\ActivityPub\Utils\Permissions;
use PHPUnit\Framework\TestCase;

/**
 * The wiring of the separate My ActivityPub page: its menu entry, the
 * controller bootstrap and gate, and the script registration of the page.
 * The admin page's tab order is untouched (QueueStatusTest keeps that
 * assertion).
 */
final class AccountPageTest extends TestCase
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

    private static function accountMenu(): ?array
    {
        $config = GpmYaml::readYaml(self::repoRoot() . '/_build/gpm.yaml');
        foreach ((array)($config['menus'] ?? []) as $menu) {
            if (is_array($menu) && ($menu['action'] ?? '') === 'account') {
                return $menu;
            }
        }
        return null;
    }

    // --- the menu -----------------------------------------------------------

    public function test_the_account_menu_entry_exists(): void
    {
        self::assertNotNull(self::accountMenu());
    }

    public function test_the_account_menu_entry_uses_the_lexicon_key(): void
    {
        self::assertSame('activitypub.account', self::accountMenu()['text'] ?? null);
    }

    public function test_the_account_menu_entry_requires_activitypub_account(): void
    {
        self::assertSame(Permissions::ACCOUNT, self::accountMenu()['permission'] ?? null);
    }

    public function test_the_account_menu_entry_sits_under_the_user_menu(): void
    {
        self::assertSame('user', self::accountMenu()['parent'] ?? null);

        // the ActivityPub User policy keeps the manager shell permissions
        $script = self::read(self::repoRoot() . '/_build/scripts/permissions.gpm.php');
        self::assertStringContainsString("'components' => true", $script);
        self::assertStringContainsString("'frames' => true", $script);
    }

    public function test_the_account_menu_description_exists(): void
    {
        self::assertSame('activitypub.account_desc', self::accountMenu()['description'] ?? null);
        self::assertArrayHasKey('activitypub.account_desc', self::lexicon());
        self::assertArrayHasKey('activitypub.account', self::lexicon());
    }

    // --- the controller -----------------------------------------------------

    public function test_the_bootstrap_declares_the_global_manager_class(): void
    {
        $file = self::read(self::componentRoot() . '/controllers/account.class.php');

        self::assertStringContainsString('class ActivityPubAccountManagerController extends \\MatDave\\ActivityPub\\Controllers\\Account', $file);
        self::assertStringContainsString('vendor/autoload.php', $file);
    }

    public function test_the_controller_denies_without_activitypub_account(): void
    {
        $modx = new ConditionModx();
        $controller = Account::getInstance($modx, Account::class);

        $modx->permissions[Permissions::ACCOUNT] = false;
        self::assertFalse($controller->checkPermissions());

        $modx->permissions[Permissions::ACCOUNT] = true;
        self::assertTrue($controller->checkPermissions());
    }

    public function test_the_controller_requires_activitypub_account_in_source(): void
    {
        $source = self::read(self::componentRoot() . '/src/Controllers/Account.php');

        self::assertStringContainsString('Permissions::ACCOUNT', $source);
    }

    // --- the script registration --------------------------------------------

    public function test_the_controller_loads_the_widgets_before_the_section(): void
    {
        $source = self::read(self::componentRoot() . '/src/Controllers/Account.php');
        $notifications = strpos($source, 'widgets/account/notifications.js');
        $grids = strpos($source, 'widgets/account/grids.js');
        $posts = strpos($source, 'widgets/account/posts.js');
        $profile = strpos($source, 'widgets/account/profile.js');
        $credential = strpos($source, 'widgets/account/credential.js');
        $panel = strpos($source, 'widgets/account/panel.js');
        $section = strpos($source, 'sections/account.js');

        self::assertTrue(
            $notifications !== false && $grids !== false && $posts !== false
            && $profile !== false && $credential !== false && $panel !== false && $section !== false
            && $notifications < $grids && $grids < $posts && $posts < $profile
            && $profile < $credential && $credential < $panel && $panel < $section
        );
    }

    /** @return array<string, string> the lexicon keys of default.inc.php */
    private static function lexicon(): array
    {
        $file = self::componentRoot() . '/lexicon/en/default.inc.php';
        return (static function () use ($file): array {
            require $file;
            return $_lang;
        })();
    }

    public static function accountLexiconKeysProvider(): array
    {
        return array_map(fn (string $key) => [$key], [
            'activitypub.account.page_title',
            'activitypub.account.header_desc',
            'activitypub.account.no_actor',
            'activitypub.account.no_actor_create',
            'activitypub.account.deleted',
            'activitypub.account.new_activity',
            'activitypub.account.mark_all_read',
            'activitypub.account.count_like',
            'activitypub.account.count_reply',
            'activitypub.account.count_share',
            'activitypub.account.count_follow',
            'activitypub.account.toggle_like',
            'activitypub.account.toggle_reply',
            'activitypub.account.toggle_share',
            'activitypub.account.toggle_follow',
            'activitypub.account.profile_save',
            'activitypub.account.profile_saved',
            'activitypub.account.tab_profile',
            'activitypub.account.tab_profile_desc',
            'activitypub.account.tab_activity',
            'activitypub.account.tab_activity_desc',
            'activitypub.account.tab_interactions',
            'activitypub.account.tab_interactions_desc',
            'activitypub.account.tab_posts',
            'activitypub.account.tab_followers',
            'activitypub.account.tab_followers_desc',
            'activitypub.account.tab_config',
            'activitypub.account.tab_notifications',
            'activitypub.account.tab_notifications_desc',
            'activitypub.account.tab_linked',
            'activitypub.account.tab_linked_desc',
            'activitypub.account.empty_interactions',
            'activitypub.account.view_payload',
            'activitypub.account.err_no_actor',
            'activitypub.account.err_deleted',
            'activitypub.account.err_type',
            'activitypub.account.err_prefs',
            'activitypub.account.err_save',
        ]);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('accountLexiconKeysProvider')]
    public function test_the_account_lexicon_key_exists(string $key): void
    {
        self::assertArrayHasKey($key, self::lexicon());
    }
}

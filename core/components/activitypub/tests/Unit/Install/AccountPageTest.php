<?php

namespace MatDave\ActivityPub\Tests\Unit\Install;

use MatDave\ActivityPub\Controllers\Account;
use MatDave\ActivityPub\Processors\Account\GetSummary;
use MatDave\ActivityPub\Processors\Account\MarkSeen;
use MatDave\ActivityPub\Processors\Account\SavePreferences;
use MatDave\ActivityPub\Tests\Support\ConditionModx;
use MatDave\ActivityPub\Tests\Support\GpmYaml;
use MatDave\ActivityPub\Utils\Permissions;
use PHPUnit\Framework\TestCase;

/**
 * The wiring of the separate My ActivityPub page: its menu entry, the
 * controller bootstrap and gate, and the JS files of the page. The admin
 * page's tab order is untouched (QueueStatusTest keeps that assertion).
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

    public function test_the_account_menu_entry_sits_under_extras(): void
    {
        // core's Extras container is gated by the `components` permission, so
        // the ActivityPub User policy carries it next to frames; the core
        // User container needs menu_user, which the policy does not grant
        self::assertSame('components', self::accountMenu()['parent'] ?? null);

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

    // --- the JS -------------------------------------------------------------

    public function test_the_section_registers_the_page_component(): void
    {
        $js = self::read(self::repoRoot() . '/assets/components/activitypub/js/mgr/sections/account.js');

        self::assertStringContainsString('activitypub.page.Account = function', $js);
        self::assertStringContainsString('Ext.extend(activitypub.page.Account, MODx.Component)', $js);
        self::assertStringContainsString("Ext.reg('activitypub-page-account'", $js);
    }

    public function test_the_panel_renders_the_page_component(): void
    {
        $js = self::read(self::repoRoot() . '/assets/components/activitypub/js/mgr/widgets/account/panel.js');

        self::assertStringContainsString("Ext.reg('activitypub-panel-account'", $js);
        self::assertStringContainsString('activitypub-account-tabs', $js);
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function processorWiringProvider(): array
    {
        $root = self::repoRoot() . '/assets/components/activitypub/js/mgr/widgets/account/';

        return [
            'GetSummary' => [GetSummary::class, $root . 'review.js'],
            'SavePreferences' => [SavePreferences::class, $root . 'review.js'],
            'MarkSeen' => [MarkSeen::class, $root . 'panel.js'],
            'Activity/GetList' => [\MatDave\ActivityPub\Processors\Activity\GetList::class, $root . 'grids.js'],
            'Inbound/GetList' => [\MatDave\ActivityPub\Processors\Inbound\GetList::class, $root . 'grids.js'],
            'Follower/GetList' => [\MatDave\ActivityPub\Processors\Follower\GetList::class, $root . 'grids.js'],
            'Follower/UpdateFromGrid' => [\MatDave\ActivityPub\Processors\Follower\UpdateFromGrid::class, $root . 'grids.js'],
            'Follower/Remove' => [\MatDave\ActivityPub\Processors\Follower\Remove::class, $root . 'grids.js'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('processorWiringProvider')]
    public function test_the_js_calls_the_processor_by_fqcn(string $class, string $file): void
    {
        self::assertTrue(class_exists($class), $class);
        self::assertStringContainsString(str_replace('\\', '\\\\', $class), self::read($file));
    }

    public function test_the_review_box_checks_once_without_polling(): void
    {
        $js = self::read(self::repoRoot() . '/assets/components/activitypub/js/mgr/widgets/account/review.js');

        self::assertStringContainsString("this.on('afterrender', this.loadSummary, this);", $js);
        self::assertStringNotContainsString('setInterval', $js);
        self::assertStringNotContainsString('Ext.TaskManager', $js);
    }

    public function test_the_review_box_encodes_dynamic_values(): void
    {
        $js = self::read(self::repoRoot() . '/assets/components/activitypub/js/mgr/widgets/account/review.js');

        self::assertStringContainsString('Ext.util.Format.htmlEncode', $js);
    }

    public function test_the_controller_loads_the_widgets_before_the_section(): void
    {
        $source = self::read(self::componentRoot() . '/src/Controllers/Account.php');
        $review = strpos($source, 'widgets/account/review.js');
        $grids = strpos($source, 'widgets/account/grids.js');
        $panel = strpos($source, 'widgets/account/panel.js');
        $section = strpos($source, 'sections/account.js');

        self::assertTrue(
            $review !== false && $grids !== false && $panel !== false && $section !== false
            && $review < $grids && $grids < $panel && $panel < $section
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
            'activitypub.account.toggle_like',
            'activitypub.account.toggle_reply',
            'activitypub.account.toggle_share',
            'activitypub.account.toggle_follow',
            'activitypub.account.tab_activity',
            'activitypub.account.tab_followers',
            'activitypub.account.tab_inbound',
            'activitypub.account.view_payload',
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

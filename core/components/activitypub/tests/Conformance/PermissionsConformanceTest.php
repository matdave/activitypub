<?php

namespace MatDave\ActivityPub\Tests\Conformance;

use MatDave\ActivityPub\Tests\Support\GpmYaml;
use MatDave\ActivityPub\Utils\Permissions;
use PHPUnit\Framework\TestCase;

/**
 * The build artifacts of the permission layer: the menu entry carries the
 * admin permission, the install script runs after the tables, and the script
 * reads the shared permission list instead of restating the names.
 */
final class PermissionsConformanceTest extends TestCase
{
    private static function repoRoot(): string
    {
        return dirname(__DIR__, 5);
    }

    private static function config(): array
    {
        return GpmYaml::readYaml(self::repoRoot() . '/_build/gpm.yaml');
    }

    public function test_the_menu_entries_require_their_permissions(): void
    {
        $menus = (array)self::config()['menus'];

        self::assertCount(3, $menus);
        $byAction = [];
        foreach ($menus as $menu) {
            $byAction[(string)($menu['action'] ?? '')] = $menu;
        }
        self::assertSame(Permissions::ADMIN, $byAction['home']['permission'] ?? null);
        self::assertSame(Permissions::ACCOUNT, $byAction['account']['permission'] ?? null);
        self::assertSame(Permissions::MODERATE_INBOUND, $byAction['reports']['permission'] ?? null);
    }

    public function test_the_permission_script_runs_after_the_tables(): void
    {
        $scripts = (array)(self::config()['build']['scriptsAfter'] ?? []);

        self::assertContains('permissions.gpm.php', $scripts);
        self::assertLessThan(
            array_search('permissions.gpm.php', $scripts, true),
            array_search('lit.gpm.php', $scripts, true)
        );
        self::assertLessThan(
            array_search('clear_compiled.gpm.php', $scripts, true),
            array_search('permissions.gpm.php', $scripts, true)
        );
    }

    public function test_the_script_reads_the_shared_permission_list(): void
    {
        $script = (string)file_get_contents(self::repoRoot() . '/_build/scripts/permissions.gpm.php');

        self::assertStringContainsString('Permissions::all()', $script);
        self::assertStringContainsString('Permissions::descriptions()', $script);
        self::assertStringContainsString('Permissions::ACCOUNT', $script);
        self::assertStringContainsString('ActivityPub User', $script);
        self::assertStringContainsString('AdministratorTemplate', $script);
        self::assertStringContainsString('Administrator', $script);
        self::assertStringContainsString('flushPermissions()', $script);
    }
}

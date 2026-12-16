<?php

namespace MatDave\ActivityPub\Tests\Unit\Install;

use MatDave\ActivityPub\Tests\Support\Fakes\FakeInstallRow;
use MatDave\ActivityPub\Tests\Support\InstallModx;
use PHPUnit\Framework\TestCase;
use xPDO\Transport\xPDOTransport;

/**
 * The generated credential key: created once on install or upgrade, never
 * overwritten afterwards, and left in place on uninstall. The setting must be
 * a real modSystemSetting row in the activitypub namespace, because it has no
 * package default in gpm.yaml by design.
 */
final class SecretInstallTest extends TestCase
{
    private const KEY = 'activitypub.secret_key';

    private static function script(): object
    {
        return require dirname(__DIR__, 6) . '/_build/scripts/secret.gpm.php';
    }

    private static function invokeScript(InstallModx $modx, int $action): void
    {
        (self::script())($modx, $action, [], []);
    }

    private static function setting(InstallModx $modx): ?FakeInstallRow
    {
        return $modx->systemSettings[0] ?? null;
    }

    private static function seedSetting(InstallModx $modx, string $value): FakeInstallRow
    {
        $row = new FakeInstallRow([
            'key' => self::KEY,
            'namespace' => 'activitypub',
            'area' => 'config',
            'xtype' => 'textfield',
            'value' => $value,
        ]);
        $row->storeName = 'systemSettings';
        $row->modx = $modx;
        $modx->systemSettings[] = $row;

        return $row;
    }

    public function test_a_fresh_install_creates_a_32_byte_key(): void
    {
        $modx = new InstallModx();
        self::invokeScript($modx, xPDOTransport::ACTION_INSTALL);

        $row = self::setting($modx);
        self::assertNotNull($row);
        $value = (string)$row->get('value');
        $decoded = base64_decode($value, true);
        self::assertIsString($decoded);
        self::assertSame(32, strlen($decoded));
    }

    public function test_the_setting_row_has_the_right_namespace_and_area(): void
    {
        $modx = new InstallModx();
        self::invokeScript($modx, xPDOTransport::ACTION_INSTALL);

        $row = self::setting($modx);
        self::assertSame(self::KEY, $row->get('key'));
        self::assertSame('activitypub', $row->get('namespace'));
        self::assertSame('config', $row->get('area'));
        self::assertSame('textfield', $row->get('xtype'));
        self::assertGreaterThan(0, (int)$row->get('editedon'));
    }

    public function test_a_second_install_run_does_not_replace_the_key(): void
    {
        $modx = new InstallModx();
        self::invokeScript($modx, xPDOTransport::ACTION_INSTALL);
        $first = (string)self::setting($modx)->get('value');

        self::invokeScript($modx, xPDOTransport::ACTION_INSTALL);
        self::assertCount(1, $modx->systemSettings);
        self::assertSame($first, self::setting($modx)->get('value'));
    }

    public function test_an_upgrade_never_overwrites_an_existing_key(): void
    {
        $modx = new InstallModx();
        $existing = base64_encode(random_bytes(32));
        self::seedSetting($modx, $existing);

        self::invokeScript($modx, xPDOTransport::ACTION_UPGRADE);

        self::assertCount(1, $modx->systemSettings);
        self::assertSame($existing, self::setting($modx)->get('value'));
    }

    public function test_an_upgrade_fills_an_empty_key(): void
    {
        $modx = new InstallModx();
        self::seedSetting($modx, '');

        self::invokeScript($modx, xPDOTransport::ACTION_UPGRADE);

        $value = (string)self::setting($modx)->get('value');
        $decoded = base64_decode($value, true);
        self::assertIsString($decoded);
        self::assertSame(32, strlen($decoded));
    }

    public function test_uninstall_leaves_the_key_in_place(): void
    {
        $modx = new InstallModx();
        self::invokeScript($modx, xPDOTransport::ACTION_INSTALL);
        $existing = (string)self::setting($modx)->get('value');

        self::invokeScript($modx, xPDOTransport::ACTION_UNINSTALL);

        self::assertCount(1, $modx->systemSettings);
        self::assertSame($existing, self::setting($modx)->get('value'));
    }

    public function test_uninstall_does_not_create_a_key(): void
    {
        $modx = new InstallModx();

        self::invokeScript($modx, xPDOTransport::ACTION_UNINSTALL);

        self::assertSame([], $modx->systemSettings);
    }

    public function test_two_fresh_installs_generate_different_keys(): void
    {
        $first = new InstallModx();
        $second = new InstallModx();
        self::invokeScript($first, xPDOTransport::ACTION_INSTALL);
        self::invokeScript($second, xPDOTransport::ACTION_INSTALL);

        self::assertNotSame(
            self::setting($first)->get('value'),
            self::setting($second)->get('value')
        );
    }
}

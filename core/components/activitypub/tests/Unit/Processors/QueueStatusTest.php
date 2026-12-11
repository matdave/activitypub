<?php

namespace MatDave\ActivityPub\Tests\Unit\Processors;

use MatDave\ActivityPub\Processors\Queue\GetStatus;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Tests\Support\ConditionModx;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeDelivery;
use MatDave\ActivityPub\Tests\Support\Seeds;
use PHPUnit\Framework\TestCase;

/**
 * The delivery queue health probe and its manager banner.
 *
 * The probe raises stale only for a live pending/sending row at or beyond the
 * 90-minute threshold; dead is the normal terminal outcome and sent is done,
 * so neither may pin a banner. It degrades to queue:false before the table
 * exists, and the manager banner is wired to this exact processor class.
 */
final class QueueStatusTest extends TestCase
{
    private const NOW = 1700000000;

    /**
     * The manager env with the queue table present (unless $installed is
     * false) and the given ap_delivery rows.
     */
    private static function env(array $rows = [], bool $installed = true): ConditionModx
    {
        $modx = new ConditionModx([
            'site_url' => 'https://social.mysite.tld/',
            'core_path' => '/var/www/site/core/',
        ]);
        $modx->user = Seeds::user(1, 'manager');
        if ($installed) {
            $modx->existingTables[] = 'modx_ap_delivery';
        }

        $service = (new \ReflectionClass(Service::class))->newInstanceWithoutConstructor();
        $service->modx = $modx;
        $modx->services->items['activitypub'] = $service;

        foreach ($rows as $row) {
            $delivery = new FakeDelivery($row);
            $delivery->modx = $modx;
            $modx->deliveries[] = $delivery;
        }
        return $modx;
    }

    private static function runProcessor(ConditionModx $modx, ?int $now = self::NOW): array
    {
        $modx->error->reset();
        $processor = GetStatus::getInstance($modx, GetStatus::class);
        $processor->now = $now;
        $response = $processor->run()->response;
        if (is_string($response)) {
            return json_decode($response, true) ?? [];
        }
        return is_array($response) ? $response : [];
    }

    private static function queueStatus(ConditionModx $modx, ?int $now = self::NOW): array
    {
        return self::runProcessor($modx, $now)['object'] ?? [];
    }

    private static function row(string $status, int $age, int $id = 1): array
    {
        return ['id' => $id, 'status' => $status, 'createdon' => self::NOW - $age];
    }

    // --- the 90-minute boundary (docs: a live row that old proves no worker) ---

    public static function boundaryProvider(): array
    {
        return [
            '89 minutes is not stale' => [89 * 60, false],
            '90 minutes is stale' => [90 * 60, true],
            '91 minutes is stale' => [91 * 60, true],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('boundaryProvider')]
    public function test_the_stale_boundary(int $age, bool $stale): void
    {
        $status = self::queueStatus(self::env([self::row('pending', $age)]));
        self::assertSame($stale, $status['stale']);
        self::assertSame($age, $status['oldest']);
    }

    public function test_a_stale_sending_row_also_raises_the_banner(): void
    {
        $status = self::queueStatus(self::env([self::row('sending', 91 * 60)]));
        self::assertTrue($status['stale']);
        self::assertSame(1, $status['pending']);
    }

    // --- terminal states never pin a banner ---------------------------------

    public function test_dead_rows_are_not_stale(): void
    {
        $status = self::queueStatus(self::env([self::row('dead', 365 * 24 * 60)]));
        self::assertFalse($status['stale']);
        self::assertSame(0, $status['pending']);
        self::assertNull($status['oldest']);
    }

    public function test_sent_rows_are_not_stale(): void
    {
        $status = self::queueStatus(self::env([self::row('sent', 365 * 24 * 60)]));
        self::assertFalse($status['stale']);
        self::assertSame(0, $status['pending']);
        self::assertNull($status['oldest']);
    }

    // --- counts and ages ----------------------------------------------------

    public function test_an_empty_queue_is_available_and_not_stale(): void
    {
        $status = self::queueStatus(self::env());
        self::assertTrue($status['queue']);
        self::assertFalse($status['stale']);
        self::assertSame(0, $status['pending']);
        self::assertNull($status['oldest']);
    }

    public function test_pending_counts_live_rows_of_every_age(): void
    {
        $status = self::queueStatus(self::env([
            self::row('pending', 10, 1),
            self::row('sending', 20, 2),
            self::row('pending', 91 * 60, 3),
            self::row('dead', 200 * 60, 4),
            self::row('sent', 300 * 60, 5),
        ]));
        self::assertSame(3, $status['pending']);
        self::assertSame(91 * 60, $status['oldest']);
        self::assertTrue($status['stale']);
    }

    public function test_the_oldest_age_is_the_oldest_live_row(): void
    {
        $status = self::queueStatus(self::env([
            self::row('pending', 60 * 60, 1),
            self::row('sending', 30 * 60, 2),
        ]));
        self::assertSame(60 * 60, $status['oldest']);
        self::assertFalse($status['stale']);
    }

    // --- pre-upgrade installs stay silent -----------------------------------

    public function test_a_missing_table_degrades_neutrally(): void
    {
        $status = self::queueStatus(self::env([self::row('pending', 365 * 24 * 60)], false));
        self::assertFalse($status['queue']);
        self::assertFalse($status['stale']);
        self::assertSame(0, $status['pending']);
        self::assertNull($status['oldest']);
    }

    // --- the login gate and the cron line -----------------------------------

    public function test_an_anonymous_request_is_denied(): void
    {
        $modx = self::env();
        $modx->user = null;
        $response = self::runProcessor($modx);
        self::assertFalse($response['success']);
        self::assertSame('permission_denied_processor', $response['message']);
    }

    public function test_the_cron_line_is_built_from_the_core_path(): void
    {
        $status = self::queueStatus(self::env());
        self::assertSame(
            '*/5 * * * * php /var/www/site/core/components/activitypub/cli/deliver.php',
            $status['cron']
        );
    }

    // --- the manager wiring -------------------------------------------------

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

    public function test_the_banner_widget_is_loaded_before_the_home_panel(): void
    {
        $home = self::read(self::componentRoot() . '/src/Controllers/Home.php');
        $banner = strpos($home, 'mgr/widgets/home/banner.js');
        $panel = strpos($home, 'mgr/widgets/home/panel.js');
        self::assertTrue($banner !== false && $panel !== false && $banner < $panel);
    }

    public function test_the_panel_renders_the_banner_above_the_tabs(): void
    {
        $panel = self::read(self::repoRoot() . '/assets/components/activitypub/js/mgr/widgets/home/panel.js');
        $banner = strpos($panel, "xtype: 'activitypub-queue-banner'");
        $tabs = strpos($panel, "xtype: 'modx-tabs'");
        self::assertTrue($banner !== false && $tabs !== false && $banner < $tabs);
    }

    public function test_the_banner_calls_the_implemented_processor(): void
    {
        self::assertSame('MatDave\\ActivityPub\\Processors\\Queue\\GetStatus', GetStatus::class);
        self::assertTrue(class_exists(GetStatus::class));

        $banner = self::read(self::repoRoot() . '/assets/components/activitypub/js/mgr/widgets/home/banner.js');
        self::assertTrue(str_contains($banner, str_replace('\\', '\\\\', GetStatus::class)));
    }

    public function test_the_banner_stays_hidden_when_the_queue_is_unavailable(): void
    {
        $banner = self::read(self::repoRoot() . '/assets/components/activitypub/js/mgr/widgets/home/banner.js');
        self::assertStringContainsString('if (!status.queue || !status.stale)', $banner);
    }

    public function test_the_banner_encodes_the_dynamic_values(): void
    {
        $banner = self::read(self::repoRoot() . '/assets/components/activitypub/js/mgr/widgets/home/banner.js');
        self::assertStringContainsString('Ext.util.Format.htmlEncode', $banner);
    }

    public function test_the_banner_is_checked_once_without_polling(): void
    {
        $banner = self::read(self::repoRoot() . '/assets/components/activitypub/js/mgr/widgets/home/banner.js');
        self::assertStringContainsString("this.on('afterrender', this.check, this);", $banner);
        self::assertStringNotContainsString('setInterval', $banner);
        self::assertStringNotContainsString('Ext.TaskManager', $banner);
    }

    /** @return array<string, string> the lexicon keys of default.inc.php */
    private static function lexicon(): array
    {
        $lexiconFile = self::componentRoot() . '/lexicon/en/default.inc.php';
        return (static function () use ($lexiconFile): array {
            require $lexiconFile;
            return $_lang;
        })();
    }

    public static function queueLexiconKeysProvider(): array
    {
        return array_map(fn (string $key) => [$key], [
            'activitypub.queue.banner_title',
            'activitypub.queue.banner_message',
            'activitypub.queue.banner_message_one',
            'activitypub.queue.banner_cron',
        ]);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('queueLexiconKeysProvider')]
    public function test_the_queue_lexicon_key_exists(string $key): void
    {
        self::assertArrayHasKey($key, self::lexicon());
    }
}

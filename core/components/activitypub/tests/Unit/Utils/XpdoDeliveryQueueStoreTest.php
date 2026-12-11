<?php

namespace MatDave\ActivityPub\Tests\Unit\Utils;

use MatDave\ActivityPub\Tests\Support\FakeModx;
use MatDave\ActivityPub\Utils\XpdoDeliveryQueueStore;
use PHPUnit\Framework\TestCase;

/**
 * The SQL shape of the xPDO queue store: the table probe, the guarded claim
 * update (the row lock), the release of a cancelled claim and the stale
 * lease sweep. exec() is doubled so the xPDO affected-row contract is
 * asserted without a database.
 */
final class XpdoDeliveryQueueStoreTest extends TestCase
{
    private function env(): array
    {
        $modx = new QueueSqlModx(['site_url' => 'https://social.mysite.tld/']);
        return [$modx, new XpdoDeliveryQueueStore($modx)];
    }

    public function test_is_installed_is_false_without_the_table(): void
    {
        [$modx, $store] = $this->env();
        self::assertFalse($store->isInstalled());
    }

    public function test_is_installed_probes_the_delivery_table(): void
    {
        [$modx, $store] = $this->env();
        $modx->existingTables[] = 'modx_ap_delivery';

        self::assertTrue($store->isInstalled());
    }

    public function test_claim_is_a_guarded_pending_due_update(): void
    {
        [$modx, $store] = $this->env();

        self::assertTrue($store->claim(5, 1000, 1900));

        $sql = (string)$modx->executed[0];
        self::assertStringContainsString('UPDATE `modx_ap_delivery` SET `status` = \'sending\', `lockeduntil` = 1900', $sql);
        self::assertStringContainsString('WHERE `id` = 5 AND `status` = \'pending\' AND `nextattempt` <= 1000', $sql);
    }

    public function test_claim_trusts_the_affected_row_count(): void
    {
        [$modx, $store] = $this->env();
        $modx->affected = 0;

        self::assertFalse($store->claim(5, 1000, 1900));
    }

    public function test_release_only_touches_a_sending_row(): void
    {
        [$modx, $store] = $this->env();

        $store->release(5);

        $sql = (string)$modx->executed[0];
        self::assertStringContainsString('SET `status` = \'pending\', `lockeduntil` = NULL', $sql);
        self::assertStringContainsString("WHERE `id` = 5 AND `status` = 'sending'", $sql);
    }

    public function test_release_stale_sweeps_at_the_cutoff(): void
    {
        [$modx, $store] = $this->env();
        $modx->affected = 3;

        self::assertSame(3, $store->releaseStale(700));

        $sql = (string)$modx->executed[0];
        self::assertStringContainsString("WHERE `status` = 'sending' AND `lockeduntil` <= 700", $sql);
    }

    public function test_prune_is_a_bounded_resolved_delete(): void
    {
        [$modx, $store] = $this->env();
        $modx->affected = 4;

        self::assertSame(4, $store->prune(700, 5));

        $sql = (string)$modx->executed[0];
        self::assertStringContainsString('DELETE FROM `modx_ap_delivery`', $sql);
        self::assertStringContainsString("WHERE `status` IN ('sent', 'dead') AND `createdon` < 700", $sql);
        self::assertStringContainsString('ORDER BY `createdon` ASC LIMIT 5', $sql);
    }

    public function test_prune_trusts_the_affected_count_and_ignores_a_negative_return(): void
    {
        [$modx, $store] = $this->env();
        $modx->affected = false;

        self::assertSame(0, $store->prune(700, 5));
    }

    public function test_prune_without_a_limit_does_not_query(): void
    {
        [$modx, $store] = $this->env();

        self::assertSame(0, $store->prune(700, 0));
        self::assertSame([], $modx->executed);
    }

    public function test_prune_without_the_table_returns_zero(): void
    {
        [$modx, $store] = $this->env();
        $modx->noTable = true;

        self::assertSame(0, $store->prune(700, 5));
        self::assertSame([], $modx->executed);
    }

    public function test_prune_swallows_a_statement_failure(): void
    {
        [$modx, $store] = $this->env();
        $modx->execThrows = true;

        self::assertSame(0, $store->prune(700, 5));
        self::assertSame(1, $modx->logCount(\MODX\Revolution\modX::LOG_LEVEL_WARN, 'unable to prune resolved rows'));
    }
}

/** A FakeModx that records exec() and answers a configurable row count. */
final class QueueSqlModx extends FakeModx
{
    public array $executed = [];
    public int|false $affected = 1;
    public bool $noTable = false;
    public bool $execThrows = false;

    public function getTableName($className, $includeDb = false)
    {
        return $this->noTable ? '' : parent::getTableName($className, $includeDb);
    }

    public function exec($query)
    {
        $this->executed[] = $query;
        if ($this->execThrows) {
            throw new \RuntimeException('statement failed');
        }
        return $this->affected;
    }
}

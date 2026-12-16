<?php

namespace MatDave\ActivityPub\Tests\Unit\Utils;

use MatDave\ActivityPub\Tests\Support\CompilingModx;
use MatDave\ActivityPub\Tests\Support\FakeModx;
use MatDave\ActivityPub\Utils\XpdoCrosspostStore;
use PHPUnit\Framework\TestCase;

/**
 * The SQL shape of the xPDO cross-post store: the due scan hides a live
 * lease, the claim is a guarded update (the row lock), and the stale sweep
 * only clears expired leases. exec() is doubled, so the xPDO affected-row
 * contract is asserted without a database.
 */
final class XpdoCrosspostStoreTest extends TestCase
{
    public function test_the_due_scan_filters_state_due_time_and_the_lease(): void
    {
        $modx = new CompilingModx(['site_url' => 'https://social.mysite.tld/']);
        $store = new XpdoCrosspostStore($modx);

        $store->due(1000, 5);

        $sql = (string)end($modx->compiledQueries);
        self::assertStringContainsString('FROM ap_crosspost', $sql);
        self::assertStringContainsString("`state` IN ('pending','failed')", $sql);
        self::assertStringContainsString("`nextattempt` <= '1000'", $sql);
        self::assertStringContainsString("`lockeduntil` IS NULL OR `Crosspost`.`lockeduntil` <= '1000'", $sql);
        self::assertStringContainsString('LIMIT 5', $sql);
    }

    public function test_claim_is_a_guarded_due_update(): void
    {
        $modx = new CrosspostSqlModx();
        $store = new XpdoCrosspostStore($modx);

        self::assertTrue($store->claim(5, 1000, 1900));

        $sql = (string)$modx->executed[0];
        self::assertStringContainsString('UPDATE `modx_ap_crosspost` SET `lockeduntil` = 1900', $sql);
        self::assertStringContainsString('WHERE `id` = 5', $sql);
        self::assertStringContainsString("`state` IN ('pending', 'failed')", $sql);
        self::assertStringContainsString('`nextattempt` <= 1000', $sql);
        self::assertStringContainsString('(`lockeduntil` IS NULL OR `lockeduntil` <= 1000)', $sql);
    }

    public function test_claim_trusts_the_affected_row_count(): void
    {
        $modx = new CrosspostSqlModx();
        $modx->affected = 0;

        self::assertFalse((new XpdoCrosspostStore($modx))->claim(5, 1000, 1900));
    }

    public function test_release_stale_clears_only_expired_leases(): void
    {
        $modx = new CrosspostSqlModx();
        $modx->affected = 3;

        self::assertSame(3, (new XpdoCrosspostStore($modx))->releaseStale(700));

        $sql = (string)$modx->executed[0];
        self::assertStringContainsString('SET `lockeduntil` = NULL', $sql);
        self::assertStringContainsString('WHERE `lockeduntil` IS NOT NULL AND `lockeduntil` <= 700', $sql);
    }

    public function test_prune_sent_is_a_bounded_state_delete(): void
    {
        $modx = new CrosspostSqlModx();
        $modx->affected = 4;

        self::assertSame(4, (new XpdoCrosspostStore($modx))->pruneSent(700, 5));

        $sql = (string)$modx->executed[0];
        self::assertStringContainsString('DELETE FROM `modx_ap_crosspost`', $sql);
        self::assertStringContainsString("WHERE `state` = 'sent' AND `createdon` < 700", $sql);
        self::assertStringContainsString('ORDER BY `createdon` ASC LIMIT 5', $sql);
        self::assertStringNotContainsString("'pending'", $sql);
        self::assertStringNotContainsString("'failed'", $sql);
        self::assertStringNotContainsString("'dead'", $sql);
    }

    public function test_prune_dead_is_a_bounded_state_delete_with_its_own_cutoff(): void
    {
        $modx = new CrosspostSqlModx();
        $modx->affected = 4;

        self::assertSame(4, (new XpdoCrosspostStore($modx))->pruneDead(800, 5));

        $sql = (string)$modx->executed[0];
        self::assertStringContainsString("WHERE `state` = 'dead' AND `createdon` < 800", $sql);
        self::assertStringContainsString('ORDER BY `createdon` ASC LIMIT 5', $sql);
        self::assertStringNotContainsString("'sent'", $sql);
    }

    public function test_prune_trusts_the_affected_count_and_ignores_a_negative_return(): void
    {
        $modx = new CrosspostSqlModx();
        $modx->affected = false;

        self::assertSame(0, (new XpdoCrosspostStore($modx))->pruneSent(700, 5));
    }

    public function test_prune_without_a_limit_does_not_query(): void
    {
        $modx = new CrosspostSqlModx();

        self::assertSame(0, (new XpdoCrosspostStore($modx))->pruneSent(700, 0));
        self::assertSame(0, (new XpdoCrosspostStore($modx))->pruneDead(700, 0));
        self::assertSame([], $modx->executed);
    }

    public function test_prune_without_the_table_returns_zero(): void
    {
        $modx = new CrosspostSqlModx();
        $modx->noTable = true;

        self::assertSame(0, (new XpdoCrosspostStore($modx))->pruneSent(700, 5));
        self::assertSame(0, (new XpdoCrosspostStore($modx))->pruneDead(700, 5));
        self::assertSame([], $modx->executed);
    }

    public function test_prune_swallows_a_statement_failure_with_a_warning(): void
    {
        $modx = new CrosspostSqlModx();
        $modx->execThrows = true;

        self::assertSame(0, (new XpdoCrosspostStore($modx))->pruneSent(700, 5));
        self::assertSame(1, $modx->logCount(\MODX\Revolution\modX::LOG_LEVEL_WARN, 'unable to prune sent rows'));
        self::assertSame(0, (new XpdoCrosspostStore($modx))->pruneDead(700, 5));
        self::assertSame(1, $modx->logCount(\MODX\Revolution\modX::LOG_LEVEL_WARN, 'unable to prune dead rows'));
    }
}

/** A FakeModx that records exec() and answers a configurable row count. */
final class CrosspostSqlModx extends FakeModx
{
    public array $executed = [];
    public int|false $affected = 1;
    public bool $noTable = false;
    public bool $execThrows = false;

    public function getTableName($className, $includeDb = false)
    {
        return $this->noTable ? '' : parent::getTableName($className, $includeDb);
    }

    public function exec($sql)
    {
        $this->executed[] = $sql;
        if ($this->execThrows) {
            throw new \RuntimeException('statement failed');
        }
        return $this->affected;
    }
}

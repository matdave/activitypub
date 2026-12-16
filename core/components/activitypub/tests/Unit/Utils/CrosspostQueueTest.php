<?php

namespace MatDave\ActivityPub\Tests\Unit\Utils;

use MatDave\ActivityPub\Tests\Support\FakeModx;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActor;
use MatDave\ActivityPub\Tests\Support\MemoryCrosspostStore;
use MatDave\ActivityPub\Utils\CrosspostQueue;
use PHPUnit\Framework\TestCase;

/**
 * The cross-post queue policy: the unique-key idempotent enqueue, the
 * update/delete reuse of the stored Mastodon id, the delivery ladder and the
 * lease. The SQL itself lives in the store and is exercised by the worker
 * tests through the same contract.
 */
final class CrosspostQueueTest extends TestCase
{
    private FakeModx $modx;
    private MemoryCrosspostStore $store;
    private CrosspostQueue $queue;
    private FakeActor $actor;

    protected function setUp(): void
    {
        $this->modx = new FakeModx();
        $this->store = new MemoryCrosspostStore();
        $this->queue = new CrosspostQueue($this->modx, $this->store);
        $this->actor = new FakeActor(['id' => 1, 'username' => 'alice']);
        $this->actor->modx = $this->modx;
    }

    private function createRow(): int
    {
        return (int)$this->queue->enqueue($this->actor, CrosspostQueue::KIND_RESOURCE, 42, CrosspostQueue::ACTION_CREATE);
    }
    public function test_a_create_inserts_one_pending_row(): void
    {
        $id = $this->createRow();

        self::assertGreaterThan(0, $id);
        self::assertCount(1, $this->store->rows);
        self::assertSame('pending', $this->store->rows[$id]['state']);
        self::assertSame('create', $this->store->rows[$id]['action']);
        self::assertSame(42, $this->store->rows[$id]['target']);
    }

    public function test_a_duplicate_create_keeps_one_row(): void
    {
        $first = $this->createRow();
        $second = $this->queue->enqueue($this->actor, CrosspostQueue::KIND_RESOURCE, 42, CrosspostQueue::ACTION_CREATE);

        self::assertNull($second);
        self::assertCount(1, $this->store->rows);
        self::assertArrayHasKey($first, $this->store->rows);
    }

    public function test_an_update_reuses_the_row_and_its_remote_id(): void
    {
        $id = $this->createRow();
        $this->queue->markSent($id, '9001', 'https://mastodon.social/@alice/9001', 200);

        $again = $this->queue->enqueue($this->actor, CrosspostQueue::KIND_RESOURCE, 42, CrosspostQueue::ACTION_UPDATE);

        self::assertSame($id, $again);
        self::assertCount(1, $this->store->rows);
        self::assertSame('update', $this->store->rows[$id]['action']);
        self::assertSame('pending', $this->store->rows[$id]['state']);
        self::assertSame('9001', $this->store->rows[$id]['remoteid']);
    }

    public function test_an_update_without_a_remote_id_goes_dead_with_the_reason(): void
    {
        $id = $this->createRow();
        // the create never reached Mock: the row exists without a remote id
        $this->store->rows[$id]['state'] = 'dead';

        $this->queue->enqueue($this->actor, CrosspostQueue::KIND_RESOURCE, 42, CrosspostQueue::ACTION_UPDATE);

        self::assertSame('dead', $this->store->rows[$id]['state']);
        self::assertSame(CrosspostQueue::REASON_NO_REMOTE, $this->store->rows[$id]['lasterror']);
        self::assertSame(0, $this->store->rows[$id]['nextattempt']);
    }

    public function test_an_update_before_any_create_goes_dead_without_posting(): void
    {
        $id = $this->queue->enqueue($this->actor, CrosspostQueue::KIND_STATUS, 7, CrosspostQueue::ACTION_UPDATE);

        self::assertNotNull($id);
        self::assertSame('dead', $this->store->rows[$id]['state']);
        self::assertSame(CrosspostQueue::REASON_NO_REMOTE, $this->store->rows[$id]['lasterror']);
    }

    public function test_a_delete_with_a_remote_id_becomes_a_delete_job(): void
    {
        $id = $this->createRow();
        $this->queue->markSent($id, '9001', null, 200);

        $again = $this->queue->enqueue($this->actor, CrosspostQueue::KIND_RESOURCE, 42, CrosspostQueue::ACTION_DELETE);

        self::assertSame($id, $again);
        self::assertSame('delete', $this->store->rows[$id]['action']);
        self::assertSame('pending', $this->store->rows[$id]['state']);
        self::assertSame('9001', $this->store->rows[$id]['remoteid']);
    }

    public function test_a_delete_without_a_remote_id_does_nothing(): void
    {
        $id = $this->createRow();
        $this->store->rows[$id]['state'] = 'dead';

        $again = $this->queue->enqueue($this->actor, CrosspostQueue::KIND_RESOURCE, 42, CrosspostQueue::ACTION_DELETE);

        self::assertNull($again);
        self::assertSame('dead', $this->store->rows[$id]['state']);
        self::assertSame('create', $this->store->rows[$id]['action']);
    }

    public function test_a_delete_of_a_post_never_cross_posted_writes_no_row(): void
    {
        self::assertNull($this->queue->enqueue($this->actor, CrosspostQueue::KIND_RESOURCE, 99, CrosspostQueue::ACTION_DELETE));
        self::assertSame([], $this->store->rows);
    }

    public function test_a_completed_delete_frees_the_target_for_a_new_create(): void
    {
        $id = $this->createRow();
        $this->queue->markSent($id, '9001', null, 200);
        $this->queue->enqueue($this->actor, CrosspostQueue::KIND_RESOURCE, 42, CrosspostQueue::ACTION_DELETE);
        $this->queue->markDeleted($id, 200);

        $again = $this->queue->enqueue($this->actor, CrosspostQueue::KIND_RESOURCE, 42, CrosspostQueue::ACTION_CREATE);

        self::assertSame($id, $again);
        self::assertSame('create', $this->store->rows[$id]['action']);
        self::assertSame('pending', $this->store->rows[$id]['state']);
    }

    public function test_the_retry_ladder_ends_dead_after_five_attempts(): void
    {
        $id = $this->createRow();

        $expected = [1 => 60, 2 => 300, 3 => 900, 4 => 3600];
        foreach ($expected as $attempt => $delay) {
            $this->queue->markFailed($id, $attempt, 503, 'server_error', 1000);
            self::assertSame('failed', $this->store->rows[$id]['state'], 'attempt ' . $attempt);
            self::assertSame(1000 + $delay, $this->store->rows[$id]['nextattempt'], 'attempt ' . $attempt);
        }

        $this->queue->markFailed($id, 5, 503, 'server_error', 1000);
        self::assertSame('dead', $this->store->rows[$id]['state']);
        self::assertSame(0, $this->store->rows[$id]['nextattempt']);
        self::assertSame(5, $this->store->rows[$id]['attempts']);
    }

    public function test_a_429_sets_nextattempt_from_retry_after(): void
    {
        $id = $this->createRow();

        $this->queue->markRateLimited($id, 429, 120, 1000);

        self::assertSame('failed', $this->store->rows[$id]['state']);
        self::assertSame(1120, $this->store->rows[$id]['nextattempt']);
        self::assertSame(0, $this->store->rows[$id]['attempts']);
    }

    public function test_a_422_is_dead_immediately(): void
    {
        $id = $this->createRow();

        $outcomes = $this->queue->drain(10, null, static fn(): array => [
            'ok' => false,
            'status' => 422,
            'dead' => true,
            'error' => CrosspostQueue::REASON_REJECTED,
        ]);

        self::assertSame('dead', $outcomes[$id]['state']);
        self::assertSame('dead', $this->store->rows[$id]['state']);
        self::assertSame(CrosspostQueue::REASON_REJECTED, $this->store->rows[$id]['lasterror']);
        self::assertSame(0, $this->store->rows[$id]['attempts']);
    }

    public function test_claim_due_honours_the_store_verdict(): void
    {
        $id = $this->createRow();
        $this->store->claimFails = true;
        $now = time();

        self::assertSame([], $this->queue->claimDue(10, $now));
        self::assertSame([[$id, $now]], $this->store->claims);
        self::assertNull($this->store->rows[$id]['lockeduntil']);
    }

    public function test_release_stale_clears_an_expired_lease(): void
    {
        $id = $this->createRow();
        $this->queue->claimDue(10, time());
        self::assertNotNull($this->store->rows[$id]['lockeduntil']);

        self::assertSame(1, $this->queue->releaseStale(CrosspostQueue::LEASE_TIMEOUT, time() + CrosspostQueue::LEASE_TIMEOUT + 1));
        self::assertNull($this->store->rows[$id]['lockeduntil']);
    }

    public function test_an_expired_budget_claims_and_sends_nothing(): void
    {
        $first = $this->createRow();
        $second = (int)$this->queue->enqueue($this->actor, CrosspostQueue::KIND_STATUS, 5, CrosspostQueue::ACTION_CREATE);

        $sent = [];
        $outcomes = $this->queue->drain(10, microtime(true), function (array $row) use (&$sent): array {
            $sent[] = (int)$row['id'];
            return ['ok' => true, 'status' => 200];
        });

        self::assertSame([], $sent);
        self::assertSame([], $outcomes);
        self::assertNull($this->store->rows[$first]['lockeduntil']);
        self::assertNull($this->store->rows[$second]['lockeduntil']);
    }

    // --- retention pruning ----------------------------------------------

    private function queueWith(array $settings): CrosspostQueue
    {
        return new CrosspostQueue(new FakeModx($settings), $this->store);
    }

    private function row(string $state, int $createdon, int $target = 1): int
    {
        return (int)$this->store->insert([
            'actor' => 1,
            'service' => CrosspostQueue::SERVICE_MASTODON,
            'kind' => CrosspostQueue::KIND_RESOURCE,
            'target' => $target,
            'state' => $state,
            'createdon' => $createdon,
        ]);
    }

    public function test_prune_deletes_old_sent_and_dead_rows_by_their_own_windows(): void
    {
        $queue = $this->queueWith([
            'activitypub.crosspost_retention_days' => 1,
            'activitypub.crosspost_dead_retention_days' => 1,
        ]);
        $now = 1_000_000;
        $old = $now - 86_400 - 1;
        $recent = $now - 86_400 + 1;

        $oldSent = $this->row('sent', $old, 1);
        $oldDead = $this->row('dead', $old, 2);
        $recentSent = $this->row('sent', $recent, 3);
        $recentDead = $this->row('dead', $recent, 4);

        self::assertSame(2, $queue->prune($now));

        self::assertArrayNotHasKey($oldSent, $this->store->rows);
        self::assertArrayNotHasKey($oldDead, $this->store->rows);
        self::assertArrayHasKey($recentSent, $this->store->rows);
        self::assertArrayHasKey($recentDead, $this->store->rows);
    }

    public function test_pending_and_failed_rows_are_never_pruned_whatever_their_age(): void
    {
        $queue = $this->queueWith([
            'activitypub.crosspost_retention_days' => 1,
            'activitypub.crosspost_dead_retention_days' => 1,
        ]);
        $pending = $this->row('pending', 0, 1);
        $failed = $this->row('failed', 0, 2);

        self::assertSame(0, $queue->prune(10_000_000));
        self::assertArrayHasKey($pending, $this->store->rows);
        self::assertArrayHasKey($failed, $this->store->rows);
    }

    public function test_sent_retention_zero_keeps_sent_rows_while_dead_still_prunes(): void
    {
        $queue = $this->queueWith([
            'activitypub.crosspost_retention_days' => 0,
            'activitypub.crosspost_dead_retention_days' => 1,
        ]);
        $sent = $this->row('sent', 0, 1);
        $dead = $this->row('dead', 0, 2);

        self::assertSame(1, $queue->prune(10_000_000));
        self::assertArrayHasKey($sent, $this->store->rows);
        self::assertArrayNotHasKey($dead, $this->store->rows);
    }

    public function test_dead_retention_zero_keeps_dead_rows_while_sent_still_prunes(): void
    {
        $queue = $this->queueWith([
            'activitypub.crosspost_retention_days' => 1,
            'activitypub.crosspost_dead_retention_days' => 0,
        ]);
        $sent = $this->row('sent', 0, 1);
        $dead = $this->row('dead', 0, 2);

        self::assertSame(1, $queue->prune(10_000_000));
        self::assertArrayNotHasKey($sent, $this->store->rows);
        self::assertArrayHasKey($dead, $this->store->rows);
    }

    public function test_each_category_uses_its_own_cutoff(): void
    {
        $queue = $this->queueWith([
            'activitypub.crosspost_retention_days' => 30,
            'activitypub.crosspost_dead_retention_days' => 1,
        ]);
        $now = 10 * 86_400;
        $fiveDaysOld = $now - 5 * 86_400;

        $sent = $this->row('sent', $fiveDaysOld, 1);
        $dead = $this->row('dead', $fiveDaysOld, 2);

        self::assertSame(1, $queue->prune($now));
        self::assertArrayHasKey($sent, $this->store->rows);
        self::assertArrayNotHasKey($dead, $this->store->rows);
    }

    public function test_blank_retention_falls_back_to_the_documented_defaults(): void
    {
        self::assertSame(365, CrosspostQueue::DEFAULT_SENT_RETENTION_DAYS);
        self::assertSame(30, CrosspostQueue::DEFAULT_DEAD_RETENTION_DAYS);
        self::assertSame(500, CrosspostQueue::DEFAULT_PRUNE_BATCH);

        $queue = $this->queueWith([
            'activitypub.crosspost_retention_days' => '',
            'activitypub.crosspost_dead_retention_days' => '',
        ]);
        $now = 400 * 86_400;

        $oldSent = $this->row('sent', $now - 400 * 86_400, 1);
        $recentSent = $this->row('sent', $now - 100 * 86_400, 2);
        $oldDead = $this->row('dead', $now - 31 * 86_400, 3);
        $recentDead = $this->row('dead', $now - 20 * 86_400, 4);

        self::assertSame(2, $queue->prune($now));
        self::assertArrayNotHasKey($oldSent, $this->store->rows);
        self::assertArrayHasKey($recentSent, $this->store->rows);
        self::assertArrayNotHasKey($oldDead, $this->store->rows);
        self::assertArrayHasKey($recentDead, $this->store->rows);
    }

    public function test_non_positive_batch_falls_back_to_the_default(): void
    {
        $queue = $this->queueWith([
            'activitypub.crosspost_retention_days' => 1,
            'activitypub.crosspost_prune_batch' => 0,
        ]);
        foreach (range(1, CrosspostQueue::DEFAULT_PRUNE_BATCH + 10) as $n) {
            $this->row('sent', 0, $n);
        }

        self::assertSame(CrosspostQueue::DEFAULT_PRUNE_BATCH, $queue->prune(10_000_000));
        self::assertCount(10, $this->store->rows);
    }

    public function test_the_batch_size_bounds_each_run(): void
    {
        $queue = $this->queueWith([
            'activitypub.crosspost_retention_days' => 1,
            'activitypub.crosspost_prune_batch' => 2,
        ]);
        foreach (range(1, 5) as $n) {
            $this->row('sent', 0, $n);
        }

        self::assertSame(2, $queue->prune(10_000_000));
        self::assertCount(3, $this->store->rows);
        self::assertSame(2, $queue->prune(10_000_000));
        self::assertCount(1, $this->store->rows);
        self::assertSame(1, $queue->prune(10_000_000));
        self::assertCount(0, $this->store->rows);
    }

    public function test_the_batch_size_bounds_each_category_per_run(): void
    {
        $queue = $this->queueWith([
            'activitypub.crosspost_retention_days' => 1,
            'activitypub.crosspost_dead_retention_days' => 1,
            'activitypub.crosspost_prune_batch' => 2,
        ]);
        foreach (range(1, 5) as $n) {
            $this->row('sent', 0, $n);
            $this->row('dead', 0, $n + 10);
        }

        self::assertSame(4, $queue->prune(10_000_000));
        self::assertCount(6, $this->store->rows);
        self::assertSame(4, $queue->prune(10_000_000));
        self::assertCount(2, $this->store->rows);
        self::assertSame(2, $queue->prune(10_000_000));
        self::assertCount(0, $this->store->rows);
    }

    public function test_prune_keeps_a_row_exactly_at_the_cutoff(): void
    {
        $queue = $this->queueWith(['activitypub.crosspost_retention_days' => 1]);
        $now = 1_000_000;
        $id = $this->row('sent', $now - 86_400);

        self::assertSame(0, $queue->prune($now));
        self::assertArrayHasKey($id, $this->store->rows);
    }

    public function test_prune_is_zero_without_the_table(): void
    {
        $queue = $this->queueWith(['activitypub.crosspost_retention_days' => 1]);
        $this->store->installed = false;
        $id = $this->row('sent', 0);

        self::assertSame(0, $queue->prune(10_000_000));
        self::assertArrayHasKey($id, $this->store->rows);
    }

    public function test_pruning_a_sent_row_ends_edit_propagation_with_no_remote(): void
    {
        $queue = $this->queueWith([
            'activitypub.crosspost_retention_days' => 1,
            'activitypub.crosspost_dead_retention_days' => 1,
        ]);
        $id = $this->createRow();
        $this->queue->markSent($id, '9001', 'https://mastodon.social/@alice/9001', 200);
        $this->store->rows[$id]['createdon'] = 0;

        $now = 1_000_000;
        self::assertSame(1, $queue->prune($now));
        self::assertArrayNotHasKey($id, $this->store->rows);

        $again = $queue->enqueue($this->actor, CrosspostQueue::KIND_RESOURCE, 42, CrosspostQueue::ACTION_UPDATE);

        self::assertNotNull($again);
        self::assertArrayNotHasKey($id, $this->store->rows);
        self::assertSame('dead', $this->store->rows[$again]['state']);
        self::assertSame(CrosspostQueue::REASON_NO_REMOTE, $this->store->rows[$again]['lasterror']);
        self::assertSame(42, $this->store->rows[$again]['target']);
    }

    public function test_the_prune_settings_are_declared_with_the_documented_defaults(): void
    {
        $yaml = (string)file_get_contents(dirname(__DIR__, 6) . '/_build/gpm.yaml');
        self::assertStringContainsString("- key: crosspost_retention_days\n      value: '365'", $yaml);
        self::assertStringContainsString("- key: crosspost_dead_retention_days\n      value: '30'", $yaml);
        self::assertStringContainsString("- key: crosspost_prune_batch\n      value: '500'", $yaml);
    }
}

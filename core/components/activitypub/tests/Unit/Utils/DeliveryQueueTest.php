<?php

namespace MatDave\ActivityPub\Tests\Unit\Utils;

use MatDave\ActivityPub\Tests\Support\Keys;
use MatDave\ActivityPub\Tests\Support\MemoryDeliveryQueueStore;
use MatDave\ActivityPub\Tests\Support\Seeds;
use MatDave\ActivityPub\Utils\DeliveryQueue;
use PHPUnit\Framework\TestCase;

/**
 * The queue policy without HTTP: one row per inbox with a frozen payload,
 * the duplicate-enqueue guard, the claim lock, the backoff schedule, the
 * dead-after-five rule and stale lease recovery. The store is the in-memory
 * double, so every assertion is deterministic.
 */
final class DeliveryQueueTest extends TestCase
{
    private const OWNER = 'https://social.mysite.tld/activitypub/users/alice';

    private function env(array $config = []): array
    {
        $modx = Seeds::modx($config);
        $actor = Seeds::actor($modx, Keys::generate(), 'alice', 1);
        $modx->actors[] = $actor;
        $store = new MemoryDeliveryQueueStore();
        $queue = new DeliveryQueue($modx, $store);
        return [$modx, $actor, $store, $queue];
    }

    private function doc(): array
    {
        return [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'id' => self::OWNER . '/posts/7/activity',
            'type' => 'Create',
            'actor' => self::OWNER,
            'to' => ['https://www.w3.org/ns/activitystreams#Public'],
            'object' => ['id' => self::OWNER . '/posts/7', 'type' => 'Note', 'content' => 'hello'],
        ];
    }

    // --- enqueue ---------------------------------------------------------

    public function test_enqueue_one_row_per_inbox(): void
    {
        [, , $store, $queue] = $this->env();
        $count = $queue->enqueue(1, self::OWNER, self::OWNER . '#main-key', $this->doc(), [
            'https://a.test/inbox' => 'https://a.test/u1',
            'https://b.test/inbox' => 'https://b.test/u2',
        ], 7);

        self::assertSame(2, $count);
        self::assertSame(
            ['https://a.test/inbox', 'https://b.test/inbox'],
            array_map(static fn(array $row): string => (string)$row['inbox'], array_values($store->rows)),
        );
    }

    public function test_enqueue_payload_is_identical_for_every_row(): void
    {
        [, , $store, $queue] = $this->env();
        $queue->enqueueWithIds(1, $this->doc(), [
            'https://a.test/inbox' => 'https://a.test/u1',
            'https://b.test/inbox' => 'https://b.test/u2',
        ], 7);

        $payloads = array_map(static fn(array $row): string => (string)$row['payload'], array_values($store->rows));
        self::assertCount(2, $payloads);
        self::assertSame($payloads[0], $payloads[1]);
        self::assertSame(json_encode($this->doc()), $payloads[0]);
    }

    public function test_enqueue_payload_stays_frozen_after_the_document_mutates(): void
    {
        [, , $store, $queue] = $this->env();
        $doc = $this->doc();
        $queue->enqueueWithIds(1, $doc, ['https://a.test/inbox' => 'https://a.test/u1'], 7);
        $doc['object']['content'] = 'edited later';

        $sent = '';
        $queue->drain(10, null, static function (array $row) use (&$sent): array {
            $sent = (string)$row['payload'];
            return ['ok' => true, 'status' => 202, 'error' => null];
        });

        self::assertSame(json_encode($this->doc()), $sent);
        self::assertStringNotContainsString('edited later', (string)$store->rows[1]['payload']);
    }

    public function test_duplicate_enqueue_does_not_add_a_second_row(): void
    {
        [, , $store, $queue] = $this->env();
        $targets = ['https://a.test/inbox' => 'https://a.test/u1'];
        $queue->enqueue(1, self::OWNER, '', $this->doc(), $targets, 7);
        $queue->enqueue(1, self::OWNER, '', $this->doc(), $targets, 7);

        self::assertCount(1, $store->rows);
    }

    public function test_different_activities_for_the_same_inbox_are_distinct_rows(): void
    {
        [, , $store, $queue] = $this->env();
        $targets = ['https://a.test/inbox' => 'https://a.test/u1'];
        $queue->enqueue(1, self::OWNER, '', $this->doc(), $targets, 7);
        $queue->enqueue(1, self::OWNER, '', $this->doc(), $targets, 8);

        self::assertCount(2, $store->rows);
    }

    public function test_enqueue_without_an_actor_writes_nothing(): void
    {
        [, , $store, $queue] = $this->env();
        $count = $queue->enqueue(99, self::OWNER, '', $this->doc(), ['https://a.test/inbox' => 'https://a.test/u1'], 7);

        self::assertSame(0, $count);
        self::assertSame([], $store->rows);
    }

    public function test_enqueue_reports_an_unwritable_store(): void
    {
        [, , $store, $queue] = $this->env();
        $store->insertFails = true;

        self::assertNull($queue->enqueueWithIds(1, $this->doc(), ['https://a.test/inbox' => 'https://a.test/u1'], 7));
        self::assertSame(0, $queue->enqueue(1, self::OWNER, '', $this->doc(), ['https://a.test/inbox' => 'https://a.test/u1'], 7));
    }

    private function docOfEncodedSize(int $bytes): array
    {
        $doc = $this->doc();
        $doc['object']['content'] = '';
        $base = strlen((string)json_encode($doc));
        $doc['object']['content'] = str_repeat('a', $bytes - $base);
        self::assertSame($bytes, strlen((string)json_encode($doc)));
        return $doc;
    }

    public function test_payload_just_under_the_limit_is_queued(): void
    {
        [$modx, , $store] = $this->env();
        $queue = new class($modx, $store) extends DeliveryQueue {
            public const MAX_QUEUED_PAYLOAD_BYTES = 2048;
        };

        $rows = $queue->enqueueWithIds(1, $this->docOfEncodedSize(2047), ['https://a.test/inbox' => 'https://a.test/u1'], 7);

        self::assertIsArray($rows);
        self::assertCount(1, $rows);
        self::assertCount(1, $store->rows);
    }

    public function test_payload_over_the_limit_is_rejected_with_a_sized_warning(): void
    {
        [$modx, , $store] = $this->env();
        $queue = new class($modx, $store) extends DeliveryQueue {
            public const MAX_QUEUED_PAYLOAD_BYTES = 2048;
        };

        $rows = $queue->enqueueWithIds(1, $this->docOfEncodedSize(2049), ['https://a.test/inbox' => 'https://a.test/u1'], 7);

        self::assertNull($rows);
        self::assertSame([], $store->rows);
        self::assertSame(1, $modx->logCount(\MODX\Revolution\modX::LOG_LEVEL_WARN, 'encoded activity is 2049 bytes'));
        self::assertSame(1, $modx->logCount(\MODX\Revolution\modX::LOG_LEVEL_WARN, '2048-byte queue limit'));
    }

    // --- claim -----------------------------------------------------------

    public function test_claim_due_skips_rows_that_are_not_due(): void
    {
        [, , $store, $queue] = $this->env();
        $store->insert(['inbox' => 'https://a.test/inbox', 'status' => 'pending', 'nextattempt' => 1000]);
        $store->insert(['inbox' => 'https://b.test/inbox', 'status' => 'pending', 'nextattempt' => 2000]);

        $claimed = $queue->claimDue(10, 1500);

        self::assertCount(1, $claimed);
        self::assertSame('https://a.test/inbox', $claimed[0]['inbox']);
    }

    public function test_two_sequential_claims_are_disjoint(): void
    {
        [, , $store, $queue] = $this->env();
        $store->insert(['inbox' => 'https://a.test/inbox', 'status' => 'pending', 'nextattempt' => 100]);
        $store->insert(['inbox' => 'https://b.test/inbox', 'status' => 'pending', 'nextattempt' => 100]);

        $first = $queue->claimDue(1, 1000);
        $second = $queue->claimDue(1, 1000);

        self::assertCount(1, $first);
        self::assertCount(1, $second);
        self::assertNotSame((int)$first[0]['id'], (int)$second[0]['id']);
        self::assertSame('sending', (string)$store->rows[(int)$first[0]['id']]['status']);
    }

    public function test_claim_due_honours_the_store_verdict(): void
    {
        [, , $store, $queue] = $this->env();
        $store->insert(['inbox' => 'https://a.test/inbox', 'status' => 'pending', 'nextattempt' => 100]);
        $store->claimFails = true;

        self::assertSame([], $queue->claimDue(10, 1000));
    }

    // --- backoff and dead ------------------------------------------------

    public function test_backoff_schedule_offsets(): void
    {
        [, , $store, $queue] = $this->env();
        $now = 10000;
        $delays = [1 => 60, 2 => 300, 3 => 900, 4 => 3600];

        foreach ($delays as $attempt => $delay) {
            $id = $store->insert(['inbox' => 'https://a.test/inbox', 'status' => 'sending', 'attempts' => $attempt - 1]);
            $queue->markFailed($id, $attempt, 500, 'HTTP status 500', $now);

            self::assertSame('pending', (string)$store->rows[$id]['status']);
            self::assertSame($attempt, (int)$store->rows[$id]['attempts']);
            self::assertSame($now + $delay, (int)$store->rows[$id]['nextattempt'], 'attempt ' . $attempt);
        }
    }

    public function test_fifth_attempt_marks_the_row_dead(): void
    {
        [, , $store, $queue] = $this->env();
        $id = $store->insert(['inbox' => 'https://a.test/inbox', 'status' => 'sending', 'attempts' => 4]);

        $queue->markFailed($id, 5, 500, 'HTTP status 500', 10000);

        self::assertSame('dead', (string)$store->rows[$id]['status']);
        self::assertSame(5, (int)$store->rows[$id]['attempts']);
        self::assertSame(0, (int)$store->rows[$id]['nextattempt']);
    }

    // --- drain -----------------------------------------------------------

    public function test_drain_marks_a_successful_row_sent(): void
    {
        [, , $store, $queue] = $this->env();
        $id = $store->insert(['inbox' => 'https://a.test/inbox', 'status' => 'pending', 'nextattempt' => 0]);

        $outcomes = $queue->drain(10, null, static fn(): array => ['ok' => true, 'status' => 202, 'error' => null]);

        self::assertSame('sent', $outcomes[$id]['state']);
        self::assertSame('sent', (string)$store->rows[$id]['status']);
        self::assertSame(202, (int)$store->rows[$id]['laststatus']);
        self::assertNull($store->rows[$id]['lockeduntil']);
    }

    public function test_drain_schedules_a_failure_with_the_http_status(): void
    {
        [, , $store, $queue] = $this->env();
        $id = $store->insert(['inbox' => 'https://a.test/inbox', 'status' => 'pending', 'nextattempt' => 0]);

        $outcomes = $queue->drain(10, null, static fn(): array => ['ok' => false, 'status' => 500, 'error' => 'HTTP status 500']);

        self::assertSame('failed', $outcomes[$id]['state']);
        self::assertSame('pending', (string)$store->rows[$id]['status']);
        self::assertSame(1, (int)$store->rows[$id]['attempts']);
        self::assertSame(500, (int)$store->rows[$id]['laststatus']);
        self::assertSame('HTTP status 500', (string)$store->rows[$id]['lasterror']);
    }

    public function test_drain_marks_the_fifth_failure_dead(): void
    {
        [, , $store, $queue] = $this->env();
        $id = $store->insert(['inbox' => 'https://a.test/inbox', 'status' => 'pending', 'attempts' => 4, 'nextattempt' => 0]);

        $outcomes = $queue->drain(10, null, static fn(): array => ['ok' => false, 'status' => 503, 'error' => 'HTTP status 503']);

        self::assertSame('dead', $outcomes[$id]['state']);
        self::assertSame('dead', (string)$store->rows[$id]['status']);
        self::assertSame(5, (int)$store->rows[$id]['attempts']);
    }

    public function test_drain_does_not_resend_a_sent_row(): void
    {
        [, , $store, $queue] = $this->env();
        $store->insert(['inbox' => 'https://a.test/inbox', 'status' => 'pending', 'nextattempt' => 0]);
        $send = static fn(): array => ['ok' => true, 'status' => 202, 'error' => null];

        self::assertCount(1, $queue->drain(10, null, $send));
        self::assertSame([], $queue->drain(10, null, $send));
    }

    public function test_drain_releases_rows_it_cannot_reach_before_the_deadline(): void
    {
        [, , $store, $queue] = $this->env();
        $first = $store->insert(['inbox' => 'https://a.test/inbox', 'status' => 'pending', 'nextattempt' => 0]);
        $second = $store->insert(['inbox' => 'https://b.test/inbox', 'status' => 'pending', 'nextattempt' => 0]);

        $outcomes = $queue->drain(2, microtime(true) + 0.1, static function (): array {
            usleep(150000);
            return ['ok' => true, 'status' => 202, 'error' => null];
        });

        self::assertSame('sent', $outcomes[$first]['state']);
        self::assertSame('skipped', $outcomes[$second]['state']);
        self::assertSame('pending', (string)$store->rows[$second]['status']);
        self::assertNull($store->rows[$second]['lockeduntil']);
    }

    public function test_drain_with_an_expired_deadline_claims_nothing(): void
    {
        [, , $store, $queue] = $this->env();
        $id = $store->insert(['inbox' => 'https://a.test/inbox', 'status' => 'pending', 'nextattempt' => 0]);

        self::assertSame([], $queue->drain(10, microtime(true) - 1, static fn(): array => ['ok' => true, 'status' => 202, 'error' => null]));
        self::assertSame('pending', (string)$store->rows[$id]['status']);
        self::assertSame(0, (int)$store->rows[$id]['nextattempt']);
    }

    // --- stale lease -----------------------------------------------------

    public function test_release_stale_reclaims_a_crashed_claim(): void
    {
        [, , $store, $queue] = $this->env();
        $id = $store->insert(['inbox' => 'https://a.test/inbox', 'status' => 'pending', 'nextattempt' => 500]);
        $queue->claimDue(1, 1000);
        self::assertSame('sending', (string)$store->rows[$id]['status']);

        $released = $queue->releaseStale(DeliveryQueue::LEASE_TIMEOUT, 1000 + DeliveryQueue::LEASE_TIMEOUT + 1);

        self::assertSame(1, $released);
        self::assertSame('pending', (string)$store->rows[$id]['status']);
        self::assertSame(500, (int)$store->rows[$id]['nextattempt']);
        self::assertCount(1, $queue->claimDue(1, 1000 + DeliveryQueue::LEASE_TIMEOUT + 2));
    }

    public function test_release_stale_keeps_a_fresh_lease(): void
    {
        [, , $store, $queue] = $this->env();
        $id = $store->insert(['inbox' => 'https://a.test/inbox', 'status' => 'sending', 'lockeduntil' => 1500]);

        self::assertSame(0, $queue->releaseStale(300, 1100));
        self::assertSame('sending', (string)$store->rows[$id]['status']);
    }

    // --- retention pruning ----------------------------------------------

    public function test_prune_deletes_old_sent_and_dead_rows_only(): void
    {
        [$modx, , $store] = $this->env(['activitypub.delivery_retention_days' => 1]);
        $queue = new DeliveryQueue($modx, $store);
        $now = 1_000_000;
        $old = $now - 86_400 - 1;
        $recent = $now - 86_400 + 1;

        $oldSent = $store->insert(['inbox' => 'https://a.test/inbox', 'status' => 'sent', 'createdon' => $old]);
        $oldDead = $store->insert(['inbox' => 'https://b.test/inbox', 'status' => 'dead', 'createdon' => $old]);
        $oldPending = $store->insert(['inbox' => 'https://c.test/inbox', 'status' => 'pending', 'createdon' => $old, 'nextattempt' => 0]);
        $oldSending = $store->insert(['inbox' => 'https://d.test/inbox', 'status' => 'sending', 'createdon' => $old, 'lockeduntil' => $now + 100]);
        $recentSent = $store->insert(['inbox' => 'https://e.test/inbox', 'status' => 'sent', 'createdon' => $recent]);

        self::assertSame(2, $queue->prune($now));

        self::assertArrayNotHasKey($oldSent, $store->rows);
        self::assertArrayNotHasKey($oldDead, $store->rows);
        self::assertArrayHasKey($oldPending, $store->rows);
        self::assertArrayHasKey($oldSending, $store->rows);
        self::assertArrayHasKey($recentSent, $store->rows);
        self::assertCount(3, $store->rows);
    }

    public function test_prune_keeps_a_row_exactly_at_the_cutoff(): void
    {
        [$modx, , $store] = $this->env(['activitypub.delivery_retention_days' => 1]);
        $queue = new DeliveryQueue($modx, $store);
        $now = 1_000_000;
        $cutoff = $now - 86_400;

        $id = $store->insert(['status' => 'sent', 'createdon' => $cutoff]);

        self::assertSame(0, $queue->prune($now));
        self::assertArrayHasKey($id, $store->rows);
    }

    public function test_retention_zero_disables_pruning(): void
    {
        [$modx, , $store] = $this->env(['activitypub.delivery_retention_days' => 0]);
        $queue = new DeliveryQueue($modx, $store);
        $id = $store->insert(['status' => 'sent', 'createdon' => 0]);

        self::assertSame(0, $queue->prune(10_000_000));
        self::assertArrayHasKey($id, $store->rows);
    }

    public function test_blank_retention_falls_back_to_thirty_days(): void
    {
        [$modx, , $store] = $this->env(['activitypub.delivery_retention_days' => '']);
        $queue = new DeliveryQueue($modx, $store);
        $now = 40 * 86_400 + 1000;

        $old = $store->insert(['status' => 'sent', 'createdon' => $now - 40 * 86_400]);
        $recent = $store->insert(['status' => 'sent', 'createdon' => $now - 20 * 86_400]);

        self::assertSame(1, $queue->prune($now));
        self::assertArrayNotHasKey($old, $store->rows);
        self::assertArrayHasKey($recent, $store->rows);
    }

    public function test_blank_batch_falls_back_to_the_default(): void
    {
        [$modx, , $store] = $this->env([
            'activitypub.delivery_retention_days' => 1,
            'activitypub.delivery_prune_batch' => '',
        ]);
        $queue = new DeliveryQueue($modx, $store);
        $extra = 10;
        foreach (range(1, DeliveryQueue::DEFAULT_PRUNE_BATCH + $extra) as $n) {
            $store->insert(['inbox' => 'https://' . $n . '.test/inbox', 'status' => 'sent', 'createdon' => 0]);
        }

        self::assertSame(DeliveryQueue::DEFAULT_PRUNE_BATCH, $queue->prune(1_000_000));
        self::assertCount($extra, $store->rows);
    }

    public function test_the_batch_size_bounds_each_run(): void
    {
        [$modx, , $store] = $this->env([
            'activitypub.delivery_retention_days' => 1,
            'activitypub.delivery_prune_batch' => 2,
        ]);
        $queue = new DeliveryQueue($modx, $store);
        $now = 1_000_000;
        foreach (range(1, 5) as $n) {
            $store->insert(['inbox' => 'https://' . $n . '.test/inbox', 'status' => 'sent', 'createdon' => 0]);
        }

        self::assertSame(2, $queue->prune($now));
        self::assertCount(3, $store->rows);
        self::assertSame(2, $queue->prune($now));
        self::assertCount(1, $store->rows);
        self::assertSame(1, $queue->prune($now));
        self::assertCount(0, $store->rows);
    }

    public function test_prune_is_zero_without_the_table(): void
    {
        [, , $store, $queue] = $this->env(['activitypub.delivery_retention_days' => 1]);
        $store->installed = false;
        $store->insert(['status' => 'sent', 'createdon' => 0]);

        self::assertSame(0, $queue->prune(10_000_000));
        self::assertCount(1, $store->rows);
    }

    public function test_prune_falls_back_to_the_documented_defaults(): void
    {
        self::assertSame(30, DeliveryQueue::DEFAULT_RETENTION_DAYS);
        self::assertSame(500, DeliveryQueue::DEFAULT_PRUNE_BATCH);

        [$modx, , $store] = $this->env();
        $queue = new DeliveryQueue($modx, $store);
        $now = 30 * 86_400 + 100;
        $old = $store->insert(['status' => 'sent', 'createdon' => 0]);
        $recent = $store->insert(['status' => 'sent', 'createdon' => $now - 100]);

        self::assertSame(1, $queue->prune($now));
        self::assertArrayNotHasKey($old, $store->rows);
        self::assertArrayHasKey($recent, $store->rows);

        $yaml = (string)file_get_contents(dirname(__DIR__, 6) . '/_build/gpm.yaml');
        self::assertStringContainsString("- key: delivery_retention_days\n      value: '30'", $yaml);
        self::assertStringContainsString("- key: delivery_prune_batch\n      value: '500'", $yaml);
    }

    // --- artifacts -------------------------------------------------------

    public function test_schema_declares_the_ap_delivery_table(): void
    {
        $schema = file_get_contents(dirname(__DIR__, 3) . '/schema/activitypub.mysql.schema.xml');
        self::assertStringContainsString('class="Delivery" table="ap_delivery"', (string)$schema);
        self::assertStringContainsString('alias="activity_inbox_recipient"', (string)$schema);
    }

    public function test_the_queue_payload_limit_matches_mediumtext(): void
    {
        self::assertSame(16777215, DeliveryQueue::MAX_QUEUED_PAYLOAD_BYTES);
    }

    public function test_gpm_yaml_lists_the_delivery_model(): void
    {
        $yaml = file_get_contents(dirname(__DIR__, 6) . '/_build/gpm.yaml');
        self::assertStringContainsString('MatDave\\ActivityPub\\Model\\Delivery', (string)$yaml);
    }

    public function test_metadata_lists_the_delivery_class(): void
    {
        $metadata = file_get_contents(dirname(__DIR__, 3) . '/src/Model/metadata.mysql.php');
        self::assertStringContainsString('MatDave\\\\ActivityPub\\\\Model\\\\Delivery', (string)$metadata);
        self::assertTrue(class_exists(\MatDave\ActivityPub\Model\mysql\Delivery::class));
    }
}

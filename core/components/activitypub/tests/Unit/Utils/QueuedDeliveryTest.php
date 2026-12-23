<?php

namespace MatDave\ActivityPub\Tests\Unit\Utils;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActivity;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeFollower;
use MatDave\ActivityPub\Tests\Support\Http;
use MatDave\ActivityPub\Tests\Support\Keys;
use MatDave\ActivityPub\Tests\Support\MemoryDeliveryQueueStore;
use MatDave\ActivityPub\Tests\Support\RequestLog;
use MatDave\ActivityPub\Tests\Support\Seeds;
use MatDave\ActivityPub\Utils\Delivery;
use MatDave\ActivityPub\Utils\DeliveryQueue;
use PHPUnit\Framework\TestCase;

/**
 * The queued publish path and the in-process worker harness: the immediate
 * drain inside the publish budget, failures left pending for
 * processQueue(), the frozen payload, the actor-missing rule, stale lease
 * recovery and the pre-install fallback to the synchronous send.
 */
final class QueuedDeliveryTest extends TestCase
{
    private const OWNER = 'https://social.mysite.tld/activitypub/users/alice';
    private const FAKE_PEM = "-----BEGIN PUBLIC KEY-----\nDUMMY\n-----END PUBLIC KEY-----";

    private function env(array $responses, array $config = []): array
    {
        $log = new RequestLog();
        $modx = Seeds::modx($config);
        $actor = Seeds::actor($modx, Keys::generate(), 'alice', 1);
        $modx->actors[] = $actor;
        $store = new MemoryDeliveryQueueStore();
        $queue = new DeliveryQueue($modx, $store);
        $delivery = new Delivery($modx, Http::client($responses, $log), $config);
        $delivery->setQueue($queue);
        return [$modx, $actor, $store, $queue, $delivery, $log];
    }

    private function addFollower($modx, string $uri): void
    {
        $row = new FakeFollower(['actor' => 1, 'user' => $uri, 'approved' => 1, 'createdon' => 100]);
        $row->modx = $modx;
        $modx->followers[] = $row;
    }

    private function activityRow($modx): FakeActivity
    {
        $row = new FakeActivity(['id' => 7, 'action' => 'Create', 'type' => 'Note', 'resource' => 42, 'actor' => 1, 'createdon' => 500]);
        $row->modx = $modx;
        return $row;
    }

    private function followerDoc(string $uri): Response
    {
        return Http::jsonResponse(Seeds::remoteActorDoc($uri, $uri . '/inbox', self::FAKE_PEM));
    }

    // --- publish drain ---------------------------------------------------

    public function test_publish_drains_the_queue_and_keeps_the_result_shape(): void
    {
        $uri = 'https://a.test/u1';
        [$modx, $actor, $store, , $delivery] = $this->env([$this->followerDoc($uri), new Response(202)]);
        $this->addFollower($modx, $uri);

        $results = $delivery->deliver($this->activityRow($modx), $actor);

        self::assertSame(
            [$uri . '/inbox' => ['ok' => true, 'status' => 202, 'error' => null]],
            $results,
        );
        self::assertCount(1, $store->rows);
        self::assertSame('sent', (string)$store->rows[1]['status']);
        self::assertSame(7, (int)$store->rows[1]['activity']);
        self::assertSame($uri, (string)$store->rows[1]['recipient']);
    }

    public function test_publish_marks_a_failed_post_for_retry(): void
    {
        $uri = 'https://a.test/u1';
        [$modx, $actor, $store, , $delivery] = $this->env([$this->followerDoc($uri), new Response(500)]);
        $this->addFollower($modx, $uri);

        $results = $delivery->deliver($this->activityRow($modx), $actor);

        self::assertSame(['ok' => false, 'status' => 500, 'error' => 'HTTP status 500'], $results[$uri . '/inbox']);
        self::assertSame('pending', (string)$store->rows[1]['status']);
        self::assertSame(1, (int)$store->rows[1]['attempts']);
        self::assertSame(500, (int)$store->rows[1]['laststatus']);
        self::assertSame('HTTP status 500', (string)$store->rows[1]['lasterror']);
        self::assertGreaterThan(0, (int)$store->rows[1]['nextattempt']);
    }

    public function test_worker_retries_the_frozen_payload_of_a_failed_publish(): void
    {
        $uri = 'https://a.test/u1';
        [$modx, $actor, $store, , $delivery, $log] = $this->env([
            $this->followerDoc($uri),
            new Response(500),
            new Response(202),
        ]);
        $this->addFollower($modx, $uri);

        $delivery->deliver($this->activityRow($modx), $actor);
        $frozen = (string)$store->rows[1]['payload'];
        $firstBody = (string)$log->posts()[0]->getBody();
        $store->rows[1]['nextattempt'] = time() - 1;

        $summary = $delivery->processQueue(10);

        self::assertSame(1, $summary['sent']);
        self::assertSame('sent', (string)$store->rows[1]['status']);
        self::assertSame($frozen, (string)$log->posts()[1]->getBody());
        self::assertSame($firstBody, (string)$log->posts()[1]->getBody());
    }

    public function test_approval_mode_pauses_queued_post_delivery(): void
    {
        $uri = 'https://a.test/u1';
        [$modx, $actor, $store, , $delivery, $log] = $this->env([
            $this->followerDoc($uri), new Response(500), new Response(202),
        ]);
        $this->addFollower($modx, $uri);
        $row = $this->activityRow($modx);
        $modx->activities[] = $row;
        $delivery->deliver($row, $actor);
        $store->rows[1]['nextattempt'] = time() - 1;
        $attempts = (int)$store->rows[1]['attempts'];
        $modx->config['activitypub.require_approval'] = true;

        // queued before approval mode: the row has no approved snapshot
        $summary = $delivery->processQueue();

        self::assertSame(0, $summary['claimed']);
        self::assertSame('pending', $store->rows[1]['status']);
        self::assertSame($attempts, (int)$store->rows[1]['attempts']);
        self::assertCount(1, $log->posts());
    }

    public function test_approval_mode_sends_a_queued_delivery_of_the_approved_snapshot(): void
    {
        $uri = 'https://a.test/u1';
        [$modx, $actor, $store, , $delivery, $log] = $this->env([
            $this->followerDoc($uri), new Response(500), new Response(202),
        ]);
        $this->addFollower($modx, $uri);
        $modx->config['activitypub.require_approval'] = true;
        $row = $this->activityRow($modx);
        $modx->activities[] = $row;
        $live = (new \MatDave\ActivityPub\Utils\ActivityBuilder($modx))->buildLiveActivity($row, 'https://social.mysite.tld/activitypub/users/alice');
        unset($live['object']['replies'], $live['object']['likes'], $live['object']['shares']);
        $row->set('snapshot', json_encode(['activity' => $live, 'audience' => 'public', 'crosspost' => null]));
        $row->set('approved', 1);

        $delivery->deliver($row, $actor);
        $store->rows[1]['nextattempt'] = time() - 1;
        $summary = $delivery->processQueue();

        self::assertSame(1, $summary['sent']);
        self::assertSame((string)$log->posts()[0]->getBody(), (string)$log->posts()[1]->getBody());
    }

    public function test_approval_mode_holds_a_queued_document_that_differs_from_the_snapshot(): void
    {
        $uri = 'https://a.test/u1';
        [$modx, $actor, $store, , $delivery, $log] = $this->env([
            $this->followerDoc($uri), new Response(500), new Response(202),
        ]);
        $this->addFollower($modx, $uri);
        $row = $this->activityRow($modx);
        $modx->activities[] = $row;
        $delivery->deliver($row, $actor);
        $store->rows[1]['nextattempt'] = time() - 1;

        // approval switched on afterwards, and a different version approved
        $modx->config['activitypub.require_approval'] = true;
        $row->set('snapshot', json_encode([
            'activity' => ['type' => 'Create', 'object' => ['id' => 'x', 'type' => 'Note', 'content' => 'the reviewed text']],
            'audience' => 'public',
            'crosspost' => null,
        ]));

        $summary = $delivery->processQueue();

        self::assertSame(0, $summary['claimed']);
        self::assertSame('pending', $store->rows[1]['status']);
        self::assertCount(1, $log->posts());
    }

    public function test_retry_sends_the_document_built_before_the_resource_changed(): void
    {
        $uri = 'https://a.test/u1';
        [$modx, $actor, $store, , $delivery, $log] = $this->env([
            $this->followerDoc($uri),
            new Response(500),
            new Response(202),
        ]);
        $this->addFollower($modx, $uri);
        Seeds::addResourceRow($modx, 42, ['content' => 'ORIGINAL', 'pagetitle' => 'Hello', 'publishedon' => 1000]);
        $activity = $this->activityRow($modx);
        $activity->pinnedContent = 'ORIGINAL';
        $activity->set('to', json_encode([\MatDave\ActivityPub\Utils\ActivityBuilder::PUBLIC_AUDIENCE]));
        $activity->set('cc', json_encode(['https://social.mysite.tld/activitypub/users/alice/followers']));

        $delivery->deliver($activity, $actor);
        $activity->pinnedContent = 'EDITED LATER';
        $store->rows[1]['nextattempt'] = time() - 1;

        $delivery->processQueue(10);

        $retried = json_decode((string)$log->posts()[1]->getBody(), true);
        self::assertSame('ORIGINAL', $retried['object']['content']);
        self::assertStringNotContainsString('EDITED LATER', (string)$log->posts()[1]->getBody());
    }

    public function test_publish_keeps_an_unresolved_recipient_under_its_uri(): void
    {
        $uri = 'https://dead.test/u1';
        [$modx, $actor, $store, , $delivery] = $this->env([
            new ConnectException('cURL error 28: timed out', new Request('GET', $uri)),
        ]);
        $this->addFollower($modx, $uri);

        $results = $delivery->deliver($this->activityRow($modx), $actor);

        self::assertSame([$uri => ['ok' => false, 'status' => null, 'error' => 'actor unreachable']], $results);
        self::assertSame([], $store->rows);
    }

    public function test_publish_reports_a_row_the_drain_could_not_claim_as_skipped(): void
    {
        $uri = 'https://a.test/u1';
        [$modx, $actor, $store, , $delivery] = $this->env([$this->followerDoc($uri)]);
        $this->addFollower($modx, $uri);
        $store->claimFails = true;

        $results = $delivery->deliver($this->activityRow($modx), $actor);

        self::assertSame(['ok' => false, 'status' => null, 'error' => 'delivery budget exceeded'], $results[$uri . '/inbox']);
        self::assertSame('pending', (string)$store->rows[1]['status']);
        self::assertSame(0, (int)$store->rows[1]['attempts']);
        self::assertSame(1, $modx->logCount(\MODX\Revolution\modX::LOG_LEVEL_WARN, 'queued for retry'));
    }

    public function test_publish_uses_the_synchronous_path_before_the_queue_is_installed(): void
    {
        $uri = 'https://a.test/u1';
        [$modx, $actor, $store, , $delivery, $log] = $this->env([$this->followerDoc($uri), new Response(202)]);
        $this->addFollower($modx, $uri);
        $store->installed = false;

        $results = $delivery->deliver($this->activityRow($modx), $actor);

        self::assertSame(['ok' => true, 'status' => 202, 'error' => null], $results[$uri . '/inbox']);
        self::assertSame([], $store->rows);
        self::assertCount(1, $log->posts());
    }

    public function test_publish_falls_back_to_a_direct_send_when_the_queue_insert_fails(): void
    {
        $uri = 'https://a.test/u1';
        [$modx, $actor, $store, , $delivery, $log] = $this->env([$this->followerDoc($uri), new Response(202)]);
        $this->addFollower($modx, $uri);
        $store->insertFails = true;

        $results = $delivery->deliver($this->activityRow($modx), $actor);

        self::assertSame(['ok' => true, 'status' => 202, 'error' => null], $results[$uri . '/inbox']);
        self::assertSame([], $store->rows);
        self::assertCount(1, $log->posts());
    }

    public function test_publish_falls_back_to_a_direct_send_for_an_oversized_payload(): void
    {
        $uri = 'https://a.test/u1';
        [$modx, $actor, $store, , $delivery, $log] = $this->env([$this->followerDoc($uri), new Response(202)]);
        $this->addFollower($modx, $uri);
        $queue = new class($modx, $store) extends DeliveryQueue {
            public const MAX_QUEUED_PAYLOAD_BYTES = 2048;
        };
        $delivery->setQueue($queue);
        $doc = $this->docOfEncodedSize($uri, 2049);

        $results = $delivery->deliver($this->activityRow($modx), $actor, $doc);

        self::assertSame(['ok' => true, 'status' => 202, 'error' => null], $results[$uri . '/inbox']);
        self::assertSame([], $store->rows);
        self::assertCount(1, $log->posts());
        self::assertSame(1, $modx->logCount(\MODX\Revolution\modX::LOG_LEVEL_WARN, 'encoded activity is 2049 bytes'));
        self::assertSame(1, $modx->logCount(\MODX\Revolution\modX::LOG_LEVEL_WARN, '2048-byte queue limit'));
    }

    // --- worker ----------------------------------------------------------

    public function test_process_queue_on_an_empty_queue_is_clean(): void
    {
        [, , , , $delivery] = $this->env([]);

        $summary = $delivery->processQueue(50);

        self::assertSame(
            ['installed' => true, 'released' => 0, 'claimed' => 0, 'sent' => 0, 'failed' => 0, 'dead' => 0, 'skipped' => 0],
            $summary,
        );
    }

    public function test_process_queue_sends_a_pending_row(): void
    {
        $uri = 'https://a.test/u1';
        [, , $store, $queue, $delivery, $log] = $this->env([new Response(202)]);
        $queue->enqueueWithIds(1, $this->doc($uri), [$uri . '/inbox' => $uri], 7);

        $summary = $delivery->processQueue(50);

        self::assertSame(1, $summary['claimed']);
        self::assertSame(1, $summary['sent']);
        self::assertSame('sent', (string)$store->rows[1]['status']);
        self::assertSame($uri . '/inbox', (string)$log->posts()[0]->getUri());
    }

    public function test_process_queue_does_not_resend_a_sent_row(): void
    {
        $uri = 'https://a.test/u1';
        [, , , $queue, $delivery, $log] = $this->env([new Response(202)]);
        $queue->enqueueWithIds(1, $this->doc($uri), [$uri . '/inbox' => $uri], 7);
        $delivery->processQueue(50);

        $summary = $delivery->processQueue(50);

        self::assertSame(0, $summary['claimed']);
        self::assertCount(1, $log->posts());
    }

    public function test_process_queue_marks_an_actorless_row_dead(): void
    {
        $uri = 'https://a.test/u1';
        [$modx, , $store, $queue, $delivery] = $this->env([]);
        $queue->enqueueWithIds(1, $this->doc($uri), [$uri . '/inbox' => $uri], 7);
        $modx->actors = [];

        $summary = $delivery->processQueue(50);

        self::assertSame(1, $summary['dead']);
        self::assertSame('dead', (string)$store->rows[1]['status']);
        self::assertSame('actor missing', (string)$store->rows[1]['lasterror']);
    }

    public function test_process_queue_releases_a_stale_lease_and_sends(): void
    {
        $uri = 'https://a.test/u1';
        [, , $store, $queue, $delivery] = $this->env([new Response(202)]);
        $queue->enqueueWithIds(1, $this->doc($uri), [$uri . '/inbox' => $uri], 7);
        $queue->claimDue(1, time());
        $store->rows[1]['lockeduntil'] = time() - DeliveryQueue::LEASE_TIMEOUT - 10;

        $summary = $delivery->processQueue(50);

        self::assertSame(1, $summary['released']);
        self::assertSame(1, $summary['sent']);
        self::assertSame('sent', (string)$store->rows[1]['status']);
    }

    // --- single inbox ----------------------------------------------------

    public function test_deliver_to_inbox_uses_the_queue(): void
    {
        [, $actor, $store, , $delivery, $log] = $this->env([new Response(202)]);
        $uri = 'https://a.test/u1';

        $result = $delivery->deliverToInbox($uri . '/inbox', $this->doc($uri), $actor);

        self::assertSame(['ok' => true, 'status' => 202, 'error' => null], $result);
        self::assertCount(1, $store->rows);
        self::assertSame('sent', (string)$store->rows[1]['status']);
        self::assertNull($store->rows[1]['activity']);
        self::assertCount(1, $log->posts());
    }

    public function test_deliver_to_inbox_keeps_a_failure_for_the_worker(): void
    {
        [, $actor, $store, , $delivery] = $this->env([new Response(500)]);
        $uri = 'https://a.test/u1';

        $result = $delivery->deliverToInbox($uri . '/inbox', $this->doc($uri), $actor);

        self::assertSame(['ok' => false, 'status' => 500, 'error' => 'HTTP status 500'], $result);
        self::assertSame('pending', (string)$store->rows[1]['status']);
        self::assertSame(1, (int)$store->rows[1]['attempts']);
    }

    public function test_deliver_to_inbox_records_a_404_for_retry(): void
    {
        [, $actor, $store, , $delivery] = $this->env([new Response(404)]);
        $uri = 'https://a.test/u1';

        $delivery->deliverToInbox($uri . '/inbox', $this->doc($uri), $actor);

        self::assertSame(404, (int)$store->rows[1]['laststatus']);
        self::assertSame('HTTP status 404', (string)$store->rows[1]['lasterror']);
        self::assertSame('pending', (string)$store->rows[1]['status']);
    }

    private function docOfEncodedSize(string $uri, int $bytes): array
    {
        $doc = $this->doc($uri);
        $doc['to'] = [$uri];
        $doc['object'] = '';
        $base = strlen((string)json_encode($doc));
        $doc['object'] = str_repeat('a', $bytes - $base);
        self::assertSame($bytes, strlen((string)json_encode($doc)));
        return $doc;
    }

    private function doc(string $uri): array
    {
        return [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'id' => self::OWNER . '#likes/' . md5($uri),
            'type' => 'Like',
            'actor' => self::OWNER,
            'object' => $uri,
        ];
    }
}

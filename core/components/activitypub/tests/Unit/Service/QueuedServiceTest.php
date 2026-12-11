<?php

namespace MatDave\ActivityPub\Tests\Unit\Service;

use GuzzleHttp\Psr7\Response;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeFollower;
use MatDave\ActivityPub\Tests\Support\Http;
use MatDave\ActivityPub\Tests\Support\Keys;
use MatDave\ActivityPub\Tests\Support\MemoryDeliveryQueueStore;
use MatDave\ActivityPub\Tests\Support\Seeds;
use MatDave\ActivityPub\Utils\Delivery;
use MatDave\ActivityPub\Utils\DeliveryQueue;
use MatDave\ActivityPub\Utils\RemoteObject;
use PHPUnit\Framework\TestCase;

/**
 * The service interactions that go through deliverToInbox() and the fanout
 * deliver(): a Like, an Announce and an Accept are enqueued and drained, so
 * their failed POST is retried instead of dropped. The public result shape
 * of the service is unchanged.
 */
final class QueuedServiceTest extends TestCase
{
    private const BOB = 'https://remote.example/users/bob';
    private const BOB_INBOX = 'https://remote.example/inbox';
    private const POST = 'https://remote.example/users/bob/posts/101';
    private const FAKE_PEM = "-----BEGIN PUBLIC KEY-----\nDUMMY\n-----END PUBLIC KEY-----";

    private function env(array $responses): array
    {
        $log = new \MatDave\ActivityPub\Tests\Support\RequestLog();
        $modx = Seeds::modx(['activitypub.attribution' => 'site', 'activitypub.site_user' => 1]);
        $keys = Keys::generate();
        $actor = Seeds::actor($modx, $keys, 'alice', 1);
        $modx->actors[] = $actor;
        $store = new MemoryDeliveryQueueStore();
        $queue = new DeliveryQueue($modx, $store);
        $client = Http::client($responses, $log);
        $delivery = new Delivery($modx, $client);
        $delivery->setQueue($queue);
        $svc = (new \ReflectionClass(Service::class))->newInstanceWithoutConstructor();
        $svc->modx = $modx;
        $svc->setDelivery($delivery);
        $svc->setRemoteObject(new RemoteObject($modx, $client));
        return [$modx, $actor, $svc, $store, $log];
    }

    private function remoteObjectDoc(): array
    {
        return [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'id' => self::POST,
            'type' => 'Note',
            'attributedTo' => self::BOB,
            'content' => 'a remote post',
        ];
    }

    public function test_send_like_is_queued_and_sent(): void
    {
        [, $actor, $svc, $store, $log] = $this->env([
            Http::jsonResponse($this->remoteObjectDoc()),
            Http::jsonResponse(Seeds::remoteActorDoc(self::BOB, self::BOB_INBOX, self::FAKE_PEM)),
            new Response(202),
        ]);

        $result = $svc->sendLike($actor, self::POST);

        self::assertSame(['ok' => true, 'status' => 202, 'error' => null], $result);
        self::assertCount(1, $store->rows);
        self::assertSame('sent', (string)$store->rows[1]['status']);
        self::assertNull($store->rows[1]['activity']);
        self::assertSame(self::BOB, (string)$store->rows[1]['recipient']);
        self::assertSame(self::BOB_INBOX, (string)$log->posts()[0]->getUri());
    }

    public function test_failed_like_is_retried_and_not_recorded(): void
    {
        [$modx, $actor, $svc, $store] = $this->env([
            Http::jsonResponse($this->remoteObjectDoc()),
            Http::jsonResponse(Seeds::remoteActorDoc(self::BOB, self::BOB_INBOX, self::FAKE_PEM)),
            new Response(500),
        ]);

        $result = $svc->sendLike($actor, self::POST);

        self::assertSame(['ok' => false, 'status' => 500, 'error' => 'remote_unreachable'], $result);
        self::assertSame(0, count($modx->outbounds));
        self::assertSame('pending', (string)$store->rows[1]['status']);
        self::assertSame(self::BOB_INBOX, (string)$store->rows[1]['inbox']);
    }

    public function test_send_announce_enqueues_one_row_per_inbox(): void
    {
        [$modx, $actor, $svc, $store] = $this->env([
            Http::jsonResponse($this->remoteObjectDoc()),
            Http::jsonResponse(Seeds::remoteActorDoc(self::BOB, self::BOB_INBOX, self::FAKE_PEM)),
            Http::jsonResponse(Seeds::remoteActorDoc('https://mastodon.test/users/m1', 'https://mastodon.test/users/m1/inbox', self::FAKE_PEM)),
            new Response(202),
            new Response(202),
        ]);
        $follower = new FakeFollower(['actor' => 1, 'user' => 'https://mastodon.test/users/m1', 'approved' => 1, 'createdon' => 100]);
        $follower->modx = $modx;
        $modx->followers[] = $follower;

        $result = $svc->sendAnnounce($actor, self::POST);

        self::assertTrue($result['ok']);
        self::assertCount(2, $store->rows);
        self::assertSame(
            ['sent', 'sent'],
            array_map(static fn(array $row): string => (string)$row['status'], array_values($store->rows)),
        );
        self::assertSame(1, count($modx->outbounds));
    }

    public function test_accept_follower_is_queued(): void
    {
        [$modx, $actor, $svc, $store] = $this->env([
            Http::jsonResponse(Seeds::remoteActorDoc('https://a.test/u1', 'https://a.test/u1/inbox', self::FAKE_PEM)),
            new Response(202),
        ]);
        $follower = new FakeFollower(['actor' => 1, 'user' => 'https://a.test/u1', 'approved' => 1, 'createdon' => 100]);
        $follower->modx = $modx;

        $result = $svc->acceptFollower($follower, $actor);

        self::assertSame(['ok' => true, 'status' => 202, 'error' => null], $result);
        self::assertCount(1, $store->rows);
        self::assertSame('sent', (string)$store->rows[1]['status']);
        self::assertSame('https://a.test/u1', (string)$store->rows[1]['recipient']);
        self::assertSame('https://a.test/u1/inbox', (string)$store->rows[1]['inbox']);
    }

    public function test_failed_accept_is_queued_for_retry(): void
    {
        [$modx, $actor, $svc, $store] = $this->env([
            Http::jsonResponse(Seeds::remoteActorDoc('https://a.test/u1', 'https://a.test/u1/inbox', self::FAKE_PEM)),
            new Response(503),
        ]);
        $follower = new FakeFollower(['actor' => 1, 'user' => 'https://a.test/u1', 'approved' => 1, 'createdon' => 100]);
        $follower->modx = $modx;

        $result = $svc->acceptFollower($follower, $actor);

        self::assertFalse($result['ok']);
        self::assertSame(503, $result['status']);
        self::assertSame('pending', (string)$store->rows[1]['status']);
        self::assertSame(503, (int)$store->rows[1]['laststatus']);
    }
}

<?php

namespace MatDave\ActivityPub\Tests\Unit\Processors;

use MatDave\ActivityPub\Processors\Follower\Remove as FollowerRemove;
use MatDave\ActivityPub\Processors\Follower\RemoveMultiple as FollowerRemoveMultiple;
use MatDave\ActivityPub\Processors\Inbound\Remove as InboundRemove;
use MatDave\ActivityPub\Processors\Inbound\RemoveMultiple as InboundRemoveMultiple;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Tests\Support\ConditionModx;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActor;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeFollower;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeInbound;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeNotification;
use MatDave\ActivityPub\Tests\Support\Seeds;
use PHPUnit\Framework\TestCase;

/**
 * Notification cleanup on manager removals and actor purge: removing an
 * inbound row deletes the notification referencing it, removing a follower
 * row (pending or approved) deletes its follow notification, deleting a
 * remote actor removes notifications by source, and purging a soft-deleted
 * actor removes its recipient notifications while the soft delete keeps them.
 */
final class NotificationCleanupTest extends TestCase
{
    private static function env(): ConditionModx
    {
        $modx = new ConditionModx(['site_url' => Seeds::SITE_URL]);
        $modx->user = Seeds::user(1, 'manager');
        return $modx;
    }

    private static function addInbound(ConditionModx $modx, int $id): FakeInbound
    {
        $row = new FakeInbound(['id' => $id, 'actor' => 'https://remote.example/bob', 'type' => 'Like', 'payload' => '{}']);
        $row->modx = $modx;
        $modx->inbounds[] = $row;
        return $row;
    }

    private static function addFollower(ConditionModx $modx, int $id, int $actor, string $user, int $approved = 1): FakeFollower
    {
        $row = new FakeFollower(['id' => $id, 'actor' => $actor, 'user' => $user, 'approved' => $approved]);
        $row->modx = $modx;
        $modx->followers[] = $row;
        return $row;
    }

    private static function addNotification(ConditionModx $modx, int $actor, string $type, string $source, ?int $inbound = null): FakeNotification
    {
        $row = new FakeNotification([
            'actor' => $actor,
            'type' => $type,
            'source' => $source,
            'target' => 'https://social.mysite.tld/activitypub/users/alice/posts/7',
            'inbound' => $inbound,
        ]);
        $row->modx = $modx;
        $modx->notifications[] = $row;
        return $row;
    }

    private static function addActor(ConditionModx $modx, int $id, int $user = 1, string $username = 'alice'): FakeActor
    {
        $actor = new FakeActor(['id' => $id, 'user' => $user, 'username' => $username]);
        $actor->modx = $modx;
        $modx->actors[] = $actor;
        return $actor;
    }

    private static function runProcessor(ConditionModx $modx, string $class, array $props = []): array
    {
        $modx->error->reset();
        $response = $class::getInstance($modx, $class, $props)->run()->response;
        if (is_string($response)) {
            return json_decode($response, true) ?? [];
        }
        return is_array($response) ? $response : [];
    }

    private static function service(ConditionModx $modx): Service
    {
        $svc = (new \ReflectionClass(Service::class))->newInstanceWithoutConstructor();
        $svc->modx = $modx;
        $modx->services->items['activitypub'] = $svc;
        return $svc;
    }

    public function test_inbound_remove_deletes_the_referencing_notification_only(): void
    {
        $modx = self::env();
        self::addInbound($modx, 1);
        self::addInbound($modx, 2);
        self::addNotification($modx, 1, 'like', 'https://remote.example/bob', 1);
        self::addNotification($modx, 1, 'share', 'https://remote.example/carol', 2);

        $response = self::runProcessor($modx, InboundRemove::class, ['id' => 1]);

        self::assertTrue($response['success']);
        self::assertCount(1, $modx->inbounds);
        $left = array_values($modx->notifications);
        self::assertCount(1, $left);
        self::assertSame(2, (int)$left[0]->get('inbound'));
    }

    public function test_inbound_remove_multiple_deletes_every_referencing_notification(): void
    {
        $modx = self::env();
        self::addInbound($modx, 1);
        self::addInbound($modx, 2);
        self::addNotification($modx, 1, 'like', 'https://remote.example/bob', 1);
        self::addNotification($modx, 1, 'reply', 'https://remote.example/carol', 2);

        $response = self::runProcessor($modx, InboundRemoveMultiple::class, ['inbounds' => '1,2']);

        self::assertTrue($response['success']);
        self::assertSame([], $modx->inbounds);
        self::assertSame([], $modx->notifications);
    }

    public function test_follower_remove_deletes_the_follow_notification_for_that_actor_and_source(): void
    {
        $modx = self::env();
        self::addFollower($modx, 5, 1, 'https://remote.example/bob', 0);
        self::addFollower($modx, 6, 2, 'https://remote.example/bob', 1);
        self::addNotification($modx, 1, 'follow', 'https://remote.example/bob');
        self::addNotification($modx, 2, 'follow', 'https://remote.example/bob');
        self::addNotification($modx, 1, 'like', 'https://remote.example/bob', 9);

        $response = self::runProcessor($modx, FollowerRemove::class, ['id' => 5]);

        self::assertTrue($response['success']);
        $followers = array_values($modx->followers);
        self::assertCount(1, $followers);
        self::assertSame(2, (int)$followers[0]->get('actor'));
        $left = array_values(array_map(fn ($row) => $row->get('actor') . ':' . $row->get('type'), $modx->notifications));
        sort($left);
        self::assertSame(['1:like', '2:follow'], $left);
    }

    public function test_follower_remove_multiple_deletes_each_follow_notification(): void
    {
        $modx = self::env();
        self::addFollower($modx, 5, 1, 'https://remote.example/bob', 1);
        self::addFollower($modx, 6, 1, 'https://remote.example/carol', 1);
        self::addNotification($modx, 1, 'follow', 'https://remote.example/bob');
        self::addNotification($modx, 1, 'follow', 'https://remote.example/carol');

        $response = self::runProcessor($modx, FollowerRemoveMultiple::class, ['followers' => '5,6']);

        self::assertTrue($response['success']);
        self::assertSame([], $modx->followers);
        self::assertSame([], $modx->notifications);
    }

    public function test_soft_delete_keeps_the_actors_notifications_and_purge_removes_them(): void
    {
        $modx = self::env();
        $actor = self::addActor($modx, 1);
        self::addActor($modx, 2, 2, 'dave');
        self::addNotification($modx, 1, 'like', 'https://remote.example/bob', 1);
        self::addNotification($modx, 2, 'like', 'https://remote.example/bob', 2);
        $svc = self::service($modx);

        $svc->deleteActor($actor);
        self::assertTrue($actor->isDeleted());
        self::assertCount(2, $modx->notifications);

        self::assertSame(1, $svc->purgeDeletedActors());
        $left = array_values($modx->notifications);
        self::assertCount(1, $left);
        self::assertSame(2, (int)$left[0]->get('actor'));
        self::assertCount(1, $modx->actors);
    }
}

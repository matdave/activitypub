<?php

namespace MatDave\ActivityPub\Tests\Unit\Api;

use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use MatDave\ActivityPub\Api\Configuration;
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Inbox;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActivity;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeCacheManager;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeFactory;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeFollower;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeNotification;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeResource;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeStatus;
use MatDave\ActivityPub\Tests\Support\Fakes\QueryApplyingModx;
use MatDave\ActivityPub\Tests\Support\Http;
use MatDave\ActivityPub\Tests\Support\Keys;
use MatDave\ActivityPub\Tests\Support\RequestLog;
use MatDave\ActivityPub\Tests\Support\Seeds;
use MatDave\ActivityPub\Tests\Support\Signature;
use MatDave\ActivityPub\Utils\Notifications;
use Psr\Http\Message\ResponseInterface;
use PHPUnit\Framework\TestCase;

/**
 * The notification rows written by inbox ingest: a Like, reply Create or
 * Announce on a resolved local post notifies that post's owner, redelivery
 * writes no second row, external targets write none, a follow creates one
 * follow notification, and the undo/delete paths remove them.
 */
final class NotificationIngestTest extends TestCase
{
    private const OWNER = 'https://social.mysite.tld/activitypub/users/alice';
    private const OWNER_DAVE = 'https://social.mysite.tld/activitypub/users/dave';
    private const POST7 = self::OWNER . '/posts/7';
    private const POST8 = self::OWNER_DAVE . '/posts/8';
    private const POST9 = self::OWNER . '/posts/9';
    private const BOB = 'https://remote.example/bob';
    private const CAROL = 'https://remote.example/carol';
    private const INBOX_URL = self::OWNER . '/inbox';

    private static function addActivity(QueryApplyingModx $modx, array $data): FakeActivity
    {
        $row = new FakeActivity($data + ['action' => 'Create', 'type' => 'Note', 'public' => 1]);
        $row->modx = $modx;
        $modx->activities[] = $row;
        return $row;
    }

    private static function addNotification(QueryApplyingModx $modx, int $actor, string $type, string $source, string $target = ''): FakeNotification
    {
        $row = new FakeNotification(['actor' => $actor, 'type' => $type, 'source' => $source, 'target' => $target]);
        $row->modx = $modx;
        $modx->notifications[] = $row;
        return $row;
    }

    /**
     * @return array{0: QueryApplyingModx, 1: Inbox}
     */
    private static function env(array $responses = []): array
    {
        $modx = new QueryApplyingModx(['site_url' => Seeds::SITE_URL]);
        $modx->cacheManager = new FakeCacheManager();
        $modx->actors[] = Seeds::actor($modx, Keys::generate(), 'alice', 1);
        $modx->actors[] = Seeds::actor($modx, Keys::generate(), 'dave', 2);
        self::addActivity($modx, ['id' => 7, 'resource' => 42, 'actor' => 1]);
        self::addActivity($modx, ['id' => 8, 'resource' => 43, 'actor' => 2]);
        self::addActivity($modx, ['id' => 9, 'status' => 5, 'resource' => 0, 'actor' => 1]);
        $modx->resources[42] = new FakeResource(['id' => 42, 'pagetitle' => 'P42', 'published' => 1, 'deleted' => 0]);
        $modx->resources[43] = new FakeResource(['id' => 43, 'pagetitle' => 'P43', 'published' => 1, 'deleted' => 0]);
        $status = new FakeStatus(['id' => 5, 'actor' => 1, 'content' => 'hello', 'audience' => 'public']);
        $status->modx = $modx;
        $modx->statuses[5] = $status;

        $inbox = new Inbox(
            $modx,
            new FakeFactory(),
            new Configuration(['base_path_manage' => '/activitypub']),
            Http::client($responses, new RequestLog()),
            new HttpFactory(),
        );
        return [$modx, $inbox];
    }

    private static function bobDoc(array $keys): array
    {
        return Seeds::remoteActorDoc(self::BOB, self::BOB . '/inbox', $keys['public']);
    }

    private static function keyId(string $actor): string
    {
        return $actor . '#main-key';
    }

    private static function post(QueryApplyingModx $modx, Inbox $inbox, array $activity, array $keys, string $alias = 'alice'): ResponseInterface
    {
        return $inbox->post(Signature::inboxRequest(self::INBOX_URL, $activity, self::keyId((string)$activity['actor']), $keys['private'], $alias));
    }

    private static function like(string $actor, string $object): array
    {
        return [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'id' => $actor . '#likes/' . md5($object),
            'type' => 'Like',
            'actor' => $actor,
            'object' => $object,
        ];
    }

    // --- likes, replies, shares -------------------------------------------

    public function test_a_like_on_a_local_post_creates_one_notification_for_its_owner(): void
    {
        $keys = Keys::generate();
        [$modx, $inbox] = self::env([Http::jsonResponse(self::bobDoc($keys))]);
        $response = self::post($modx, $inbox, self::like(self::BOB, self::POST7), $keys);

        self::assertSame(202, $response->getStatusCode());
        self::assertCount(1, $modx->notifications);
        $row = $modx->notifications[0];
        self::assertSame(1, (int)$row->get('actor'));
        self::assertSame('like', $row->get('type'));
        self::assertSame(self::BOB, $row->get('source'));
        self::assertSame(self::POST7, $row->get('target'));
        self::assertSame((int)$modx->inbounds[0]->get('id'), (int)$row->get('inbound'));
    }

    public function test_redelivery_of_the_same_inbound_creates_no_second_notification(): void
    {
        $keys = Keys::generate();
        [$modx, $inbox] = self::env([Http::jsonResponse(self::bobDoc($keys)), Http::jsonResponse(self::bobDoc($keys))]);
        $like = self::like(self::BOB, self::POST7);
        self::post($modx, $inbox, $like, $keys);
        self::post($modx, $inbox, $like, $keys);

        self::assertCount(1, $modx->inbounds);
        self::assertCount(1, $modx->notifications);
    }

    public function test_a_reply_create_creates_a_reply_notification_for_the_post_owner(): void
    {
        $keys = Keys::generate();
        [$modx, $inbox] = self::env([Http::jsonResponse(self::bobDoc($keys))]);
        $reply = [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'id' => self::BOB . '/statuses/101/activity',
            'type' => 'Create',
            'actor' => self::BOB,
            'object' => [
                'id' => self::BOB . '/statuses/101',
                'type' => 'Note',
                'inReplyTo' => self::POST7,
                'content' => 'nice',
            ],
        ];
        self::post($modx, $inbox, $reply, $keys);

        self::assertCount(1, $modx->notifications);
        $row = $modx->notifications[0];
        self::assertSame(1, (int)$row->get('actor'));
        self::assertSame('reply', $row->get('type'));
        self::assertSame(self::BOB, $row->get('source'));
        self::assertSame(self::BOB . '/statuses/101', $row->get('target'));
        self::assertSame((int)$modx->inbounds[0]->get('id'), (int)$row->get('inbound'));
    }

    public function test_held_reply_notification_is_counted_only_after_approval(): void
    {
        $keys = Keys::generate();
        [$modx, $inbox] = self::env([Http::jsonResponse(self::bobDoc($keys))]);
        $modx->config['activitypub.inbound_require_approval'] = true;
        $reply = [
            'id' => self::BOB . '/statuses/101/activity',
            'type' => 'Create',
            'actor' => self::BOB,
            'object' => ['id' => self::BOB . '/statuses/101', 'type' => 'Note', 'inReplyTo' => self::POST7, 'content' => 'hello'],
        ];
        self::assertSame(202, self::post($modx, $inbox, $reply, $keys)->getStatusCode());
        self::assertCount(1, $modx->notifications);
        $notifications = new Notifications($modx);
        self::assertSame(0, $notifications->counts(1)['reply']);
        $modx->inbounds[0]->set('approved', 1);
        self::assertSame(1, $notifications->counts(1)['reply']);
    }

    public function test_an_announce_creates_a_share_notification_for_the_post_owner(): void
    {
        $keys = Keys::generate();
        [$modx, $inbox] = self::env([Http::jsonResponse(self::bobDoc($keys))]);
        $announce = [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'id' => self::BOB . '#boosts/1',
            'type' => 'Announce',
            'actor' => self::BOB,
            'object' => self::POST7,
        ];
        self::post($modx, $inbox, $announce, $keys);

        self::assertCount(1, $modx->notifications);
        self::assertSame('share', $modx->notifications[0]->get('type'));
        self::assertSame(1, (int)$modx->notifications[0]->get('actor'));
    }

    public function test_a_like_on_a_status_notifies_the_status_actor(): void
    {
        $keys = Keys::generate();
        [$modx, $inbox] = self::env([Http::jsonResponse(self::bobDoc($keys))]);
        self::post($modx, $inbox, self::like(self::BOB, self::POST9), $keys);

        self::assertCount(1, $modx->notifications);
        self::assertSame(1, (int)$modx->notifications[0]->get('actor'));
        self::assertSame('like', $modx->notifications[0]->get('type'));
    }

    public function test_an_external_target_creates_no_notification(): void
    {
        $keys = Keys::generate();
        [$modx, $inbox] = self::env([Http::jsonResponse(self::bobDoc($keys))]);
        self::post($modx, $inbox, self::like(self::BOB, 'https://remote.example/notes/1'), $keys);

        self::assertCount(1, $modx->inbounds);
        self::assertSame([], $modx->notifications);
    }

    public function test_a_target_owned_by_another_local_actor_notifies_only_that_actor(): void
    {
        $keys = Keys::generate();
        [$modx, $inbox] = self::env([Http::jsonResponse(self::bobDoc($keys))]);
        self::post($modx, $inbox, self::like(self::BOB, self::POST8), $keys);

        self::assertCount(1, $modx->notifications);
        self::assertSame(2, (int)$modx->notifications[0]->get('actor'));
    }

    public function test_the_owner_is_the_actor_of_the_earliest_create_activity_for_a_resource(): void
    {
        $keys = Keys::generate();
        [$modx, $inbox] = self::env([Http::jsonResponse(self::bobDoc($keys))]);
        // a later Create row of another actor on the same resource is not canonical
        self::addActivity($modx, ['id' => 20, 'resource' => 42, 'actor' => 2, 'createdon' => 900]);
        $modx->activities[0]->set('createdon', 100);

        self::post($modx, $inbox, self::like(self::BOB, self::POST7), $keys);

        self::assertCount(1, $modx->notifications);
        self::assertSame(1, (int)$modx->notifications[0]->get('actor'));
    }

    public function test_an_unresolved_non_local_owner_creates_no_notification(): void
    {
        $keys = Keys::generate();
        [$modx, $inbox] = self::env([Http::jsonResponse(self::bobDoc($keys))]);
        $orphan = new FakeStatus(['id' => 6, 'actor' => 99, 'content' => 'orphan', 'audience' => 'public']);
        $orphan->modx = $modx;
        $modx->statuses[6] = $orphan;
        self::addActivity($modx, ['id' => 21, 'status' => 6, 'resource' => 0, 'actor' => 1, 'createdon' => 100]);
        $post = self::OWNER . '/posts/21';

        self::post($modx, $inbox, self::like(self::BOB, $post), $keys);

        self::assertCount(1, $modx->inbounds);
        self::assertSame([], $modx->notifications);
    }

    public function test_ingest_without_the_notification_table_still_stores_the_inbound_row(): void
    {
        $keys = Keys::generate();
        [$modx, $inbox] = self::env([Http::jsonResponse(self::bobDoc($keys))]);
        $modx->existingTables = array_values(array_diff($modx->existingTables, ['modx_ap_notification']));
        $response = self::post($modx, $inbox, self::like(self::BOB, self::POST7), $keys);

        self::assertSame(202, $response->getStatusCode());
        self::assertCount(1, $modx->inbounds);
        self::assertSame([], $modx->notifications);
    }

    // --- follows ----------------------------------------------------------

    public function test_a_new_follower_creates_one_follow_notification(): void
    {
        $keys = Keys::generate();
        $doc = self::bobDoc($keys);
        [$modx, $inbox] = self::env([Http::jsonResponse($doc), Http::jsonResponse($doc), new Response(202)]);
        self::post($modx, $inbox, Seeds::followActivity(self::BOB, self::OWNER), $keys);

        self::assertCount(1, $modx->notifications);
        $row = $modx->notifications[0];
        self::assertSame(1, (int)$row->get('actor'));
        self::assertSame('follow', $row->get('type'));
        self::assertSame(self::BOB, $row->get('source'));
        self::assertSame('', $row->get('target'));
        self::assertNull($row->get('inbound'));
    }

    public function test_an_existing_follower_re_follow_creates_no_second_notification(): void
    {
        $keys = Keys::generate();
        $doc = self::bobDoc($keys);
        [$modx, $inbox] = self::env([
            Http::jsonResponse($doc), Http::jsonResponse($doc), new Response(202),
            Http::jsonResponse($doc), Http::jsonResponse($doc), new Response(202),
        ]);
        $follow = Seeds::followActivity(self::BOB, self::OWNER);
        self::post($modx, $inbox, $follow, $keys);
        self::post($modx, $inbox, $follow, $keys);

        self::assertCount(1, $modx->followers);
        self::assertCount(1, $modx->notifications);
    }

    // --- undo and delete --------------------------------------------------

    public function test_undo_of_a_like_removes_its_notification(): void
    {
        $keys = Keys::generate();
        $doc = self::bobDoc($keys);
        [$modx, $inbox] = self::env([Http::jsonResponse($doc), Http::jsonResponse($doc)]);
        $like = self::like(self::BOB, self::POST7);
        self::post($modx, $inbox, $like, $keys);
        self::assertCount(1, $modx->notifications);

        $undo = [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'id' => self::BOB . '#undo/1',
            'type' => 'Undo',
            'actor' => self::BOB,
            'object' => $like,
        ];
        self::post($modx, $inbox, $undo, $keys);

        self::assertSame([], $modx->inbounds);
        self::assertSame([], $modx->notifications);
    }

    public function test_undo_of_an_announce_removes_its_notification(): void
    {
        $keys = Keys::generate();
        $doc = self::bobDoc($keys);
        [$modx, $inbox] = self::env([Http::jsonResponse($doc), Http::jsonResponse($doc)]);
        $announce = [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'id' => self::BOB . '#boosts/2',
            'type' => 'Announce',
            'actor' => self::BOB,
            'object' => self::POST7,
        ];
        self::post($modx, $inbox, $announce, $keys);
        self::assertCount(1, $modx->notifications);

        $undo = [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'id' => self::BOB . '#undo/2',
            'type' => 'Undo',
            'actor' => self::BOB,
            'object' => $announce,
        ];
        self::post($modx, $inbox, $undo, $keys);

        self::assertSame([], $modx->inbounds);
        self::assertSame([], $modx->notifications);
    }

    public function test_undo_of_a_follow_removes_the_follow_notification(): void
    {
        $keys = Keys::generate();
        $doc = self::bobDoc($keys);
        [$modx, $inbox] = self::env([
            Http::jsonResponse($doc), Http::jsonResponse($doc), new Response(202),
            Http::jsonResponse($doc),
        ]);
        self::post($modx, $inbox, Seeds::followActivity(self::BOB, self::OWNER), $keys);
        self::assertCount(1, $modx->notifications);

        $undo = [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'id' => self::BOB . '#undo/9',
            'type' => 'Undo',
            'actor' => self::BOB,
            'object' => ['type' => 'Follow', 'actor' => self::BOB, 'object' => self::OWNER],
        ];
        self::post($modx, $inbox, $undo, $keys);

        self::assertSame([], $modx->followers);
        self::assertSame([], $modx->notifications);
    }

    public function test_deleting_a_remote_actor_removes_all_notifications_from_that_source(): void
    {
        $keys = Keys::generate();
        [$modx, $inbox] = self::env([Http::jsonResponse(self::bobDoc($keys))]);
        $follower = new FakeFollower(['id' => 1, 'actor' => 1, 'user' => self::BOB, 'approved' => 1]);
        $follower->modx = $modx;
        $modx->followers[] = $follower;
        self::addNotification($modx, 1, 'like', self::BOB, self::POST7);
        self::addNotification($modx, 2, 'follow', self::BOB);
        self::addNotification($modx, 1, 'like', self::CAROL, self::POST7);

        $delete = [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'id' => self::BOB . '#delete',
            'type' => 'Delete',
            'actor' => self::BOB,
            'object' => self::BOB,
        ];
        self::post($modx, $inbox, $delete, $keys);

        $left = array_values($modx->notifications);
        self::assertCount(1, $left);
        self::assertSame(self::CAROL, $left[0]->get('source'));
    }

    public function test_seeded_follow_notification_is_removed_by_an_undo_without_a_follow_flow(): void
    {
        $keys = Keys::generate();
        $doc = self::bobDoc($keys);
        [$modx, $inbox] = self::env([Http::jsonResponse($doc)]);
        $follower = new FakeFollower(['id' => 1, 'actor' => 1, 'user' => self::BOB, 'approved' => 1]);
        $follower->modx = $modx;
        $modx->followers[] = $follower;
        self::addNotification($modx, 1, 'follow', self::BOB);

        $undo = [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'id' => self::BOB . '#undo/10',
            'type' => 'Undo',
            'actor' => self::BOB,
            'object' => ['type' => 'Follow', 'actor' => self::BOB, 'object' => self::OWNER],
        ];
        self::post($modx, $inbox, $undo, $keys);

        self::assertSame([], $modx->followers);
        self::assertSame([], $modx->notifications);
    }
}

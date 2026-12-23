<?php

namespace MatDave\ActivityPub\Tests\Unit\Api;

use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use MatDave\ActivityPub\Api\Configuration;
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Inbox;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActivity;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeCacheManager;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeFactory;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeFollower;
use MatDave\ActivityPub\Tests\Support\Fakes\QueryApplyingModx;
use MatDave\ActivityPub\Tests\Support\Http;
use MatDave\ActivityPub\Tests\Support\Keys;
use MatDave\ActivityPub\Tests\Support\RequestLog;
use MatDave\ActivityPub\Tests\Support\Seeds;
use MatDave\ActivityPub\Tests\Support\Signature;
use PHPUnit\Framework\TestCase;

/**
 * A key document is served by whoever controls the keyId URL, so its
 * `owner` claim proves nothing on its own. The inbox only accepts an
 * activity whose actor is the key's owner on the key's own origin: a key on
 * evil.example claiming a mastodon.social account cannot like, reply,
 * undo or delete as that account, and a key without any owner, or an
 * activity without an actor, is refused.
 */
final class InboxImpersonationTest extends TestCase
{
    private const INBOX = 'https://social.mysite.tld/activitypub/users/alice/inbox';
    private const POST7 = 'https://social.mysite.tld/activitypub/users/alice/posts/7';
    private const VICTIM = 'https://mastodon.example/users/victim';
    private const EVIL_KEY = 'https://evil.example/key#main';

    /** @return array{0: QueryApplyingModx, 1: Inbox, 2: RequestLog} */
    private static function env(array $responses): array
    {
        $log = new RequestLog();
        $modx = new QueryApplyingModx(['site_url' => Seeds::SITE_URL]);
        $modx->cacheManager = new FakeCacheManager();
        $modx->actors[] = Seeds::actor($modx, Keys::generate(), 'alice', 1);
        $row = new FakeActivity(['id' => 7, 'action' => 'Create', 'type' => 'Note', 'resource' => 42, 'actor' => 1, 'public' => 1]);
        $row->modx = $modx;
        $modx->activities[] = $row;
        Seeds::addResourceRow($modx, 42);
        $follower = new FakeFollower(['id' => 1, 'actor' => 1, 'user' => self::VICTIM, 'approved' => 1, 'createdon' => 1]);
        $follower->modx = $modx;
        $modx->followers[] = $follower;
        $inbox = new Inbox($modx, new FakeFactory(), new Configuration(['base_path_manage' => '/activitypub']), Http::client($responses, $log), new HttpFactory());
        return [$modx, $inbox, $log];
    }

    /** The attacker's key document: their own key, claiming the victim as owner. */
    private static function evilKeyDoc(array $keys, ?string $owner = self::VICTIM, ?string $id = self::VICTIM): Response
    {
        $key = ['id' => self::EVIL_KEY, 'publicKeyPem' => $keys['public']];
        if ($owner !== null) {
            $key['owner'] = $owner;
        }
        $doc = ['type' => 'Person', 'publicKey' => $key];
        if ($id !== null) {
            $doc['id'] = $id;
        }
        return Http::jsonResponse($doc);
    }

    private static function code($response): int
    {
        return $response->getStatusCode();
    }

    public function test_a_foreign_key_cannot_like_as_the_victim(): void
    {
        $keys = Keys::generate();
        [$modx, $inbox] = self::env([self::evilKeyDoc($keys)]);
        $like = ['id' => self::VICTIM . '#likes/1', 'type' => 'Like', 'actor' => self::VICTIM, 'object' => self::POST7];

        $response = $inbox->post(Signature::inboxRequest(self::INBOX, $like, self::EVIL_KEY, $keys['private'], 'alice'));

        self::assertSame(403, self::code($response));
        self::assertCount(0, $modx->inbounds);
    }

    public function test_a_foreign_key_cannot_post_a_reply_as_the_victim(): void
    {
        $keys = Keys::generate();
        [$modx, $inbox] = self::env([self::evilKeyDoc($keys)]);
        $create = ['id' => self::VICTIM . '/statuses/1/activity', 'type' => 'Create', 'actor' => self::VICTIM,
            'object' => ['id' => self::VICTIM . '/statuses/1', 'type' => 'Note', 'inReplyTo' => self::POST7, 'content' => 'forged']];

        self::assertSame(403, self::code($inbox->post(Signature::inboxRequest(self::INBOX, $create, self::EVIL_KEY, $keys['private'], 'alice'))));
        self::assertCount(0, $modx->inbounds);
    }

    public function test_a_foreign_key_cannot_delete_or_unfollow_the_victim(): void
    {
        $keys = Keys::generate();
        [$modx, $inbox] = self::env([self::evilKeyDoc($keys)]);
        $delete = ['id' => self::VICTIM . '#delete', 'type' => 'Delete', 'actor' => self::VICTIM, 'object' => self::VICTIM];
        $undo = ['id' => self::VICTIM . '#undo', 'type' => 'Undo', 'actor' => self::VICTIM,
            'object' => ['type' => 'Follow', 'actor' => self::VICTIM, 'object' => 'https://social.mysite.tld/activitypub/users/alice']];

        self::assertSame(403, self::code($inbox->post(Signature::inboxRequest(self::INBOX, $delete, self::EVIL_KEY, $keys['private'], 'alice'))));
        self::assertSame(403, self::code($inbox->post(Signature::inboxRequest(self::INBOX, $undo, self::EVIL_KEY, $keys['private'], 'alice'))));
        self::assertCount(1, $modx->followers, 'the victim still follows alice');
    }

    public function test_a_key_without_an_owner_proves_nothing(): void
    {
        $keys = Keys::generate();
        [$modx, $inbox] = self::env([self::evilKeyDoc($keys, null, null)]);
        $like = ['id' => self::VICTIM . '#likes/1', 'type' => 'Like', 'actor' => self::VICTIM, 'object' => self::POST7];

        self::assertSame(403, self::code($inbox->post(Signature::inboxRequest(self::INBOX, $like, self::EVIL_KEY, $keys['private'], 'alice'))));
        self::assertCount(0, $modx->inbounds);
    }

    public function test_an_activity_without_an_actor_is_refused(): void
    {
        $keys = Keys::generate();
        $owner = 'https://evil.example/key';
        [$modx, $inbox] = self::env([self::evilKeyDoc($keys, $owner, $owner)]);
        $like = ['id' => 'https://evil.example/likes/1', 'type' => 'Like', 'object' => self::POST7];

        self::assertSame(403, self::code($inbox->post(Signature::inboxRequest(self::INBOX, $like, self::EVIL_KEY, $keys['private'], 'alice'))));
        self::assertCount(0, $modx->inbounds);
    }

    public function test_a_key_on_the_actors_own_origin_still_works(): void
    {
        // GoToSocial-style: the key has its own URL on the actor's host
        $keys = Keys::generate();
        $actor = 'https://gts.example/users/kim';
        $keyId = $actor . '/main-key';
        [$modx, $inbox] = self::env([Http::jsonResponse(['id' => $keyId, 'type' => 'Person',
            'publicKey' => ['id' => $keyId, 'owner' => $actor, 'publicKeyPem' => $keys['public']]])]);
        $like = ['id' => $actor . '/likes/1', 'type' => 'Like', 'actor' => $actor, 'object' => self::POST7];

        self::assertSame(202, self::code($inbox->post(Signature::inboxRequest(self::INBOX, $like, $keyId, $keys['private'], 'alice'))));
        self::assertCount(1, $modx->inbounds);
    }
}

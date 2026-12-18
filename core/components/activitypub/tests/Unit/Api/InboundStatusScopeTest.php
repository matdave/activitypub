<?php

namespace MatDave\ActivityPub\Tests\Unit\Api;

use GuzzleHttp\Psr7\HttpFactory;
use MatDave\ActivityPub\Api\Configuration;
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Inbox;
use MatDave\ActivityPub\Processors\Account\GetSummary;
use MatDave\ActivityPub\Tests\Support\ConditionModx;
use MatDave\ActivityPub\Tests\Support\FakeModx;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActivity;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeCacheManager;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeFactory;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeInbound;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeNotification;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeStatus;
use MatDave\ActivityPub\Tests\Support\Fakes\QueryApplyingModx;
use MatDave\ActivityPub\Tests\Support\Http;
use MatDave\ActivityPub\Tests\Support\Keys;
use MatDave\ActivityPub\Tests\Support\RequestLog;
use MatDave\ActivityPub\Tests\Support\Seeds;
use MatDave\ActivityPub\Tests\Support\Signature;
use MatDave\ActivityPub\Utils\AccountPosts;
use PHPUnit\Framework\TestCase;

/**
 * Inbound scoping for ad-hoc posts: a Like or reply to a status is stored
 * with ap_inbound.status (attributable), AccountPosts reports the actor's
 * status ids and canonical URIs, and the account summary counts the
 * interactions on the actor's own statuses only.
 */
final class InboundStatusScopeTest extends TestCase
{
    private const OWNER = 'https://social.mysite.tld/activitypub/users/alice';
    private const OWNER_DAVE = 'https://social.mysite.tld/activitypub/users/dave';
    private const POST7 = self::OWNER . '/posts/7';
    private const POST8 = self::OWNER_DAVE . '/posts/8';
    private const BOB = 'https://remote.example/bob';
    private const INBOX_URL = 'https://social.mysite.tld/activitypub/users/alice/inbox';

    private static function addStatus(FakeModx $modx, int $id, int $actor, string $audience = 'public'): FakeStatus
    {
        $row = new FakeStatus(['id' => $id, 'actor' => $actor, 'content' => 'status ' . $id, 'audience' => $audience, 'createdon' => 500]);
        $row->modx = $modx;
        $modx->statuses[$id] = $row;
        return $row;
    }

    private static function addActivity(FakeModx $modx, array $data): FakeActivity
    {
        $row = new FakeActivity($data + ['action' => 'Create', 'type' => 'Note', 'resource' => 0, 'createdon' => 500]);
        $row->modx = $modx;
        $modx->activities[] = $row;
        return $row;
    }

    private static function addInbound(FakeModx $modx, array $data): FakeInbound
    {
        $row = new FakeInbound($data + ['createdon' => 1000, 'payload' => '{}']);
        $row->modx = $modx;
        $modx->inbounds[] = $row;
        return $row;
    }

    // --- ingest ---------------------------------------------------------------

    private static function inboxEnv(): array
    {
        $log = new RequestLog();
        $modx = new QueryApplyingModx(['site_url' => Seeds::SITE_URL]);
        $bobKeys = Keys::generate();
        $modx->cacheManager = new FakeCacheManager();
        $modx->actors[] = Seeds::actor($modx, Keys::generate(), 'alice', 1);
        $modx->actors[] = Seeds::actor($modx, Keys::generate(), 'dave', 2);
        self::addStatus($modx, 5, 1);
        self::addActivity($modx, ['id' => 7, 'status' => 5, 'actor' => 1, 'public' => 1, 'to' => json_encode(['https://www.w3.org/ns/activitystreams#Public'])]);
        $inbox = new Inbox(
            $modx,
            new FakeFactory(),
            new Configuration(['base_path_manage' => '/activitypub']),
            Http::client([Http::jsonResponse(Seeds::remoteActorDoc(self::BOB, self::BOB . '/inbox', $bobKeys['public']))], $log),
            new HttpFactory(),
        );
        return [$modx, $inbox, $bobKeys];
    }

    public function test_a_like_on_a_status_is_stored_against_the_status(): void
    {
        [$modx, $inbox, $bobKeys] = self::inboxEnv();
        $like = [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'id' => self::BOB . '#likes/1',
            'type' => 'Like',
            'actor' => self::BOB,
            'object' => self::POST7,
        ];

        $response = $inbox->post(Signature::inboxRequest(self::INBOX_URL, $like, self::BOB . '#main-key', $bobKeys['private']));

        self::assertSame(202, $response->getStatusCode());
        self::assertCount(1, $modx->inbounds);
        self::assertSame(5, (int)$modx->inbounds[0]->get('status'));
        self::assertNull($modx->inbounds[0]->get('resource'));
        self::assertSame(self::POST7, (string)$modx->inbounds[0]->get('target'));
    }

    public function test_a_reply_to_a_status_is_stored_against_the_status(): void
    {
        [$modx, $inbox, $bobKeys] = self::inboxEnv();
        $reply = [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'id' => self::BOB . '/statuses/9/activity',
            'type' => 'Create',
            'actor' => self::BOB,
            'object' => ['id' => self::BOB . '/statuses/9', 'type' => 'Note', 'inReplyTo' => self::POST7, 'content' => 'nice'],
        ];

        $inbox->post(Signature::inboxRequest(self::INBOX_URL, $reply, self::BOB . '#main-key', $bobKeys['private']));

        self::assertSame(5, (int)$modx->inbounds[0]->get('status'));
        self::assertSame(self::BOB . '/statuses/9', (string)$modx->inbounds[0]->get('target'));
    }

    // --- account scoping --------------------------------------------------------

    private static function accountEnv(): ConditionModx
    {
        $modx = new ConditionModx(['site_url' => Seeds::SITE_URL]);
        $modx->actors[] = Seeds::actor($modx, Keys::generate(), 'alice', 1);
        $modx->actors[] = Seeds::actor($modx, Keys::generate(), 'dave', 2);
        self::addStatus($modx, 5, 1);
        self::addStatus($modx, 6, 2);
        self::addActivity($modx, ['id' => 7, 'status' => 5, 'actor' => 1, 'public' => 1]);
        self::addActivity($modx, ['id' => 8, 'status' => 6, 'actor' => 2, 'public' => 1]);
        return $modx;
    }

    public function test_account_posts_reports_the_status_ids_and_canonical_uri(): void
    {
        $modx = self::accountEnv();

        [$resources, $targets, $statuses] = (new AccountPosts($modx))->scopes(1, 'alice');

        self::assertSame([], $resources);
        self::assertSame([5], $statuses);
        self::assertSame([self::POST7], $targets);
    }

    public function test_account_posts_excludes_another_actors_status(): void
    {
        $modx = self::accountEnv();
        $account = new AccountPosts($modx);
        $foreign = self::addInbound($modx, ['actor' => self::BOB, 'type' => 'Like', 'target' => self::POST8, 'status' => 6]);

        [$resources, $targets, $statuses] = $account->scopes(1, 'alice');

        self::assertFalse(AccountPosts::ownsInbound($foreign, $resources, $targets, $statuses));
        self::assertFalse(in_array(6, $statuses, true));
    }

    public function test_a_like_and_a_reply_on_the_actors_status_are_owned(): void
    {
        $modx = self::accountEnv();
        [, $targets, $statuses] = (new AccountPosts($modx))->scopes(1, 'alice');
        $like = self::addInbound($modx, ['actor' => self::BOB, 'type' => 'Like', 'target' => self::POST7, 'status' => 5]);
        $reply = self::addInbound($modx, ['actor' => self::BOB, 'type' => 'Create', 'target' => self::BOB . '/statuses/9', 'status' => 5]);

        self::assertTrue(AccountPosts::ownsInbound($like, [], $targets, $statuses));
        self::assertTrue(AccountPosts::ownsInbound($reply, [], $targets, $statuses));
    }

    private static function addNotification(FakeModx $modx, int $actorId, string $type, string $target): FakeNotification
    {
        $row = new FakeNotification([
            'actor' => $actorId,
            'type' => $type,
            'source' => self::BOB,
            'target' => $target,
            'createdon' => 100,
        ]);
        $row->modx = $modx;
        $modx->notifications[] = $row;
        return $row;
    }

    public function test_the_account_summary_counts_notifications_on_own_statuses_only(): void
    {
        $modx = self::accountEnv();
        self::addNotification($modx, 1, 'like', self::POST7);
        self::addNotification($modx, 1, 'reply', self::BOB . '/statuses/9');
        // notifications of another actor must not be counted
        self::addNotification($modx, 2, 'like', self::POST8);
        // inbound rows without notifications do not count either
        self::addInbound($modx, ['actor' => self::BOB, 'type' => 'Like', 'target' => self::POST7, 'status' => 5, 'createdon' => 100]);

        $summary = GetSummary::build($modx, $modx->actors[0], 1);

        self::assertSame(1, $summary['raw']['like']);
        self::assertSame(1, $summary['raw']['reply']);
        self::assertSame(0, $summary['raw']['share']);
        self::assertSame(['like', 'reply', 'share', 'follow'], array_keys($summary['raw']));
    }
}

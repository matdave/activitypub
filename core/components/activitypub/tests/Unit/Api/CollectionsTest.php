<?php

namespace MatDave\ActivityPub\Tests\Unit\Api;

use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\ServerRequest;
use MatDave\ActivityPub\Api\Configuration;
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Inbox;
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Outbox;
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Posts\Likes;
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Posts\Replies;
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Posts\Shares;
use MatDave\ActivityPub\Api\Exceptions\RestfulException;
use MatDave\ActivityPub\Model\Inbound;
use MatDave\ActivityPub\Tests\Support\CompiledSql;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActivity;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActor;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeCacheManager;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeFactory;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeInbound;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeMute;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeResource;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeStatus;
use MatDave\ActivityPub\Tests\Support\Fakes\QueryApplyingModx;
use MatDave\ActivityPub\Tests\Support\Http;
use MatDave\ActivityPub\Tests\Support\Keys;
use MatDave\ActivityPub\Tests\Support\RequestLog;
use MatDave\ActivityPub\Tests\Support\Seeds;
use MatDave\ActivityPub\Tests\Support\Signature;
use MatDave\ActivityPub\Utils\ActivityBuilder;
use MatDave\ActivityPub\Utils\InboundCounts;
use MatDave\ActivityPub\Utils\InboundModeration;
use MatDave\ActivityPub\Utils\TargetResolver;
use PHPUnit\Framework\TestCase;

/**
 * The replies/likes/shares collections of a local post, the counts on the
 * post object, the canonical post URI and its resolution, the per-page
 * query budget of the outbox, and the posts-only outbox: the count is
 * posts, not activity rows, every page sums to the count and a
 * Misskey-style ?page=true gets items.
 *
 * Port of tests/ap_phase4b_test.php (sections 1-12) and
 * tests/ap_outbox_posts_test.php (sections O1-O4) — one test method per
 * old check(), the old label named in a comment on the matching assertion;
 * the old alias loop is a data provider. Byte-exact JSON stays byte-exact.
 */
final class CollectionsTest extends TestCase
{
    private const OWNER = 'https://social.mysite.tld/activitypub/users/alice';
    private const OWNER_DAVE = 'https://social.mysite.tld/activitypub/users/dave';
    private const POST7 = 'https://social.mysite.tld/activitypub/users/alice/posts/7';
    private const POST8 = 'https://social.mysite.tld/activitypub/users/dave/posts/8';
    private const BOB = 'https://remote.example/bob';
    private const CAROL = 'https://remote.example/carol';
    private const ERIN = 'https://remote.example/@erin';
    private const INBOX_URL = 'https://social.mysite.tld/activitypub/users/alice/inbox';
    private const POST1 = 'https://social.mysite.tld/activitypub/users/alice/posts/1';

    private const LIKE_ACTIVITY = [
        '@context' => 'https://www.w3.org/ns/activitystreams',
        'id' => 'https://remote.example/bob#likes/1',
        'type' => 'Like',
        'actor' => self::BOB,
        'object' => self::POST7,
    ];

    private const ANNOUNCE_ACTIVITY = [
        '@context' => 'https://www.w3.org/ns/activitystreams',
        'id' => 'https://remote.example/carol#boosts/9',
        'type' => 'Announce',
        'actor' => self::CAROL,
        'object' => self::POST7,
    ];

    private const REPLY_ACTIVITY = [
        '@context' => 'https://www.w3.org/ns/activitystreams',
        'id' => 'https://remote.example/bob/statuses/101/activity',
        'type' => 'Create',
        'actor' => self::BOB,
        'object' => ['id' => 'https://remote.example/bob/statuses/101', 'type' => 'Note', 'inReplyTo' => self::POST7, 'content' => 'nice post'],
    ];

    private static function config(): Configuration
    {
        return new Configuration(['base_path_manage' => '/activitypub']);
    }

    /** The stored actor, with the magic property access the Outbox reads ($actor->id). */
    private static function seedActor(QueryApplyingModx $modx, string $username, int $id): FakeActor
    {
        $keys = Keys::generate();
        $actor = new MagicActor([
            'id' => $id,
            'username' => $username,
            'privatekey' => $keys['private'],
            'publickey' => $keys['public'],
        ]);
        $actor->modx = $modx;
        return $actor;
    }

    /**
     * Fresh environment: alice (1) + dave (2) with activities 7/8 on
     * resources 42/43, the collection controllers and the outbox.
     *
     * @return array{0: QueryApplyingModx, 1: Inbox, 2: Likes, 3: Shares, 4: Replies, 5: Outbox, 6: RequestLog}
     */
    private static function env(array $responses = []): array
    {
        $log = new RequestLog();
        $modx = new QueryApplyingModx(['site_url' => Seeds::SITE_URL]);
        $modx->cacheManager = new FakeCacheManager();
        $modx->actors[] = self::seedActor($modx, 'alice', 1);
        $modx->actors[] = self::seedActor($modx, 'dave', 2);
        self::addActivityRow($modx, ['id' => 7, 'action' => 'Create', 'type' => 'Note', 'resource' => 42, 'actor' => 1, 'public' => 1, 'createdon' => 500]);
        self::addActivityRow($modx, ['id' => 8, 'action' => 'Create', 'type' => 'Note', 'resource' => 43, 'actor' => 2, 'public' => 1, 'createdon' => 500]);
        self::addResourceRow($modx, 42);
        self::addResourceRow($modx, 43);
        $config = self::config();
        $inbox = new Inbox($modx, new FakeFactory(), $config, Http::client($responses, $log), new HttpFactory());
        $outbox = new Outbox($modx, new FakeFactory(), $config);
        return [$modx, $inbox, new Likes($modx, new FakeFactory(), $config), new Shares($modx, new FakeFactory(), $config), new Replies($modx, new FakeFactory(), $config), $outbox, $log];
    }

    /**
     * The posts-only outbox environment: alice (1) and her public rows.
     *
     * @return array{0: QueryApplyingModx, 1: Outbox}
     */
    private static function outboxEnv(): array
    {
        $modx = new QueryApplyingModx(['site_url' => Seeds::SITE_URL]);
        $modx->actors[] = self::seedActor($modx, 'alice', 1);
        return [$modx, new Outbox($modx, new FakeFactory(), self::config())];
    }

    /** A stored activity row. */
    private static function addActivityRow(QueryApplyingModx $modx, array $data): FakeActivity
    {
        $row = new FakeActivity($data);
        $row->modx = $modx;
        $modx->activities[] = $row;
        return $row;
    }

    /** A stored resource row. */
    private static function addResourceRow(QueryApplyingModx $modx, int $id, array $data = []): FakeResource
    {
        $row = new FakeResource($data + ['id' => $id, 'pagetitle' => 'P' . $id, 'description' => 'D' . $id, 'publishedon' => 1000, 'editedon' => 2000, 'published' => 1, 'deleted' => 0]);
        $modx->resources[$id] = $row;
        return $row;
    }

    /** A stored inbound row. */
    private static function addInboundRow(QueryApplyingModx $modx, array $data): FakeInbound
    {
        $row = new FakeInbound($data + ['createdon' => 1000]);
        $row->modx = $modx;
        if (!isset($row->data['id'])) {
            $row->data['id'] = 500 + count($modx->inbounds);
        }
        $modx->inbounds[] = $row;
        return $row;
    }

    private static function collectionRequest(string $collection, string $alias = 'alice', int $id = 7, int $page = 0): ServerRequest
    {
        $url = 'https://social.mysite.tld/activitypub/users/' . $alias . '/posts/' . $id . '/' . $collection;
        $request = new ServerRequest('GET', $url . ($page > 0 ? '?page=' . $page : ''));
        $request = $request->withAttribute('alias', $alias)->withAttribute('id', (string)$id);
        return $request->withQueryParams($page > 0 ? ['page' => $page] : []);
    }

    private static function outboxRequest(string $alias = 'alice', int $page = 1): ServerRequest
    {
        $request = new ServerRequest('GET', 'https://social.mysite.tld/activitypub/users/' . $alias . '/outbox?page=' . $page);
        $request = $request->withAttribute('alias', $alias);
        return $request->withQueryParams(['page' => $page]);
    }

    /** The raw outbox request with its page in the URI query only. */
    private static function rawOutboxRequest(string $query = ''): ServerRequest
    {
        return (new ServerRequest('GET', self::OWNER . '/outbox' . ($query === '' ? '' : '?' . $query)))
            ->withAttribute('alias', 'alice');
    }

    private static function bodyOf($response): array
    {
        return json_decode((string)$response->getBody(), true);
    }

    public function test_moderation_is_owner_scoped_and_applied_before_paging_and_counting(): void
    {
        [$modx, $inbox, $likes, , $replies] = self::env();
        $modx->config['activitypub.blocked_terms'] = "forbidden\nother";
        $mute = new FakeMute(['actor' => 1, 'remote' => self::BOB]);
        $mute->modx = $modx;
        $mute->save();
        self::addInboundRow($modx, ['type' => 'Like', 'actor' => self::BOB, 'target' => self::POST7, 'resource' => 42]);
        self::addInboundRow($modx, ['type' => 'Like', 'actor' => self::BOB, 'target' => self::POST8]);
        $held = self::addInboundRow($modx, ['type' => 'Create', 'actor' => self::CAROL, 'target' => self::POST7, 'resource' => 42, 'approved' => 0, 'payload' => '{"object":{"content":"hello"}}']);
        self::addInboundRow($modx, ['type' => 'Create', 'actor' => self::CAROL, 'target' => self::POST7, 'resource' => 42, 'payload' => '{"object":{"content":"<p>FORB&#73;DDEN</p>"}}']);
        for ($i = 0; $i < 11; $i++) {
            self::addInboundRow($modx, ['type' => 'Like', 'actor' => self::CAROL, 'remoteid' => self::CAROL . '/like/' . $i, 'target' => self::POST7, 'resource' => 42, 'createdon' => $i]);
        }

        $alice = self::bodyOf($likes->get(self::collectionRequest('likes', 'alice', 7, 1)));
        self::assertSame(11, $alice['totalItems']);
        self::assertCount(10, $alice['orderedItems']);
        self::assertSame(1, count(self::bodyOf($likes->get(self::collectionRequest('likes', 'alice', 7, 2)))['orderedItems']));
        self::assertSame(1, self::bodyOf($likes->get(self::collectionRequest('likes', 'dave', 8)))['totalItems']);
        self::assertSame(0, self::bodyOf($replies->get(self::collectionRequest('replies')))['totalItems']);
        $shared = (new ServerRequest('GET', 'https://social.mysite.tld/activitypub/inbox?page=1'))->withQueryParams(['page' => 1]);
        self::assertSame(12, self::bodyOf($inbox->get($shared))['totalItems']);
        $object = (new ActivityBuilder($modx))->buildObject($modx->activities[0], self::OWNER);
        self::assertSame(11, $object['likes']['totalItems']);
        self::assertSame(0, $object['replies']['totalItems']);

        $mute->remove();
        $held->set('approved', 1);
        self::assertSame(12, self::bodyOf($likes->get(self::collectionRequest('likes')))['totalItems']);
        self::assertSame(1, self::bodyOf($replies->get(self::collectionRequest('replies')))['totalItems']);
        $object = (new ActivityBuilder($modx))->buildObject($modx->activities[0], self::OWNER);
        self::assertSame(12, $object['likes']['totalItems']);
        self::assertSame(1, $object['replies']['totalItems']);
    }

    public function test_collection_target_or_is_grouped_with_activity_type_in_real_sql(): void
    {
        [$modx] = self::env();
        $controller = new class($modx, new FakeFactory(), self::config()) extends Likes {
            public function applyFilter($query, string $uri): void
            {
                $this->filter($query, $uri, 42);
            }
        };
        $query = CompiledSql::query(Inbound::class);
        $controller->applyFilter($query, self::POST7);
        $sql = CompiledSql::render($query);
        self::assertSame([], CompiledSql::violations($sql));
        $db = new \PDO('sqlite::memory:');
        $db->exec('CREATE TABLE ap_inbound (id INTEGER, type TEXT, resource INTEGER, target TEXT)');
        $insert = $db->prepare('INSERT INTO ap_inbound VALUES (?, ?, ?, ?)');
        $insert->execute([1, 'Like', 42, 'other']);
        $insert->execute([2, 'Like', null, self::POST7]);
        $insert->execute([3, 'Create', null, self::POST7]);
        self::assertSame([1, 2], array_map('intval', array_column($db->query($sql)->fetchAll(\PDO::FETCH_ASSOC), 'id')));
    }

    public function test_failed_mute_read_hides_interactions_on_every_public_path(): void
    {
        [$modx, $inbox, $likes] = self::env();
        self::addInboundRow($modx, ['type' => 'Like', 'actor' => self::BOB, 'target' => self::POST7, 'resource' => 42]);
        $modx->connect();
        $modx->pdo->failMuteRead = true;
        self::assertSame(0, self::bodyOf($likes->get(self::collectionRequest('likes')))['totalItems']);
        $request = (new ServerRequest('GET', self::INBOX_URL))->withAttribute('alias', 'alice');
        self::assertSame(0, self::bodyOf($inbox->get($request))['totalItems']);
        $object = (new ActivityBuilder($modx))->buildObject($modx->activities[0], self::OWNER);
        self::assertSame(0, $object['likes']['totalItems']);
    }

    public function test_mute_query_uses_local_owner_against_a_real_database(): void
    {
        [$modx] = self::env();
        $alice = self::addInboundRow($modx, ['type' => 'Like', 'actor' => self::BOB, 'target' => self::POST7, 'resource' => 42]);
        $dave = self::addInboundRow($modx, ['type' => 'Like', 'actor' => self::BOB, 'target' => self::POST8, 'resource' => 43]);
        $db = new \PDO('sqlite::memory:');
        $db->exec('CREATE TABLE modx_ap_inbound (approved INTEGER)');
        $db->exec('CREATE TABLE modx_ap_mute (actor INTEGER, remote TEXT)');
        $stmt = $db->prepare('INSERT INTO modx_ap_mute VALUES (?, ?)');
        $stmt->execute([1, self::BOB]);
        $modx->pdo = $db;
        $moderation = new InboundModeration($modx);
        self::assertFalse($moderation->visible($alice));
        self::assertTrue($moderation->visible($dave));
    }

    public function test_mutes_are_scoped_to_the_owner_of_a_status(): void
    {
        [$modx, , $likes] = self::env();
        foreach ([[5, 1, 9], [6, 2, 10]] as [$statusId, $actorId, $activityId]) {
            $status = new FakeStatus(['id' => $statusId, 'actor' => $actorId, 'audience' => 'public']);
            $status->modx = $modx;
            $modx->statuses[$statusId] = $status;
            $activity = new FakeActivity(['id' => $activityId, 'actor' => $actorId, 'status' => $statusId, 'action' => 'Create', 'public' => 1]);
            $activity->modx = $modx;
            $modx->activities[] = $activity;
        }
        $alicePost = self::OWNER . '/posts/9';
        $davePost = self::OWNER_DAVE . '/posts/10';
        self::addInboundRow($modx, ['type' => 'Like', 'actor' => self::BOB, 'target' => $alicePost, 'status' => 5]);
        self::addInboundRow($modx, ['type' => 'Like', 'actor' => self::BOB, 'target' => $davePost, 'status' => 6]);
        $mute = new FakeMute(['actor' => 1, 'remote' => self::BOB]);
        $mute->modx = $modx;
        $mute->save();
        self::assertSame(0, self::bodyOf($likes->get(self::collectionRequest('likes', 'alice', 9)))['totalItems']);
        self::assertSame(1, self::bodyOf($likes->get(self::collectionRequest('likes', 'dave', 10)))['totalItems']);
        $counts = (new InboundCounts($modx))->forPosts([$alicePost, $davePost], [], [$alicePost => 5, $davePost => 6]);
        self::assertSame(0, $counts[$alicePost]['likes']);
        self::assertSame(1, $counts[$davePost]['likes']);
    }

    public function test_legacy_reply_parent_is_resolved_consistently(): void
    {
        [$modx, $inbox, , , $replies] = self::env();
        self::addInboundRow($modx, [
            'type' => 'Create', 'actor' => self::CAROL, 'target' => self::CAROL . '/reply',
            'payload' => json_encode(['object' => ['id' => self::CAROL . '/reply', 'inReplyTo' => self::POST7, 'content' => 'hello']]),
        ]);
        self::addInboundRow($modx, [
            'type' => 'Create', 'actor' => self::CAROL, 'target' => self::CAROL . '/reply2', 'resource' => 0, 'status' => 0,
            'payload' => json_encode(['object' => ['id' => self::CAROL . '/reply2', 'inReplyTo' => self::POST7, 'content' => 'hello']]),
        ]);
        $request = (new ServerRequest('GET', self::INBOX_URL))->withAttribute('alias', 'alice');
        self::assertSame(2, self::bodyOf($inbox->get($request))['totalItems']);
        self::assertSame(2, self::bodyOf($replies->get(self::collectionRequest('replies')))['totalItems']);
        $object = (new ActivityBuilder($modx))->buildObject($modx->activities[0], self::OWNER);
        self::assertSame(2, $object['replies']['totalItems']);
        $modx->config['activitypub.blocked_terms'] = 'hello';
        self::assertSame(0, self::bodyOf($replies->get(self::collectionRequest('replies')))['totalItems']);
        $object = (new ActivityBuilder($modx))->buildObject($modx->activities[0], self::OWNER);
        self::assertSame(0, $object['replies']['totalItems']);
    }

    // --- 1. the canonical local post URI ----------------------------------

    /** 1.1 */
    public function test_builder_emits_the_canonical_post_uri(): void
    {
        [$modx] = self::env();
        $object = (new ActivityBuilder($modx))->buildObject($modx->activities[0], self::OWNER);
        self::assertSame(self::POST7, $object['id']);
    }

    /** 1.2 */
    public function test_canonical_uri_helper_agrees(): void
    {
        self::assertSame(self::POST7, ActivityBuilder::postUri(self::OWNER, 7));
    }

    /** 1.3 */
    public function test_activity_uri_helper_agrees(): void
    {
        self::assertSame(self::POST7 . '/activity', ActivityBuilder::activityUri(self::OWNER, 7));
    }

    /** 1.4 */
    public function test_builder_emitted_object_id_resolves(): void
    {
        [$modx] = self::env();
        $object = (new ActivityBuilder($modx))->buildObject($modx->activities[0], self::OWNER);
        $resolved = (new TargetResolver($modx, '/activitypub'))->resolve($object['id']);
        self::assertSame([7, 42], $resolved === null ? null : [$resolved['activity']->get('id'), $resolved['resource']?->get('id')]);
    }

    /** 1.5 */
    public function test_resolver_returns_the_canonical_uri(): void
    {
        [$modx] = self::env();
        $object = (new ActivityBuilder($modx))->buildObject($modx->activities[0], self::OWNER);
        $resolved = (new TargetResolver($modx, '/activitypub'))->resolve($object['id']);
        self::assertSame(self::POST7, $resolved['uri'] ?? null);
    }

    /** 1.6 */
    #[\PHPUnit\Framework\Attributes\DataProvider('postAliasProvider')]
    public function test_post_alias_resolves_to_the_post(string $alias): void
    {
        [$modx] = self::env();
        $resolved = (new TargetResolver($modx, '/activitypub'))->resolve(self::POST7 . $alias);
        self::assertSame(7, $resolved === null ? null : $resolved['activity']->get('id'));
    }

    public static function postAliasProvider(): array
    {
        return [
            '/activity' => ['/activity'],
            '/' => ['/'],
            '/replies' => ['/replies'],
            '/likes' => ['/likes'],
            '/shares' => ['/shares'],
        ];
    }

    /** 1.7 */
    public function test_remote_uri_does_not_resolve(): void
    {
        [$modx] = self::env();
        self::assertNull((new TargetResolver($modx, '/activitypub'))->resolve(self::BOB . '/statuses/101'));
    }

    /** 1.8 */
    public function test_unknown_post_does_not_resolve(): void
    {
        [$modx] = self::env();
        self::assertNull((new TargetResolver($modx, '/activitypub'))->resolve(self::OWNER . '/posts/999'));
    }

    /** 1.9 */
    public function test_actor_uri_does_not_resolve(): void
    {
        [$modx] = self::env();
        self::assertNull((new TargetResolver($modx, '/activitypub'))->resolve(self::OWNER));
    }

    /** 1.10 — the inbound Like of the builder-emitted object id resolves to the post */
    public function test_inbound_like_of_builder_object_id_is_stored(): void
    {
        $bobKeys = Keys::generate();
        [$modx, $inbox, , , , , $log] = self::env([Http::jsonResponse(Seeds::remoteActorDoc(self::BOB, self::BOB . '/inbox', $bobKeys['public']))]);
        self::assertSame(202, $inbox->post(Signature::inboxRequest(self::INBOX_URL, self::LIKE_ACTIVITY, self::BOB . '#main-key', $bobKeys['private']))->getStatusCode());
    }

    /** 1.10 */
    public function test_inbound_like_stored_target_is_builder_object_id(): void
    {
        [$modx] = $this->inboundLikeEnv();
        self::assertSame(self::POST7, $modx->inbounds[0]->get('target'));
    }

    /** 1.10 */
    public function test_inbound_like_stored_resource_is_the_post(): void
    {
        [$modx] = $this->inboundLikeEnv();
        self::assertSame(42, $modx->inbounds[0]->get('resource'));
    }

    /** 1.10 */
    public function test_inbound_like_stored_target_resolves_to_the_post(): void
    {
        [$modx] = $this->inboundLikeEnv();
        $resolved = (new TargetResolver($modx, '/activitypub'))->resolve($modx->inbounds[0]->get('target'));
        self::assertSame([7, 42], $resolved === null ? null : [$resolved['activity']->get('id'), $resolved['resource']?->get('id')]);
    }

    /** @return array{0: QueryApplyingModx} the Like delivered into the fresh env */
    private function inboundLikeEnv(): array
    {
        $bobKeys = Keys::generate();
        [$modx, $inbox] = self::env([Http::jsonResponse(Seeds::remoteActorDoc(self::BOB, self::BOB . '/inbox', $bobKeys['public']))]);
        $inbox->post(Signature::inboxRequest(self::INBOX_URL, self::LIKE_ACTIVITY, self::BOB . '#main-key', $bobKeys['private']));
        return [$modx];
    }

    // --- 2. the likes collection -------------------------------------------

    /** @return array{0: QueryApplyingModx, 1: Likes} two likes on post 7, one like on post 8 */
    private function likesCollectionEnv(): array
    {
        [$modx, , $likes] = self::env();
        self::addInboundRow($modx, ['actor' => self::BOB, 'type' => 'Like', 'remoteid' => self::BOB . '#likes/1', 'target' => self::POST7, 'resource' => 42, 'payload' => json_encode(self::LIKE_ACTIVITY), 'createdon' => 100]);
        self::addInboundRow($modx, ['actor' => self::CAROL, 'type' => 'Like', 'remoteid' => self::CAROL . '#likes/2', 'target' => self::POST7, 'resource' => 42, 'payload' => json_encode(['id' => self::CAROL . '#likes/2', 'type' => 'Like', 'actor' => self::CAROL, 'object' => self::POST7]), 'createdon' => 200]);
        self::addInboundRow($modx, ['actor' => self::ERIN, 'type' => 'Like', 'remoteid' => self::ERIN . '#likes/3', 'target' => self::POST8, 'resource' => 43, 'payload' => '{}', 'createdon' => 300]);
        return [$modx, $likes];
    }

    /** 2.1 */
    public function test_likes_head_type(): void
    {
        [, $likes] = $this->likesCollectionEnv();
        self::assertSame('OrderedCollection', self::bodyOf($likes->get(self::collectionRequest('likes')))['type']);
    }

    /** 2.1 */
    public function test_likes_head_id(): void
    {
        [, $likes] = $this->likesCollectionEnv();
        self::assertSame(self::POST7 . '/likes', self::bodyOf($likes->get(self::collectionRequest('likes')))['id']);
    }

    /** 2.1 */
    public function test_likes_head_total_items(): void
    {
        [, $likes] = $this->likesCollectionEnv();
        self::assertSame(2, self::bodyOf($likes->get(self::collectionRequest('likes')))['totalItems']);
    }

    /** 2.1 */
    public function test_likes_head_first(): void
    {
        [, $likes] = $this->likesCollectionEnv();
        self::assertSame(self::POST7 . '/likes?page=1', self::bodyOf($likes->get(self::collectionRequest('likes')))['first']);
    }

    /** 2.1 */
    public function test_likes_head_has_no_items(): void
    {
        [, $likes] = $this->likesCollectionEnv();
        self::assertArrayNotHasKey('orderedItems', self::bodyOf($likes->get(self::collectionRequest('likes'))));
    }

    /** 2.2 */
    public function test_likes_page_type(): void
    {
        [, $likes] = $this->likesCollectionEnv();
        self::assertSame('OrderedCollectionPage', self::bodyOf($likes->get(self::collectionRequest('likes', 'alice', 7, 1)))['type']);
    }

    /** 2.2 */
    public function test_likes_page_id(): void
    {
        [, $likes] = $this->likesCollectionEnv();
        self::assertSame(self::POST7 . '/likes?page=1', self::bodyOf($likes->get(self::collectionRequest('likes', 'alice', 7, 1)))['id']);
    }

    /** 2.2 */
    public function test_likes_page_part_of(): void
    {
        [, $likes] = $this->likesCollectionEnv();
        self::assertSame(self::POST7 . '/likes', self::bodyOf($likes->get(self::collectionRequest('likes', 'alice', 7, 1)))['partOf']);
    }

    /** 2.2 */
    public function test_likes_page_total_items(): void
    {
        [, $likes] = $this->likesCollectionEnv();
        self::assertSame(2, self::bodyOf($likes->get(self::collectionRequest('likes', 'alice', 7, 1)))['totalItems']);
    }

    /** 2.2 */
    public function test_likes_page_newest_first(): void
    {
        [, $likes] = $this->likesCollectionEnv();
        $page = self::bodyOf($likes->get(self::collectionRequest('likes', 'alice', 7, 1)));
        self::assertSame([self::CAROL . '#likes/2', self::BOB . '#likes/1'], array_column($page['orderedItems'], 'id'));
    }

    /** 2.2 */
    public function test_likes_page_compact_item_shape(): void
    {
        [, $likes] = $this->likesCollectionEnv();
        $page = self::bodyOf($likes->get(self::collectionRequest('likes', 'alice', 7, 1)));
        self::assertSame(['id' => self::BOB . '#likes/1', 'type' => 'Like', 'actor' => self::BOB, 'object' => self::POST7], $page['orderedItems'][1]);
    }

    /** 2.2 */
    public function test_likes_page_no_next(): void
    {
        [, $likes] = $this->likesCollectionEnv();
        self::assertArrayNotHasKey('next', self::bodyOf($likes->get(self::collectionRequest('likes', 'alice', 7, 1))));
    }

    /** 2.2 */
    public function test_likes_page_no_prev(): void
    {
        [, $likes] = $this->likesCollectionEnv();
        self::assertArrayNotHasKey('prev', self::bodyOf($likes->get(self::collectionRequest('likes', 'alice', 7, 1))));
    }

    /** 2.3 */
    public function test_the_like_of_another_post_is_not_listed(): void
    {
        [, $likes] = $this->likesCollectionEnv();
        $page = self::bodyOf($likes->get(self::collectionRequest('likes', 'alice', 7, 1)));
        self::assertFalse(in_array(self::ERIN . '#likes/3', array_column($page['orderedItems'], 'id')));
    }

    // --- 3. the shares collection -------------------------------------------

    /** @return array{0: QueryApplyingModx, 1: Shares} one boost on post 7, one announce of another object */
    private function sharesCollectionEnv(): array
    {
        [$modx, , , $shares] = self::env();
        self::addInboundRow($modx, ['actor' => self::CAROL, 'type' => 'Announce', 'remoteid' => self::CAROL . '#boosts/9', 'target' => self::POST7, 'resource' => 42, 'payload' => json_encode(self::ANNOUNCE_ACTIVITY), 'createdon' => 100]);
        // an announce of something else, stored with the shared object as its target
        self::addInboundRow($modx, ['actor' => self::ERIN, 'type' => 'Announce', 'remoteid' => self::ERIN . '#boosts/1', 'target' => self::BOB . '/statuses/500', 'resource' => null, 'payload' => '{}', 'createdon' => 200]);
        return [$modx, $shares];
    }

    /** 3.1 */
    public function test_shares_head_total_items(): void
    {
        [, $shares] = $this->sharesCollectionEnv();
        self::assertSame(1, self::bodyOf($shares->get(self::collectionRequest('shares')))['totalItems']);
    }

    /** 3.1 */
    public function test_shares_head_id(): void
    {
        [, $shares] = $this->sharesCollectionEnv();
        self::assertSame(self::POST7 . '/shares', self::bodyOf($shares->get(self::collectionRequest('shares')))['id']);
    }

    /** 3.2 */
    public function test_shares_page_lists_the_boost(): void
    {
        [, $shares] = $this->sharesCollectionEnv();
        $page = self::bodyOf($shares->get(self::collectionRequest('shares', 'alice', 7, 1)));
        self::assertSame([self::CAROL . '#boosts/9'], array_column($page['orderedItems'], 'id'));
    }

    /** 3.2 */
    public function test_shares_page_item_shape(): void
    {
        [, $shares] = $this->sharesCollectionEnv();
        $page = self::bodyOf($shares->get(self::collectionRequest('shares', 'alice', 7, 1)));
        self::assertSame(['id' => self::CAROL . '#boosts/9', 'type' => 'Announce', 'actor' => self::CAROL, 'object' => self::POST7], $page['orderedItems'][0]);
    }

    /** 3.3 */
    public function test_shares_page_excludes_other_object(): void
    {
        [, $shares] = $this->sharesCollectionEnv();
        $page = self::bodyOf($shares->get(self::collectionRequest('shares', 'alice', 7, 1)));
        self::assertFalse(in_array(self::ERIN . '#boosts/1', array_column($page['orderedItems'], 'id')));
    }

    // --- 4. the replies collection -------------------------------------------

    /** @return array{0: QueryApplyingModx, 1: Replies} a reply with an id, an idless reply, and a reply to another post */
    private function repliesCollectionEnv(): array
    {
        [$modx, , , , $replies] = self::env();
        // a reply that names the post in its inReplyTo: the row carries the resource
        self::addInboundRow($modx, ['actor' => self::BOB, 'type' => 'Create', 'remoteid' => self::BOB . '/statuses/101/activity', 'target' => self::BOB . '/statuses/101', 'resource' => 42, 'payload' => json_encode(self::REPLY_ACTIVITY), 'createdon' => 100]);
        // a reply without an id: the row carries the post URI as its target
        self::addInboundRow($modx, ['actor' => self::CAROL, 'type' => 'Create', 'remoteid' => null, 'target' => self::POST7, 'resource' => 42, 'payload' => json_encode(['type' => 'Create', 'actor' => self::CAROL, 'object' => ['type' => 'Note', 'inReplyTo' => self::POST7]]), 'createdon' => 200]);
        // a reply to another post
        self::addInboundRow($modx, ['actor' => self::ERIN, 'type' => 'Create', 'remoteid' => self::ERIN . '/statuses/9/activity', 'target' => self::ERIN . '/statuses/9', 'resource' => 43, 'payload' => '{}', 'createdon' => 300]);
        return [$modx, $replies];
    }

    /** 4.1 */
    public function test_replies_head_total_items(): void
    {
        [, $replies] = $this->repliesCollectionEnv();
        self::assertSame(2, self::bodyOf($replies->get(self::collectionRequest('replies')))['totalItems']);
    }

    /** 4.1 */
    public function test_replies_head_id(): void
    {
        [, $replies] = $this->repliesCollectionEnv();
        self::assertSame(self::POST7 . '/replies', self::bodyOf($replies->get(self::collectionRequest('replies')))['id']);
    }

    /** 4.2 */
    public function test_replies_page_lists_both_replies(): void
    {
        [, $replies] = $this->repliesCollectionEnv();
        $page = self::bodyOf($replies->get(self::collectionRequest('replies', 'alice', 7, 1)));
        self::assertSame([null, self::BOB . '/statuses/101/activity'], array_column($page['orderedItems'], 'id'));
    }

    /** 4.2 */
    public function test_replies_page_excludes_other_post(): void
    {
        [, $replies] = $this->repliesCollectionEnv();
        $page = self::bodyOf($replies->get(self::collectionRequest('replies', 'alice', 7, 1)));
        self::assertFalse(in_array(self::ERIN . '/statuses/9/activity', array_column($page['orderedItems'], 'id')));
    }

    // --- 5. paging -------------------------------------------------------------

    /** @return array{0: QueryApplyingModx, 1: Likes} twelve likes to page through */
    private function likesPagingEnv(): array
    {
        [$modx, , $likes] = self::env();
        for ($i = 1; $i <= 12; $i++) {
            self::addInboundRow($modx, ['actor' => self::BOB, 'type' => 'Like', 'remoteid' => self::BOB . '#likes/' . $i, 'target' => self::POST7, 'resource' => 42, 'payload' => '{}', 'createdon' => $i]);
        }
        return [$modx, $likes];
    }

    /** 5.1 */
    public function test_likes_paging_page1_total(): void
    {
        [, $likes] = $this->likesPagingEnv();
        self::assertSame(12, self::bodyOf($likes->get(self::collectionRequest('likes', 'alice', 7, 1)))['totalItems']);
    }

    /** 5.1 */
    public function test_likes_paging_page1_items(): void
    {
        [, $likes] = $this->likesPagingEnv();
        self::assertSame(10, count(self::bodyOf($likes->get(self::collectionRequest('likes', 'alice', 7, 1)))['orderedItems']));
    }

    /** 5.1 */
    public function test_likes_paging_page1_next(): void
    {
        [, $likes] = $this->likesPagingEnv();
        self::assertSame(self::POST7 . '/likes?page=2', self::bodyOf($likes->get(self::collectionRequest('likes', 'alice', 7, 1)))['next']);
    }

    /** 5.1 */
    public function test_likes_paging_page1_no_prev(): void
    {
        [, $likes] = $this->likesPagingEnv();
        self::assertArrayNotHasKey('prev', self::bodyOf($likes->get(self::collectionRequest('likes', 'alice', 7, 1))));
    }

    /** 5.2 */
    public function test_likes_paging_page2_items(): void
    {
        [, $likes] = $this->likesPagingEnv();
        self::assertSame(2, count(self::bodyOf($likes->get(self::collectionRequest('likes', 'alice', 7, 2)))['orderedItems']));
    }

    /** 5.2 */
    public function test_likes_paging_page2_prev(): void
    {
        [, $likes] = $this->likesPagingEnv();
        self::assertSame(self::POST7 . '/likes?page=1', self::bodyOf($likes->get(self::collectionRequest('likes', 'alice', 7, 2)))['prev']);
    }

    /** 5.2 */
    public function test_likes_paging_page2_no_next(): void
    {
        [, $likes] = $this->likesPagingEnv();
        self::assertArrayNotHasKey('next', self::bodyOf($likes->get(self::collectionRequest('likes', 'alice', 7, 2))));
    }

    /** 5.2 */
    public function test_likes_paging_page2_newest_first(): void
    {
        [, $likes] = $this->likesPagingEnv();
        self::assertSame(self::BOB . '#likes/2', self::bodyOf($likes->get(self::collectionRequest('likes', 'alice', 7, 2)))['orderedItems'][0]['id']);
    }

    // --- 6. unknown posts and actors ---------------------------------------------

    /** 6 */
    #[\PHPUnit\Framework\Attributes\DataProvider('unknownCollectionProvider')]
    public function test_unknown_collections_throw_not_found(string $label, string $collection, string $alias, int $id, string $controller): void
    {
        [, , $likes, , $replies] = self::env();
        $controllers = ['likes' => $likes, 'replies' => $replies];
        try {
            $controllers[$controller]->get(self::collectionRequest($collection, $alias, $id));
            self::fail('RestfulException not thrown');
        } catch (RestfulException $e) {
            self::assertSame(404, $e->getStatusCode());
        }
    }

    public static function unknownCollectionProvider(): array
    {
        return [
            'unknown post' => ['unknown post', 'likes', 'alice', 999, 'likes'],
            'unknown actor' => ['unknown actor', 'likes', 'ghost', 7, 'likes'],
            'never published post' => ['never published post', 'replies', 'alice', 12345, 'replies'],
        ];
    }

    /** 6 — a deleted post: the Delete row is a tombstone, the collections are gone */
    public function test_deleted_post_throws_not_found(): void
    {
        [$modx, , $likes] = self::env();
        self::addActivityRow($modx, ['id' => 9, 'action' => 'Delete', 'type' => 'Tombstone', 'resource' => 42, 'actor' => 1, 'createdon' => 600]);
        try {
            $likes->get(self::collectionRequest('likes', 'alice', 9));
            self::fail('RestfulException not thrown');
        } catch (RestfulException $e) {
            self::assertSame(404, $e->getStatusCode());
        }
    }

    // --- 7. the counts on the local post object ------------------------------------

    /** @return array{0: QueryApplyingModx, 1: Likes, 2: Shares, 3: Replies} one reply, two likes and one boost on post 7 */
    private function countsEnv(): array
    {
        [$modx, , $likes, $shares, $replies] = self::env();
        self::addInboundRow($modx, ['actor' => self::BOB, 'type' => 'Like', 'remoteid' => self::BOB . '#likes/1', 'target' => self::POST7, 'resource' => 42, 'payload' => '{}', 'createdon' => 100]);
        self::addInboundRow($modx, ['actor' => self::CAROL, 'type' => 'Like', 'remoteid' => self::CAROL . '#likes/2', 'target' => self::POST7, 'resource' => 42, 'payload' => '{}', 'createdon' => 200]);
        self::addInboundRow($modx, ['actor' => self::CAROL, 'type' => 'Announce', 'remoteid' => self::CAROL . '#boosts/9', 'target' => self::POST7, 'resource' => 42, 'payload' => '{}', 'createdon' => 300]);
        self::addInboundRow($modx, ['actor' => self::BOB, 'type' => 'Create', 'remoteid' => self::BOB . '/statuses/101/activity', 'target' => self::BOB . '/statuses/101', 'resource' => 42, 'payload' => '{}', 'createdon' => 400]);
        return [$modx, $likes, $shares, $replies];
    }

    /** 7.1 */
    public function test_object_replies_collection(): void
    {
        [$modx] = $this->countsEnv();
        $object = (new ActivityBuilder($modx))->buildObject($modx->activities[0], self::OWNER);
        self::assertSame(['type' => 'Collection', 'totalItems' => 1, 'first' => self::POST7 . '/replies'], $object['replies']);
    }

    /** 7.1 */
    public function test_object_likes_collection(): void
    {
        [$modx] = $this->countsEnv();
        $object = (new ActivityBuilder($modx))->buildObject($modx->activities[0], self::OWNER);
        self::assertSame(['type' => 'Collection', 'totalItems' => 2, 'first' => self::POST7 . '/likes'], $object['likes']);
    }

    /** 7.1 */
    public function test_object_shares_collection(): void
    {
        [$modx] = $this->countsEnv();
        $object = (new ActivityBuilder($modx))->buildObject($modx->activities[0], self::OWNER);
        self::assertSame(['type' => 'Collection', 'totalItems' => 1, 'first' => self::POST7 . '/shares'], $object['shares']);
    }

    /** 7.2 */
    public function test_pre_existing_fields_untouched(): void
    {
        [$modx] = $this->countsEnv();
        $object = (new ActivityBuilder($modx))->buildObject($modx->activities[0], self::OWNER);
        self::assertSame(['id', 'type', 'url', 'name', 'summary', 'content', 'published', 'sensitive'], array_slice(array_keys($object), 0, 8));
    }

    /** 7.3 */
    public function test_likes_count_equals_collection_size(): void
    {
        [$modx, $likes] = $this->countsEnv();
        $object = (new ActivityBuilder($modx))->buildObject($modx->activities[0], self::OWNER);
        self::assertSame($object['likes']['totalItems'], self::bodyOf($likes->get(self::collectionRequest('likes')))['totalItems']);
    }

    /** 7.3 */
    public function test_shares_count_equals_collection_size(): void
    {
        [$modx, , $shares] = $this->countsEnv();
        $object = (new ActivityBuilder($modx))->buildObject($modx->activities[0], self::OWNER);
        self::assertSame($object['shares']['totalItems'], self::bodyOf($shares->get(self::collectionRequest('shares')))['totalItems']);
    }

    /** 7.3 */
    public function test_replies_count_equals_collection_size(): void
    {
        [$modx, , , $replies] = $this->countsEnv();
        $object = (new ActivityBuilder($modx))->buildObject($modx->activities[0], self::OWNER);
        self::assertSame($object['replies']['totalItems'], self::bodyOf($replies->get(self::collectionRequest('replies')))['totalItems']);
    }

    /** 7.4 */
    public function test_tombstone_has_no_collections(): void
    {
        [$modx] = $this->countsEnv();
        $deleteRow = new FakeActivity(['id' => 9, 'action' => 'Delete', 'type' => 'Tombstone', 'resource' => 0, 'actor' => 1, 'createdon' => 600]);
        $deleteRow->modx = $modx;
        $tombstone = (new ActivityBuilder($modx))->buildObject($deleteRow, self::OWNER);
        self::assertSame([], array_values(array_intersect(['replies', 'likes', 'shares'], array_keys($tombstone))));
    }

    /** 7.4 */
    public function test_tombstone_keeps_its_shape(): void
    {
        [$modx] = $this->countsEnv();
        $deleteRow = new FakeActivity(['id' => 9, 'action' => 'Delete', 'type' => 'Tombstone', 'resource' => 0, 'actor' => 1, 'createdon' => 600]);
        $deleteRow->modx = $modx;
        $tombstone = (new ActivityBuilder($modx))->buildObject($deleteRow, self::OWNER);
        self::assertSame(['id' => self::OWNER . '/posts/9', 'type' => 'Tombstone', 'published' => 'ISO(600)'], $tombstone);
    }

    // --- 8. an undone like drops out of the counts -----------------------------------

    /** 8.1 */
    public function test_undone_like_counted_before(): void
    {
        [$modx] = $this->likeDeliveredSequence();
        $object = (new ActivityBuilder($modx))->buildObject($modx->activities[0], self::OWNER);
        self::assertSame(1, $object['likes']['totalItems']);
    }

    /** 8.1 */
    public function test_undone_like_collection_holds_it_before(): void
    {
        [$modx, , $likes] = $this->likeDeliveredSequence();
        self::assertSame(1, self::bodyOf($likes->get(self::collectionRequest('likes')))['totalItems']);
    }

    /** 8.2 */
    public function test_undo_is_accepted(): void
    {
        [, , , , , , $undoResp] = $this->undoneLikeSequence();
        self::assertSame(202, $undoResp->getStatusCode());
    }

    /** 8.2 */
    public function test_undo_row_is_gone(): void
    {
        [$modx, , , , , , $undoResp] = $this->undoneLikeSequence();
        self::assertSame(0, count($modx->inbounds));
    }

    /** 8.3 */
    public function test_count_drops_after_undo(): void
    {
        [$modx] = $this->undoneLikeSequence();
        $object = (new ActivityBuilder($modx))->buildObject($modx->activities[0], self::OWNER);
        self::assertSame(0, $object['likes']['totalItems']);
    }

    /** 8.3 */
    public function test_collection_is_empty_after_undo(): void
    {
        [$modx, , $likes] = $this->undoneLikeSequence();
        self::assertSame(0, self::bodyOf($likes->get(self::collectionRequest('likes')))['totalItems']);
    }

    /** @return array{0: QueryApplyingModx, 1: Inbox, 2: Likes, 3: Shares, 4: Replies, 5: Outbox, 6: Response} the like delivered, then undone */
    private function undoneLikeSequence(): array
    {
        [$modx, $inbox, $likes, $shares, $replies, $outbox, $bobKeys] = $this->likeDeliveredSequence();
        $undoLike = [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'id' => self::BOB . '#undo/1',
            'type' => 'Undo',
            'actor' => self::BOB,
            'object' => ['id' => self::BOB . '#likes/1', 'type' => 'Like', 'actor' => self::BOB, 'object' => self::POST7],
        ];
        $resp = $inbox->post(Signature::inboxRequest(self::INBOX_URL, $undoLike, self::BOB . '#main-key', $bobKeys['private']));
        return [$modx, $inbox, $likes, $shares, $replies, $outbox, $resp];
    }

    /** @return array{0: QueryApplyingModx, 1: Inbox, 2: Likes, 3: Shares, 4: Replies, 5: Outbox, 6: array} the like delivered (and still stored) */
    private function likeDeliveredSequence(): array
    {
        $bobKeys = Keys::generate();
        [$modx, $inbox, $likes, $shares, $replies, $outbox, $log] = self::env([Http::jsonResponse(Seeds::remoteActorDoc(self::BOB, self::BOB . '/inbox', $bobKeys['public']))]);
        $inbox->post(Signature::inboxRequest(self::INBOX_URL, self::LIKE_ACTIVITY, self::BOB . '#main-key', $bobKeys['private']));
        return [$modx, $inbox, $likes, $shares, $replies, $outbox, $bobKeys];
    }

    // --- 9. one grouped count query per page -------------------------------------------

    /** @return array{0: QueryApplyingModx, 1: Outbox, 2: array} the outbox page of six posts with one like each */
    private function outboxBudgetEnv(): array
    {
        [$modx, , , , , $outbox] = self::env();
        for ($i = 1; $i <= 5; $i++) {
            self::addActivityRow($modx, ['id' => 20 + $i, 'action' => 'Create', 'type' => 'Note', 'resource' => 60 + $i, 'actor' => 1, 'public' => 1, 'createdon' => 700 + $i]);
            self::addResourceRow($modx, 60 + $i);
            self::addInboundRow($modx, ['actor' => self::BOB, 'type' => 'Like', 'remoteid' => self::BOB . '#likes/' . $i, 'target' => self::OWNER . '/posts/' . (20 + $i), 'resource' => 60 + $i, 'payload' => '{}', 'createdon' => $i]);
        }
        $modx->queries = [];
        $page = self::bodyOf($outbox->get(self::outboxRequest('alice', 1)));
        return [$modx, $outbox, $page];
    }

    /** 9.1 */
    public function test_outbox_page_holds_every_activity(): void
    {
        [, , $page] = $this->outboxBudgetEnv();
        self::assertSame(6, count($page['orderedItems']));
    }

    /** 9.1 */
    public function test_outbox_page_exactly_one_grouped_query(): void
    {
        [$modx] = $this->outboxBudgetEnv();
        self::assertSame(1, $modx->groupedQueries());
    }

    /** 9.1 — the page costs eight queries in total, however many posts it
        holds: the activities, the row that published every post of the page,
        the grouped counts, the post owners, the moderation scan of the
        counted rows, the owner's mutes, the rows not linked to a post and
        the ap_resource hashtags of the whole page */
    public function test_outbox_page_costs_eight_queries(): void
    {
        [$modx] = $this->outboxBudgetEnv();
        self::assertSame(8, count($modx->queries));
    }

    /** 9.2 */
    public function test_outbox_page_every_post_carries_its_own_count(): void
    {
        [, , $page] = $this->outboxBudgetEnv();
        $counts = [];
        foreach ($page['orderedItems'] as $item) {
            if (isset($item['object']['likes'])) {
                $counts[$item['object']['id']] = $item['object']['likes']['totalItems'];
            }
        }
        self::assertSame(1, $counts[self::OWNER . '/posts/21']);
    }

    /** 9.2 */
    public function test_outbox_page_other_posts_have_no_likes(): void
    {
        [, , $page] = $this->outboxBudgetEnv();
        $counts = [];
        foreach ($page['orderedItems'] as $item) {
            if (isset($item['object']['likes'])) {
                $counts[$item['object']['id']] = $item['object']['likes']['totalItems'];
            }
        }
        self::assertSame(0, $counts[self::POST7]);
    }

    /** 9.3 */
    public function test_grouped_query_groups_by_resource_status_type_and_target(): void
    {
        [$modx] = $this->outboxBudgetEnv();
        $grouped = array_values(array_filter($modx->queries, fn($q) => $q[0] === 'grouped'));
        self::assertSame(['resource, status, type, target'], $grouped[0][2]);
    }

    /** 9.3 */
    public function test_grouped_query_selects_the_count(): void
    {
        [$modx] = $this->outboxBudgetEnv();
        $grouped = array_values(array_filter($modx->queries, fn($q) => $q[0] === 'grouped'));
        self::assertSame(
            ['resource' => 'resource', 'status' => 'status', 'type' => 'type', 'target' => 'target', 'total' => 'COUNT(*)'],
            $grouped[0][3],
        );
    }

    /** 9.3 */
    public function test_grouped_query_reads_the_resources_of_the_page(): void
    {
        [$modx] = $this->outboxBudgetEnv();
        $grouped = array_values(array_filter($modx->queries, fn($q) => $q[0] === 'grouped'));
        $conds = $grouped[0][1][0]['conds'];
        $actual = $conds[0]['resource:IN'];
        sort($actual);
        self::assertSame([42, 61, 62, 63, 64, 65], $actual);
    }

    /** 9.3 */
    public function test_grouped_query_reads_the_uris_of_the_page(): void
    {
        [$modx] = $this->outboxBudgetEnv();
        $grouped = array_values(array_filter($modx->queries, fn($q) => $q[0] === 'grouped'));
        $conds = $grouped[0][1][0]['conds'];
        $actual = $conds[0]['OR:target:IN'];
        $expectedUris = [self::POST7, self::OWNER . '/posts/21', self::OWNER . '/posts/22', self::OWNER . '/posts/23', self::OWNER . '/posts/24', self::OWNER . '/posts/25'];
        sort($actual);
        sort($expectedUris);
        self::assertSame($expectedUris, $actual);
    }

    // --- 10. the single post path ---------------------------------------------------

    /** 10.1 */
    public function test_single_post_one_grouped_query(): void
    {
        [$modx] = $this->singlePostEnv();
        self::assertSame(1, $modx->groupedQueries());
    }

    /** 10.1 */
    public function test_single_post_count_is_read(): void
    {
        [$modx] = $this->singlePostEnv();
        $object = (new ActivityBuilder($modx))->buildObject($modx->activities[0], self::OWNER);
        self::assertSame(1, $object['likes']['totalItems']);
    }

    /** @return array{0: QueryApplyingModx} the single-post build with one like stored */
    private function singlePostEnv(): array
    {
        [$modx] = self::env();
        self::addInboundRow($modx, ['actor' => self::BOB, 'type' => 'Like', 'remoteid' => self::BOB . '#likes/1', 'target' => self::POST7, 'resource' => 42, 'payload' => '{}', 'createdon' => 100]);
        $modx->queries = [];
        (new ActivityBuilder($modx))->buildObject($modx->activities[0], self::OWNER);
        return [$modx];
    }

    // --- 11. the collection URI of the object matches the endpoint ---------------------

    /** 11 */
    #[\PHPUnit\Framework\Attributes\DataProvider('collectionControllersProvider')]
    public function test_object_first_uri_is_the_collection_uri(string $collection): void
    {
        [$modx, , $likes, $shares, $replies] = self::env();
        $object = (new ActivityBuilder($modx))->buildObject($modx->activities[0], self::OWNER);
        $controllers = ['likes' => $likes, 'shares' => $shares, 'replies' => $replies];
        $head = self::bodyOf($controllers[$collection]->get(self::collectionRequest($collection)));
        self::assertSame($object[$collection]['first'], $head['id']);
    }

    /** 11 */
    #[\PHPUnit\Framework\Attributes\DataProvider('collectionControllersProvider')]
    public function test_endpoint_points_at_its_first_page(string $collection): void
    {
        [$modx, , $likes, $shares, $replies] = self::env();
        $object = (new ActivityBuilder($modx))->buildObject($modx->activities[0], self::OWNER);
        $controllers = ['likes' => $likes, 'shares' => $shares, 'replies' => $replies];
        $head = self::bodyOf($controllers[$collection]->get(self::collectionRequest($collection)));
        self::assertSame($head['id'] . '?page=1', $head['first']);
    }

    public static function collectionControllersProvider(): array
    {
        return [
            'replies' => ['replies'],
            'likes' => ['likes'],
            'shares' => ['shares'],
        ];
    }

    /** 11 */
    public function test_unpublished_post_throws_not_found(): void
    {
        [$modx, , $likes] = self::env();
        self::addResourceRow($modx, 42, ['published' => 0]);
        try {
            $likes->get(self::collectionRequest('likes'));
            self::fail('RestfulException not thrown');
        } catch (RestfulException $e) {
            self::assertSame(404, $e->getStatusCode());
        }
    }

    /** 11 */
    public function test_unpublished_post_has_no_collections(): void
    {
        [$modx] = self::env();
        self::addResourceRow($modx, 42, ['published' => 0]);
        $object = (new ActivityBuilder($modx))->buildObject($modx->activities[0], self::OWNER);
        self::assertSame([], array_values(array_intersect(['replies', 'likes', 'shares'], array_keys($object))));
    }

    /** 11 */
    #[\PHPUnit\Framework\Attributes\DataProvider('routesProvider')]
    public function test_route_is_registered(string $collection, string $class): void
    {
        $routes = file_get_contents(dirname(__DIR__, 3) . '/config/routes.php');
        self::assertTrue(str_contains($routes, "self::ID . '/" . $collection . "', " . $class . "::class"));
    }

    public static function routesProvider(): array
    {
        return [
            'replies' => ['replies', 'Replies'],
            'likes' => ['likes', 'Likes'],
            'shares' => ['shares', 'Shares'],
        ];
    }

    // --- O1. the count is posts, not activity rows (ap_outbox_posts) ---------------

    /** O1 — public rows: r42 Create + 2 Updates, r43 Create downgraded to
        followers by a newer Update, r44 Create + Delete, r45 Create + Delete +
        Create (republished). The downgraded r43 and the followers-only r99 stay
        out of the anonymous outbox. */
    public function test_posts_root_is_the_collection(): void
    {
        [$root] = $this->postsOutboxEnv();
        self::assertSame(['OrderedCollection', self::OWNER . '/outbox'], [$root['type'], $root['id']]);
    }

    /** O1 */
    public function test_posts_root_counts_posts_not_rows(): void
    {
        [$root] = $this->postsOutboxEnv();
        self::assertSame(2, $root['totalItems']);
    }

    /** O1 */
    public function test_posts_root_points_at_first_page(): void
    {
        [$root] = $this->postsOutboxEnv();
        self::assertSame(self::OWNER . '/outbox?page=1', $root['first']);
    }

    /** O1 */
    public function test_posts_root_carries_no_items(): void
    {
        [$root] = $this->postsOutboxEnv();
        self::assertArrayNotHasKey('orderedItems', $root);
    }

    /** @return array{0: array, 1: array, 2: QueryApplyingModx, 3: Outbox} the posts-only outbox with its seeded rows and the first page */
    private function postsOutboxEnv(): array
    {
        [$modx, $outbox] = self::outboxEnv();
        $rows = [
            ['id' => 1, 'resource' => 42, 'createdon' => 500],
            ['id' => 2, 'action' => 'Update', 'resource' => 42, 'createdon' => 600],
            ['id' => 3, 'action' => 'Update', 'resource' => 42, 'createdon' => 700],
            ['id' => 4, 'resource' => 43, 'createdon' => 800],
            ['id' => 5, 'resource' => 44, 'createdon' => 500],
            ['id' => 6, 'action' => 'Delete', 'type' => 'Tombstone', 'resource' => 44, 'createdon' => 900],
            ['id' => 7, 'resource' => 45, 'createdon' => 400],
            ['id' => 8, 'action' => 'Delete', 'type' => 'Tombstone', 'resource' => 45, 'createdon' => 450],
            ['id' => 9, 'resource' => 45, 'createdon' => 1000],
            ['id' => 10, 'action' => 'Update', 'resource' => 43, 'public' => 0, 'createdon' => 1100],
            ['id' => 11, 'resource' => 99, 'public' => 0, 'createdon' => 1200],
        ];
        foreach ($rows as $row) {
            self::addActivityRow($modx, $row + ['action' => 'Create', 'type' => 'Note', 'actor' => 1, 'public' => 1]);
        }
        foreach ([42, 43, 45] as $resourceId) {
            self::addResourceRow($modx, $resourceId);
        }
        $root = self::bodyOf($outbox->get(self::rawOutboxRequest()));
        $page = self::bodyOf($outbox->get(self::rawOutboxRequest('page=1')));
        return [$root, $page, $modx, $outbox];
    }

    /** O2 */
    public function test_posts_page_is_a_page_of_the_collection(): void
    {
        [, $page] = $this->postsOutboxEnv();
        self::assertSame(
            ['OrderedCollectionPage', self::OWNER . '/outbox?page=1', self::OWNER . '/outbox'],
            [$page['type'], $page['id'], $page['partOf']],
        );
    }

    /** O2 */
    public function test_posts_page_deleted_post_not_listed(): void
    {
        [, $page] = $this->postsOutboxEnv();
        $ids = array_column($page['orderedItems'], 'id');
        self::assertFalse(in_array(self::OWNER . '/posts/5/activity', $ids));
    }

    /** O2 */
    public function test_posts_page_republished_listed_once(): void
    {
        [, $page] = $this->postsOutboxEnv();
        $ids = array_column($page['orderedItems'], 'id');
        self::assertSame(
            [self::OWNER . '/posts/9/activity'],
            array_values(array_filter($ids, fn($id) => str_starts_with($id, self::OWNER . '/posts/7') || str_starts_with($id, self::OWNER . '/posts/9'))),
        );
    }

    /** O2 */
    public function test_posts_page_items_are_two_creates_newest_first(): void
    {
        [, $page] = $this->postsOutboxEnv();
        self::assertSame(
            [
                self::OWNER . '/posts/9/activity',
                self::OWNER . '/posts/1/activity',
            ],
            array_column($page['orderedItems'], 'id'),
        );
    }

    /** O2 — the older public Create of a downgraded post must not leak it into the outbox */
    public function test_posts_page_downgraded_post_not_listed(): void
    {
        [, $page] = $this->postsOutboxEnv();
        $ids = array_column($page['orderedItems'], 'id');
        self::assertFalse(in_array(self::OWNER . '/posts/4/activity', $ids));
    }

    /** O2 */
    public function test_posts_page_no_update_or_tombstone_items(): void
    {
        [, $page] = $this->postsOutboxEnv();
        self::assertSame(['Create'], array_values(array_unique(array_column($page['orderedItems'], 'type'))));
    }

    /** O2 */
    public function test_posts_page_items_match_the_count(): void
    {
        [, $page] = $this->postsOutboxEnv();
        self::assertSame($page['totalItems'], count($page['orderedItems']));
    }

    /** O2 — the edited post keeps the id of its publication and renders the live note */
    public function test_posts_page_edited_post_is_its_create_activity(): void
    {
        [, $page] = $this->postsOutboxEnv();
        $item42 = $page['orderedItems'][1];
        self::assertSame([self::POST1 . '/activity', 'ISO(500)'], [$item42['id'], $item42['published']]);
    }

    /** O2 */
    public function test_posts_page_edited_post_publication_object_id(): void
    {
        [, $page] = $this->postsOutboxEnv();
        self::assertSame(self::POST1, $page['orderedItems'][1]['object']['id']);
    }

    /** O2 */
    public function test_posts_page_edited_post_renders_live_content(): void
    {
        [, $page] = $this->postsOutboxEnv();
        $item42 = $page['orderedItems'][1];
        self::assertSame(['P42', 'CONTENT-42'], [$item42['object']['name'], $item42['object']['content']]);
    }

    // --- O3. paging: every page adds up to the count --------------------------------

    /** @return array{0: QueryApplyingModx, 1: Outbox} twelve visible posts (three edited, one tombstoned extra) */
    private function postsPagingEnv(): array
    {
        [$modx, $outbox] = self::outboxEnv();
        for ($i = 1; $i <= 12; $i++) {
            self::addActivityRow($modx, ['id' => 30 + $i, 'resource' => 50 + $i, 'createdon' => 2000 - $i * 10, 'action' => 'Create', 'type' => 'Note', 'actor' => 1, 'public' => 1]);
            if ($i <= 3) {
                self::addActivityRow($modx, ['id' => 60 + $i, 'action' => 'Update', 'resource' => 50 + $i, 'createdon' => 2500 + $i, 'type' => 'Note', 'actor' => 1, 'public' => 1]);
            }
        }
        self::addActivityRow($modx, ['id' => 70, 'resource' => 66, 'createdon' => 500, 'action' => 'Create', 'type' => 'Note', 'actor' => 1, 'public' => 1]);
        self::addActivityRow($modx, ['id' => 71, 'action' => 'Delete', 'type' => 'Tombstone', 'resource' => 66, 'createdon' => 700, 'actor' => 1, 'public' => 1]);
        foreach (range(51, 62) as $resourceId) {
            self::addResourceRow($modx, $resourceId);
        }
        return [$modx, $outbox];
    }

    /** O3 */
    public function test_posts_paging_root_counts_twelve(): void
    {
        [, $outbox] = $this->postsPagingEnv();
        self::assertSame(12, self::bodyOf($outbox->get(self::rawOutboxRequest()))['totalItems']);
    }

    /** O3 */
    public function test_posts_paging_page1_holds_ten(): void
    {
        [, $outbox] = $this->postsPagingEnv();
        self::assertSame(10, count(self::bodyOf($outbox->get(self::rawOutboxRequest('page=1')))['orderedItems']));
    }

    /** O3 */
    public function test_posts_paging_page1_links_on(): void
    {
        [, $outbox] = $this->postsPagingEnv();
        self::assertSame(self::OWNER . '/outbox?page=2', self::bodyOf($outbox->get(self::rawOutboxRequest('page=1')))['next']);
    }

    /** O3 */
    public function test_posts_paging_page1_no_prev(): void
    {
        [, $outbox] = $this->postsPagingEnv();
        self::assertArrayNotHasKey('prev', self::bodyOf($outbox->get(self::rawOutboxRequest('page=1'))));
    }

    /** O3 */
    public function test_posts_paging_page1_keeps_count(): void
    {
        [, $outbox] = $this->postsPagingEnv();
        self::assertSame(12, self::bodyOf($outbox->get(self::rawOutboxRequest('page=1')))['totalItems']);
    }

    /** O3 */
    public function test_posts_paging_page2_holds_rest(): void
    {
        [, $outbox] = $this->postsPagingEnv();
        self::assertSame(2, count(self::bodyOf($outbox->get(self::rawOutboxRequest('page=2')))['orderedItems']));
    }

    /** O3 */
    public function test_posts_paging_page2_links_back(): void
    {
        [, $outbox] = $this->postsPagingEnv();
        self::assertSame(self::OWNER . '/outbox?page=1', self::bodyOf($outbox->get(self::rawOutboxRequest('page=2')))['prev']);
    }

    /** O3 */
    public function test_posts_paging_page2_stops_paging(): void
    {
        [, $outbox] = $this->postsPagingEnv();
        self::assertArrayNotHasKey('next', self::bodyOf($outbox->get(self::rawOutboxRequest('page=2'))));
    }

    /** O3 */
    public function test_posts_paging_pages_sum_to_the_count(): void
    {
        [, $outbox] = $this->postsPagingEnv();
        $page1 = self::bodyOf($outbox->get(self::rawOutboxRequest('page=1')));
        $page2 = self::bodyOf($outbox->get(self::rawOutboxRequest('page=2')));
        $allIds = array_merge(array_column($page1['orderedItems'], 'id'), array_column($page2['orderedItems'], 'id'));
        $expectedIds = array_map(fn($i) => self::OWNER . '/posts/' . (30 + $i) . '/activity', range(1, 12));
        self::assertSame($expectedIds, $allIds);
    }

    /** O3 */
    public function test_posts_paging_no_update_or_tombstone_on_any_page(): void
    {
        [, $outbox] = $this->postsPagingEnv();
        $page1 = self::bodyOf($outbox->get(self::rawOutboxRequest('page=1')));
        $page2 = self::bodyOf($outbox->get(self::rawOutboxRequest('page=2')));
        self::assertSame(['Create'], array_values(array_unique(array_merge(
            array_column($page1['orderedItems'], 'type'),
            array_column($page2['orderedItems'], 'type'),
        ))));
    }

    /** O3 — a page past the end is empty but keeps its skeleton */
    public function test_posts_paging_page3_is_empty(): void
    {
        [, $outbox] = $this->postsPagingEnv();
        self::assertSame([], self::bodyOf($outbox->get(self::rawOutboxRequest('page=3')))['orderedItems']);
    }

    /** O3 */
    public function test_posts_paging_page3_has_no_next(): void
    {
        [, $outbox] = $this->postsPagingEnv();
        self::assertArrayNotHasKey('next', self::bodyOf($outbox->get(self::rawOutboxRequest('page=3'))));
    }

    /** O3 */
    public function test_posts_paging_page3_links_back(): void
    {
        [, $outbox] = $this->postsPagingEnv();
        self::assertSame(self::OWNER . '/outbox?page=2', self::bodyOf($outbox->get(self::rawOutboxRequest('page=3')))['prev']);
    }

    // --- O4. a Misskey-style ?page=true gets items -----------------------------------

    /** O4 */
    public function test_page_true_is_the_first_page(): void
    {
        [, $outbox] = $this->postsPagingEnv();
        $truePage = self::bodyOf($outbox->get(self::rawOutboxRequest('page=true')));
        self::assertSame(
            ['OrderedCollectionPage', self::OWNER . '/outbox?page=1', self::OWNER . '/outbox'],
            [$truePage['type'], $truePage['id'], $truePage['partOf']],
        );
    }

    /** O4 */
    public function test_page_true_carries_the_first_ten_items(): void
    {
        [, $outbox] = $this->postsPagingEnv();
        self::assertSame(10, count(self::bodyOf($outbox->get(self::rawOutboxRequest('page=true')))['orderedItems']));
    }

    /** O4 */
    public function test_page_true_keeps_the_count(): void
    {
        [, $outbox] = $this->postsPagingEnv();
        self::assertSame(12, self::bodyOf($outbox->get(self::rawOutboxRequest('page=true')))['totalItems']);
    }

    /** O4 */
    public function test_page_false_is_the_root(): void
    {
        [, $outbox] = $this->postsPagingEnv();
        $falsePage = self::bodyOf($outbox->get(self::rawOutboxRequest('page=false')));
        self::assertSame(['OrderedCollection', 12], [$falsePage['type'], $falsePage['totalItems']]);
    }

    /** O4 */
    public function test_page_false_carries_no_items(): void
    {
        [, $outbox] = $this->postsPagingEnv();
        self::assertArrayNotHasKey('orderedItems', self::bodyOf($outbox->get(self::rawOutboxRequest('page=false'))));
    }

    /** O4 */
    public function test_no_page_param_is_the_root_too(): void
    {
        [, $outbox] = $this->postsPagingEnv();
        $falsePage = self::bodyOf($outbox->get(self::rawOutboxRequest('page=false')));
        $absentPage = self::bodyOf($outbox->get(self::rawOutboxRequest()));
        self::assertSame($falsePage, $absentPage);
    }
}

/**
 * The actor with the magic property read the Outbox builds its query with
 * ($actor->id) — the ArrayRow fake answers through get().
 */
final class MagicActor extends FakeActor
{
    public function __get($name)
    {
        return $this->get($name);
    }
}

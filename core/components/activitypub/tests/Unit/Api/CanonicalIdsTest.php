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
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActivity;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeCacheManager;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeFactory;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeInbound;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeResource;
use MatDave\ActivityPub\Tests\Support\Fakes\MagicActor;
use MatDave\ActivityPub\Tests\Support\Fakes\QueryApplyingModx;
use MatDave\ActivityPub\Tests\Support\Http;
use MatDave\ActivityPub\Tests\Support\Keys;
use MatDave\ActivityPub\Tests\Support\RequestLog;
use MatDave\ActivityPub\Tests\Support\Seeds;
use MatDave\ActivityPub\Tests\Support\Signature;
use MatDave\ActivityPub\Utils\ActivityBuilder;
use MatDave\ActivityPub\Utils\TargetResolver;
use PHPUnit\Framework\TestCase;

/**
 * Phase 4c: the object id of a post is stable across edits (the Update row
 * carries the publication id), the tombstone keeps the canonical id, the
 * canonical id map costs one query per page, the fallback for resources
 * without a Create row, the per-actor scoping, the inbound target
 * normalization (permalink and Update-row aliases) and the undo of a
 * normalized like.
 *
 * Port of tests/ap_phase4c_test.php — one test method per old check(), the
 * old label (1.1, 2.1, ...) named in a comment on the matching assertion.
 * Byte-exact JSON stays byte-exact.
 */
final class CanonicalIdsTest extends TestCase
{
    private const OWNER = 'https://social.mysite.tld/activitypub/users/alice';
    private const OWNER_DAVE = 'https://social.mysite.tld/activitypub/users/dave';
    private const POST7 = 'https://social.mysite.tld/activitypub/users/alice/posts/7';
    private const PERMALINK7 = 'https://social.mysite.tld/r42';
    private const UPDATE7 = 'https://social.mysite.tld/activitypub/users/alice/posts/12';
    private const BOB = 'https://remote.example/bob';
    private const CAROL = 'https://remote.example/carol';
    private const ERIN = 'https://remote.example/@erin';
    private const INBOX_URL = 'https://social.mysite.tld/activitypub/users/alice/inbox';

    /**
     * Fresh environment: alice (1) publishes post 7 on resource 42, dave
     * (2) post 8 on resource 43.
     *
     * @return array{0: QueryApplyingModx, 1: Inbox, 2: Likes, 3: Shares, 4: Replies, 5: Outbox, 6: RequestLog}
     */
    private static function env(array $responses = []): array
    {
        $log = new RequestLog();
        $modx = new QueryApplyingModx(['site_url' => Seeds::SITE_URL]);
        $modx->cacheManager = new FakeCacheManager();
        $modx->actors[] = self::actor($modx, 'alice', 1);
        $modx->actors[] = self::actor($modx, 'dave', 2);
        self::addActivityRow($modx, ['id' => 7, 'action' => 'Create', 'type' => 'Note', 'resource' => 42, 'actor' => 1, 'public' => 1, 'createdon' => 500]);
        self::addActivityRow($modx, ['id' => 8, 'action' => 'Create', 'type' => 'Note', 'resource' => 43, 'actor' => 2, 'public' => 1, 'createdon' => 500]);
        self::addResourceRow($modx, 42);
        self::addResourceRow($modx, 43);
        $config = new Configuration(['base_path_manage' => '/activitypub']);
        $inbox = new Inbox($modx, new FakeFactory(), $config, Http::client($responses, $log), new HttpFactory());
        return [
            $modx,
            $inbox,
            new Likes($modx, new FakeFactory(), $config),
            new Shares($modx, new FakeFactory(), $config),
            new Replies($modx, new FakeFactory(), $config),
            new Outbox($modx, new FakeFactory(), $config),
            $log,
        ];
    }

    private static function actor(QueryApplyingModx $modx, string $username, int $id): MagicActor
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

    private static function addActivityRow(QueryApplyingModx $modx, array $data): FakeActivity
    {
        $row = new FakeActivity($data);
        $row->modx = $modx;
        $modx->activities[] = $row;
        return $row;
    }

    private static function addResourceRow(QueryApplyingModx $modx, int $id, array $data = []): FakeResource
    {
        $row = new FakeResource($data + ['id' => $id, 'pagetitle' => 'P' . $id, 'description' => 'D' . $id, 'publishedon' => 1000, 'editedon' => 2000, 'published' => 1, 'deleted' => 0]);
        $modx->resources[$id] = $row;
        return $row;
    }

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

    private static function bodyOf($response): array
    {
        return json_decode((string)$response->getBody(), true);
    }

    /**
     * The canonical id map queries: one Create-row lookup per built page.
     */
    private static function canonicalQueries(QueryApplyingModx $modx): int
    {
        $n = 0;
        foreach ($modx->queries as $query) {
            if ($query[0] !== 'select' || $query[1] !== 'activity') {
                continue;
            }
            foreach ((array)$query[2] as $call) {
                $conds = $call['conds'] ?? [];
                // the canonical-id query is scoped to the page's actors; the
                // moderation owner lookup (any actor) is not a canonical query
                if (($conds['action'] ?? null) === 'Create' && isset($conds['resource:IN']) && isset($conds['actor:IN'])) {
                    $n++;
                }
            }
        }
        return $n;
    }

    // --- 1. an edit keeps the object id of the post --------------------------

    /** @return array{0: QueryApplyingModx, 1: FakeActivity} the env with the row-12 edit stored */
    private function editedEnv(): array
    {
        [$modx] = self::env();
        $edit = self::addActivityRow($modx, ['id' => 12, 'action' => 'Update', 'type' => 'Note', 'resource' => 42, 'actor' => 1, 'public' => 1, 'createdon' => 600]);
        return [$modx, $edit];
    }

    /** 1.1 */
    public function test_created_object_id(): void
    {
        [$modx] = $this->editedEnv();
        self::assertSame(self::POST7, (new ActivityBuilder($modx))->buildObject($modx->activities[0], self::OWNER)['id']);
    }

    /** 1.2 */
    public function test_updated_object_id_is_the_same(): void
    {
        [$modx, $edit] = $this->editedEnv();
        self::assertSame(self::POST7, (new ActivityBuilder($modx))->buildObject($edit, self::OWNER)['id']);
    }

    /** 1.3 */
    public function test_edit_keeps_the_pre_existing_fields(): void
    {
        [$modx, $edit] = $this->editedEnv();
        $updated = (new ActivityBuilder($modx))->buildObject($edit, self::OWNER);
        self::assertSame(['id', 'type', 'url', 'name', 'summary', 'content', 'published', 'sensitive'], array_slice(array_keys($updated), 0, 8));
    }

    /** 1.4 */
    public function test_update_activity_keeps_its_own_id(): void
    {
        [$modx, $edit] = $this->editedEnv();
        $modx->queries = [];
        self::assertSame(self::OWNER . '/posts/12/activity', (new ActivityBuilder($modx))->buildActivity($edit, self::OWNER)['id']);
    }

    /** 1.5 */
    public function test_update_activity_object_id_is_the_publication_id(): void
    {
        [$modx, $edit] = $this->editedEnv();
        self::assertSame(self::POST7, (new ActivityBuilder($modx))->buildActivity($edit, self::OWNER)['object']['id']);
    }

    /** 1.6 */
    public function test_create_activity_id(): void
    {
        [$modx] = $this->editedEnv();
        self::assertSame(self::POST7 . '/activity', (new ActivityBuilder($modx))->buildActivity($modx->activities[0], self::OWNER)['id']);
    }

    /** 1.7 */
    public function test_canonical_helper_agrees(): void
    {
        self::assertSame(self::POST7, ActivityBuilder::postUri(self::OWNER, 7));
    }

    /** 1.8 */
    public function test_activity_uri_helper_agrees(): void
    {
        self::assertSame(self::OWNER . '/posts/12/activity', ActivityBuilder::activityUri(self::OWNER, 12));
    }

    // --- 2. the tombstone carries the canonical id ----------------------------

    /** 2.1 */
    public function test_tombstone_id_is_the_publication_id(): void
    {
        [$modx, $delete] = $this->tombstoneEnv();
        self::assertSame(self::POST7, (new ActivityBuilder($modx))->buildObject($delete, self::OWNER)['id']);
    }

    /** 2.2 */
    public function test_tombstone_keeps_its_shape(): void
    {
        [$modx, $delete] = $this->tombstoneEnv();
        self::assertSame(
            ['id' => self::POST7, 'type' => 'Tombstone', 'published' => 'ISO(700)'],
            (new ActivityBuilder($modx))->buildObject($delete, self::OWNER),
        );
    }

    /** 2.3 */
    public function test_delete_activity_keeps_its_own_id(): void
    {
        [$modx, $delete] = $this->tombstoneEnv();
        self::assertSame(self::OWNER . '/posts/13/activity', (new ActivityBuilder($modx))->buildActivity($delete, self::OWNER)['id']);
    }

    /** 2.4 */
    public function test_tombstone_without_resource_keeps_its_own_id(): void
    {
        [$modx] = $this->tombstoneEnv();
        $orphan = new FakeActivity(['id' => 14, 'action' => 'Delete', 'type' => 'Tombstone', 'resource' => 0, 'actor' => 1, 'createdon' => 800]);
        $orphan->modx = $modx;
        self::assertSame(self::OWNER . '/posts/14', (new ActivityBuilder($modx))->buildObject($orphan, self::OWNER)['id']);
    }

    /** @return array{0: QueryApplyingModx, 1: FakeActivity} the env with resource 42 unpublished and a delete row stored */
    private function tombstoneEnv(): array
    {
        [$modx] = self::env();
        // a delete row only exists for a resource that is gone or unpublished
        self::addResourceRow($modx, 42, ['published' => 0]);
        $delete = self::addActivityRow($modx, ['id' => 13, 'action' => 'Delete', 'type' => 'Tombstone', 'resource' => 42, 'actor' => 1, 'createdon' => 700]);
        return [$modx, $delete];
    }

    // --- 3. the resolver returns the canonical URI ----------------------------

    /** 3.1 */
    public function test_post_uri_resolves_to_canonical_uri(): void
    {
        [$modx] = $this->resolverEnv();
        self::assertSame(self::POST7, (new TargetResolver($modx, '/activitypub'))->resolve(self::POST7)['uri'] ?? null);
    }

    /** 3.2 */
    public function test_edit_uri_resolves_to_canonical_uri(): void
    {
        [$modx] = $this->resolverEnv();
        self::assertSame(self::POST7, (new TargetResolver($modx, '/activitypub'))->resolve(self::UPDATE7)['uri'] ?? null);
    }

    /** 3.3 */
    public function test_edit_activity_uri_resolves_to_canonical_uri(): void
    {
        [$modx] = $this->resolverEnv();
        self::assertSame(self::POST7, (new TargetResolver($modx, '/activitypub'))->resolve(self::UPDATE7 . '/activity')['uri'] ?? null);
    }

    /** 3.4 */
    public function test_permalink_resolves_to_canonical_uri(): void
    {
        [$modx] = $this->resolverEnv();
        self::assertSame(self::POST7, (new TargetResolver($modx, '/activitypub'))->resolve(self::PERMALINK7)['uri'] ?? null);
    }

    /** 3.5 */
    public function test_permalink_resolves_to_the_post(): void
    {
        [$modx] = $this->resolverEnv();
        $r = (new TargetResolver($modx, '/activitypub'))->resolve(self::PERMALINK7);
        self::assertSame([7, 42], $r === null ? null : [$r['activity']->get('id'), $r['resource']?->get('id')]);
    }

    /** 3.6 */
    public function test_remote_uri_does_not_resolve(): void
    {
        [$modx] = $this->resolverEnv();
        self::assertNull((new TargetResolver($modx, '/activitypub'))->resolve(self::BOB . '/statuses/101'));
    }

    /** 3.7 */
    public function test_unknown_permalink_does_not_resolve(): void
    {
        [$modx] = $this->resolverEnv();
        self::assertNull((new TargetResolver($modx, '/activitypub'))->resolve('https://social.mysite.tld/r999'));
    }

    /** @return array{0: QueryApplyingModx} the env with the row-12 edit, for the resolver */
    private function resolverEnv(): array
    {
        [$modx] = $this->editedEnv();
        return [$modx];
    }

    // --- 4. the canonical id map costs one query per page ----------------------

    /** @return array{0: QueryApplyingModx, 1: array} the outbox page of ten edited posts, queries reset before */
    private function budgetEnv(int $posts, int $page): array
    {
        [$modx, , , , , $outbox] = self::env();
        for ($i = 1; $i <= $posts; $i++) {
            self::addActivityRow($modx, ['id' => 20 + $i, 'action' => 'Create', 'type' => 'Note', 'resource' => 60 + $i, 'actor' => 1, 'public' => 1, 'createdon' => 700 + $i]);
            self::addActivityRow($modx, ['id' => 40 + $i, 'action' => 'Update', 'type' => 'Note', 'resource' => 60 + $i, 'actor' => 1, 'public' => 1, 'createdon' => 900 + $i]);
            self::addResourceRow($modx, 60 + $i);
        }
        $modx->queries = [];
        $pageBody = self::bodyOf($outbox->get(self::outboxRequest('alice', $page)));
        return [$modx, $pageBody];
    }

    /** 4.1 */
    public function test_page_holds_the_ten_newest_activities(): void
    {
        [, $page] = $this->budgetEnv(10, 1);
        self::assertSame(10, count($page['orderedItems']));
    }

    /** 4.2 */
    public function test_one_canonical_id_query_for_the_whole_page(): void
    {
        [$modx] = $this->budgetEnv(10, 1);
        self::assertSame(1, self::canonicalQueries($modx));
    }

    /** 4.3 */
    public function test_one_grouped_count_query_for_the_whole_page(): void
    {
        [$modx] = $this->budgetEnv(10, 1);
        self::assertSame(1, $modx->groupedQueries());
    }

    /** 4.4 */
    public function test_no_update_appears_as_an_outbox_item(): void
    {
        [, $page] = $this->budgetEnv(10, 1);
        $updateItems = array_values(array_filter($page['orderedItems'], fn($item) => $item['type'] === 'Update'));
        self::assertSame(0, count($updateItems));
    }

    /** 4.5 — twenty posts on one page cost the same single query */
    public function test_twenty_posts_still_cost_one_canonical_id_query(): void
    {
        [$modx] = $this->budgetEnv(20, 2);
        self::assertSame(1, self::canonicalQueries($modx));
    }

    /** 4.6 */
    public function test_outbox_page_limited_to_ten(): void
    {
        [$modx, , , , , $outbox] = self::env();
        for ($i = 1; $i <= 20; $i++) {
            self::addActivityRow($modx, ['id' => 20 + $i, 'action' => 'Create', 'type' => 'Note', 'resource' => 60 + $i, 'actor' => 1, 'public' => 1, 'createdon' => 700 + $i]);
            self::addResourceRow($modx, 60 + $i);
        }
        self::assertSame(10, count(self::bodyOf($outbox->get(self::outboxRequest('alice', 1)))['orderedItems']));
    }

    /** 4.7 — the single post path without priming */
    public function test_one_canonical_id_query_for_a_single_post(): void
    {
        [$modx] = self::env();
        $modx->queries = [];
        (new ActivityBuilder($modx))->buildObject($modx->activities[0], self::OWNER);
        self::assertSame(1, self::canonicalQueries($modx));
    }

    /** 4.8 */
    public function test_repeated_build_reuses_the_map(): void
    {
        [$modx] = self::env();
        $modx->queries = [];
        $builder = new ActivityBuilder($modx);
        $builder->buildObject($modx->activities[0], self::OWNER);
        $builder->buildObject($modx->activities[0], self::OWNER);
        self::assertSame(1, self::canonicalQueries($modx));
    }

    // --- 5. a resource without a create row falls back to its earliest row -------

    /** 5.1 */
    public function test_object_id_is_the_earliest_row_of_the_resource(): void
    {
        [$modx] = self::env();
        $legacy = self::addActivityRow($modx, ['id' => 30, 'action' => 'Update', 'type' => 'Note', 'resource' => 70, 'actor' => 1, 'public' => 1, 'createdon' => 60]);
        self::addActivityRow($modx, ['id' => 29, 'action' => 'Update', 'type' => 'Note', 'resource' => 70, 'actor' => 1, 'public' => 1, 'createdon' => 50]);
        self::addResourceRow($modx, 70);
        self::assertSame(self::OWNER . '/posts/29', (new ActivityBuilder($modx))->buildObject($legacy, self::OWNER)['id']);
    }

    /** 5.2 */
    public function test_the_older_row_agrees(): void
    {
        [$modx] = self::env();
        self::addActivityRow($modx, ['id' => 30, 'action' => 'Update', 'type' => 'Note', 'resource' => 70, 'actor' => 1, 'public' => 1, 'createdon' => 60]);
        $older = self::addActivityRow($modx, ['id' => 29, 'action' => 'Update', 'type' => 'Note', 'resource' => 70, 'actor' => 1, 'public' => 1, 'createdon' => 50]);
        self::addResourceRow($modx, 70);
        self::assertSame(self::OWNER . '/posts/29', (new ActivityBuilder($modx))->buildObject($older, self::OWNER)['id']);
    }

    // --- 6. the canonical id is scoped per actor and the oldest create wins ------

    /** 6.1 */
    public function test_create_row_of_actor_1_keeps_its_id(): void
    {
        [$modx] = self::env();
        self::addActivityRow($modx, ['id' => 40, 'action' => 'Create', 'type' => 'Note', 'resource' => 50, 'actor' => 1, 'public' => 1, 'createdon' => 100]);
        self::addActivityRow($modx, ['id' => 41, 'action' => 'Update', 'type' => 'Note', 'resource' => 50, 'actor' => 2, 'public' => 1, 'createdon' => 200]);
        self::addResourceRow($modx, 50);
        self::assertSame(self::OWNER . '/posts/40', (new ActivityBuilder($modx))->buildObject($modx->activities[2], self::OWNER)['id']);
    }

    /** 6.2 */
    public function test_update_of_actor_2_falls_back_to_its_own_row(): void
    {
        [$modx] = self::env();
        self::addActivityRow($modx, ['id' => 40, 'action' => 'Create', 'type' => 'Note', 'resource' => 50, 'actor' => 1, 'public' => 1, 'createdon' => 100]);
        self::addActivityRow($modx, ['id' => 41, 'action' => 'Update', 'type' => 'Note', 'resource' => 50, 'actor' => 2, 'public' => 1, 'createdon' => 200]);
        self::addResourceRow($modx, 50);
        self::assertSame(self::OWNER_DAVE . '/posts/41', (new ActivityBuilder($modx))->buildObject($modx->activities[3], self::OWNER_DAVE)['id']);
    }

    /** 6.3 — a duplicate create row: the oldest one wins, whatever the id order is */
    public function test_oldest_create_row_wins_over_lowest_id(): void
    {
        [$modx] = self::env();
        self::addActivityRow($modx, ['id' => 40, 'action' => 'Create', 'type' => 'Note', 'resource' => 51, 'actor' => 1, 'public' => 1, 'createdon' => 900]);
        self::addActivityRow($modx, ['id' => 45, 'action' => 'Create', 'type' => 'Note', 'resource' => 51, 'actor' => 1, 'public' => 1, 'createdon' => 100]);
        self::addResourceRow($modx, 51);
        self::assertSame(self::OWNER . '/posts/45', (new ActivityBuilder($modx))->buildObject($modx->activities[2], self::OWNER)['id']);
    }

    /** @return array{0: QueryApplyingModx} the cross-actor fallback env, canonical ids primed over every row */
    private function crossActorEnv(): array
    {
        [$modx] = self::env();
        self::addActivityRow($modx, ['id' => 70, 'action' => 'Update', 'type' => 'Note', 'resource' => 70, 'actor' => 1, 'public' => 1, 'createdon' => 50]);
        self::addActivityRow($modx, ['id' => 71, 'action' => 'Create', 'type' => 'Note', 'resource' => 71, 'actor' => 2, 'public' => 1, 'createdon' => 100]);
        self::addActivityRow($modx, ['id' => 72, 'action' => 'Update', 'type' => 'Note', 'resource' => 71, 'actor' => 2, 'public' => 1, 'createdon' => 10]);
        self::addActivityRow($modx, ['id' => 73, 'action' => 'Update', 'type' => 'Note', 'resource' => 71, 'actor' => 1, 'public' => 1, 'createdon' => 20]);
        self::addActivityRow($modx, ['id' => 74, 'action' => 'Update', 'type' => 'Note', 'resource' => 70, 'actor' => 2, 'public' => 1, 'createdon' => 400]);
        self::addResourceRow($modx, 70);
        self::addResourceRow($modx, 71);
        $builder = new ActivityBuilder($modx);
        $builder->primeCanonicalIds($modx->activities);
        return [$modx];
    }

    /** 6.4 — the fallback of one resource must not steal the create row of another */
    public function test_create_row_of_the_other_actor_keeps_its_id(): void
    {
        [$modx] = $this->crossActorEnv();
        self::assertSame(self::OWNER_DAVE . '/posts/71', (new ActivityBuilder($modx))->buildObject($modx->activities[4], self::OWNER_DAVE)['id']);
    }

    /** 6.5 */
    public function test_resource_without_create_keeps_its_earliest_row(): void
    {
        [$modx] = $this->crossActorEnv();
        self::assertSame(self::OWNER . '/posts/70', (new ActivityBuilder($modx))->buildObject($modx->activities[2], self::OWNER)['id']);
    }

    // --- 7. a like on the permalink lands on the canonical post -------------------

    /** @return array{0: QueryApplyingModx, 1: Response, 2: FakeInbound, 3: array} the permalink like delivered */
    private function permalinkLikeEnv(): array
    {
        $bobKeys = Keys::generate();
        [$modx, $inbox] = self::env([Http::jsonResponse(Seeds::remoteActorDoc(self::BOB, self::BOB . '/inbox', $bobKeys['public']))]);
        $permalinkLike = [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'id' => self::BOB . '#likes/1',
            'type' => 'Like',
            'actor' => self::BOB,
            'object' => self::PERMALINK7,
        ];
        $resp = $inbox->post(Signature::inboxRequest(self::INBOX_URL, $permalinkLike, self::BOB . '#main-key', $bobKeys['private']));
        return [$modx, $resp, $modx->inbounds[0], $permalinkLike];
    }

    /** 7.1 */
    public function test_permalink_like_is_accepted(): void
    {
        [, $resp] = $this->permalinkLikeEnv();
        self::assertSame(202, $resp->getStatusCode());
    }

    /** 7.2 */
    public function test_permalink_like_stored_target_is_canonical(): void
    {
        [$modx, , $row] = $this->permalinkLikeEnv();
        self::assertSame(self::POST7, $row->get('target'));
    }

    /** 7.3 */
    public function test_permalink_like_stored_resource_is_the_post(): void
    {
        [$modx, , $row] = $this->permalinkLikeEnv();
        self::assertSame(42, $row->get('resource'));
    }

    /** 7.4 */
    public function test_permalink_like_payload_keeps_the_permalink(): void
    {
        [$modx, , $row, $permalinkLike] = $this->permalinkLikeEnv();
        self::assertSame(self::PERMALINK7, json_decode((string)$row->get('payload'), true)['object']);
    }

    /** 7.5 */
    public function test_permalink_like_payload_is_the_raw_activity(): void
    {
        [$modx, , $row, $permalinkLike] = $this->permalinkLikeEnv();
        self::assertSame(json_encode($permalinkLike), (string)$row->get('payload'));
    }

    // --- 8. a like on the edit uri lands on the canonical post too -----------------

    /** @return array{0: QueryApplyingModx, 1: Inbox, 2: array, 3: array} the edit-row like and its redelivery through the canonical uri (both carol) */
    private function aliasLikeEnv(): array
    {
        $bobKeys = Keys::generate();
        $carolKeys = Keys::generate();
        [$modx, $inbox] = self::env([
            Http::jsonResponse(Seeds::remoteActorDoc(self::CAROL, self::CAROL . '/inbox', $carolKeys['public'])),
            Http::jsonResponse(Seeds::remoteActorDoc(self::BOB, self::BOB . '/inbox', $bobKeys['public'])),
        ]);
        self::addActivityRow($modx, ['id' => 12, 'action' => 'Update', 'type' => 'Note', 'resource' => 42, 'actor' => 1, 'public' => 1, 'createdon' => 600]);
        $aliasLike = ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => self::CAROL . '#likes/3', 'type' => 'Like', 'actor' => self::CAROL, 'object' => self::UPDATE7];
        $inbox->post(Signature::inboxRequest(self::INBOX_URL, $aliasLike, self::CAROL . '#main-key', $carolKeys['private']));
        // the same actor, the same post through a different uri: the same interaction
        $likeActivity = ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => self::CAROL . '#likes/2', 'type' => 'Like', 'actor' => self::CAROL, 'object' => self::POST7];
        $inbox->post(Signature::inboxRequest(self::INBOX_URL, $likeActivity, self::CAROL . '#main-key', $carolKeys['private']));
        return [$modx, $inbox, $carolKeys, $bobKeys];
    }

    /** 8.1 */
    public function test_alias_like_stored_target_is_canonical(): void
    {
        [$modx] = $this->aliasLikeEnv();
        self::assertSame(self::POST7, $modx->inbounds[0]->get('target'));
    }

    /** 8.2 — the same actor, the same post through a different uri: the same interaction */
    public function test_canonical_uri_like_is_the_same_interaction(): void
    {
        [$modx] = $this->aliasLikeEnv();
        self::assertSame(1, count($modx->inbounds));
    }

    /** 8.3 */
    public function test_like_of_another_actor_is_stored(): void
    {
        [$modx, $inbox, , $bobKeys] = $this->aliasLikeEnv();
        $bobLike = ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => self::BOB . '#likes/4', 'type' => 'Like', 'actor' => self::BOB, 'object' => self::POST7];
        $inbox->post(Signature::inboxRequest(self::INBOX_URL, $bobLike, self::BOB . '#main-key', $bobKeys['private']));
        self::assertSame(2, count($modx->inbounds));
    }

    /** 8.4 */
    public function test_both_likes_carry_the_canonical_target(): void
    {
        [$modx, $inbox, , $bobKeys] = $this->aliasLikeEnv();
        $bobLike = ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => self::BOB . '#likes/4', 'type' => 'Like', 'actor' => self::BOB, 'object' => self::POST7];
        $inbox->post(Signature::inboxRequest(self::INBOX_URL, $bobLike, self::BOB . '#main-key', $bobKeys['private']));
        self::assertSame([self::POST7, self::POST7], array_map(fn($row) => $row->get('target'), $modx->inbounds));
    }

    // --- 9. a remote target stays as it was sent ------------------------------------

    /** 9.1 */
    public function test_remote_target_is_verbatim(): void
    {
        $erinKeys = Keys::generate();
        [$modx, $inbox] = self::env([Http::jsonResponse(Seeds::remoteActorDoc(self::ERIN, self::ERIN . '/inbox', $erinKeys['public']))]);
        $remoteLike = ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => self::ERIN . '#likes/9', 'type' => 'Like', 'actor' => self::ERIN, 'object' => self::BOB . '/statuses/500'];
        $inbox->post(Signature::inboxRequest(self::INBOX_URL, $remoteLike, self::ERIN . '#main-key', $erinKeys['private']));
        self::assertSame(self::BOB . '/statuses/500', $modx->inbounds[0]->get('target'));
    }

    /** 9.2 */
    public function test_remote_like_has_no_resource(): void
    {
        $erinKeys = Keys::generate();
        [$modx, $inbox] = self::env([Http::jsonResponse(Seeds::remoteActorDoc(self::ERIN, self::ERIN . '/inbox', $erinKeys['public']))]);
        $remoteLike = ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => self::ERIN . '#likes/9', 'type' => 'Like', 'actor' => self::ERIN, 'object' => self::BOB . '/statuses/500'];
        $inbox->post(Signature::inboxRequest(self::INBOX_URL, $remoteLike, self::ERIN . '#main-key', $erinKeys['private']));
        self::assertNull($modx->inbounds[0]->get('resource'));
    }

    // --- 10. the counts of a post do not split across its rows -----------------------

    /** @return array{0: QueryApplyingModx, 1: Likes, 2: FakeActivity} two likes (permalink + canonical) delivered on the edited post */
    private function splitCountsEnv(): array
    {
        $bobKeys = Keys::generate();
        $carolKeys = Keys::generate();
        [$modx, $inbox, $likes] = self::env([
            Http::jsonResponse(Seeds::remoteActorDoc(self::BOB, self::BOB . '/inbox', $bobKeys['public'])),
            Http::jsonResponse(Seeds::remoteActorDoc(self::CAROL, self::CAROL . '/inbox', $carolKeys['public'])),
        ]);
        $edit = self::addActivityRow($modx, ['id' => 12, 'action' => 'Update', 'type' => 'Note', 'resource' => 42, 'actor' => 1, 'public' => 1, 'createdon' => 600]);
        // the permalink like and the canonical uri like are two interactions with one post
        $inbox->post(Signature::inboxRequest(self::INBOX_URL, ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => self::BOB . '#likes/1', 'type' => 'Like', 'actor' => self::BOB, 'object' => self::PERMALINK7], self::BOB . '#main-key', $bobKeys['private']));
        $inbox->post(Signature::inboxRequest(self::INBOX_URL, ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => self::CAROL . '#likes/2', 'type' => 'Like', 'actor' => self::CAROL, 'object' => self::POST7], self::CAROL . '#main-key', $carolKeys['private']));
        return [$modx, $likes, $edit];
    }

    /** 10.1 */
    public function test_likes_of_permalink_and_uri_counted_together(): void
    {
        [$modx, , ] = $this->splitCountsEnv();
        $object = (new ActivityBuilder($modx))->buildObject($modx->activities[0], self::OWNER);
        self::assertSame(['type' => 'Collection', 'totalItems' => 2, 'first' => self::POST7 . '/likes'], $object['likes']);
    }

    /** 10.2 */
    public function test_likes_collection_holds_both(): void
    {
        [$modx, $likes] = $this->splitCountsEnv();
        self::assertSame(2, self::bodyOf($likes->get(self::collectionRequest('likes')))['totalItems']);
    }

    /** 10.3 */
    public function test_update_row_counts_the_same(): void
    {
        [$modx, , $edit] = $this->splitCountsEnv();
        self::assertSame(2, (new ActivityBuilder($modx))->buildObject($edit, self::OWNER)['likes']['totalItems']);
    }

    /** @return array{0: QueryApplyingModx, 1: Likes, 2: FakeActivity} the env with an alias-targeted like stored (pre-normalization shape) */
    private function aliasStoredEnv(): array
    {
        [$modx, , $likes] = self::env();
        $edit = self::addActivityRow($modx, ['id' => 12, 'action' => 'Update', 'type' => 'Note', 'resource' => 42, 'actor' => 1, 'public' => 1, 'createdon' => 600]);
        self::addInboundRow($modx, ['actor' => self::BOB, 'type' => 'Like', 'remoteid' => self::BOB . '#likes/1', 'target' => self::POST7, 'resource' => 42, 'payload' => '{}', 'createdon' => 100]);
        self::addInboundRow($modx, ['actor' => self::CAROL, 'type' => 'Like', 'remoteid' => self::CAROL . '#likes/2', 'target' => self::UPDATE7, 'resource' => 42, 'payload' => '{}', 'createdon' => 200]);
        return [$modx, $likes, $edit];
    }

    /** 10.4 — a like stored before the targets were normalized is counted via its resource */
    public function test_alias_stored_like_is_counted(): void
    {
        [$modx] = $this->aliasStoredEnv();
        self::assertSame(2, (new ActivityBuilder($modx))->buildObject($modx->activities[2], self::OWNER)['likes']['totalItems']);
    }

    /** 10.5 */
    public function test_alias_stored_likes_collection_counts_both(): void
    {
        [$modx, $likes] = $this->aliasStoredEnv();
        self::assertSame(2, self::bodyOf($likes->get(self::collectionRequest('likes')))['totalItems']);
    }

    // --- 11. an undone like is found on its canonical target --------------------------

    /** @return array{0: QueryApplyingModx, 1: Inbox, 2: array} the permalink like stored (bob's keys returned for the undo) */
    private function undoLikeEnv(): array
    {
        $bobKeys = Keys::generate();
        [$modx, $inbox] = self::env([Http::jsonResponse(Seeds::remoteActorDoc(self::BOB, self::BOB . '/inbox', $bobKeys['public']))]);
        $permalinkLike = ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => self::BOB . '#likes/1', 'type' => 'Like', 'actor' => self::BOB, 'object' => self::PERMALINK7];
        $inbox->post(Signature::inboxRequest(self::INBOX_URL, $permalinkLike, self::BOB . '#main-key', $bobKeys['private']));
        return [$modx, $inbox, $bobKeys];
    }

    /** 11.1 */
    public function test_undo_like_is_stored(): void
    {
        [$modx] = $this->undoLikeEnv();
        self::assertSame(1, count($modx->inbounds));
    }

    /** 11.2 */
    public function test_undo_removed_the_like(): void
    {
        [$modx, $inbox, $bobKeys] = $this->undoLikeEnv();
        $undo = ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => self::BOB . '#undo/1', 'type' => 'Undo', 'actor' => self::BOB, 'object' => ['id' => self::BOB . '#likes/1', 'type' => 'Like', 'actor' => self::BOB, 'object' => self::PERMALINK7]];
        $inbox->post(Signature::inboxRequest(self::INBOX_URL, $undo, self::BOB . '#main-key', $bobKeys['private']));
        self::assertSame(0, count($modx->inbounds));
    }

    /** 11.3 — an undo that only names the permalink as a plain string object */
    public function test_plain_string_undo_removed_the_like(): void
    {
        [$modx, $inbox, $bobKeys] = $this->undoLikeEnv();
        $plainUndo = ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => self::BOB . '#undo/2', 'type' => 'Undo', 'actor' => self::BOB, 'object' => self::PERMALINK7];
        $inbox->post(Signature::inboxRequest(self::INBOX_URL, $plainUndo, self::BOB . '#main-key', $bobKeys['private']));
        self::assertSame(0, count($modx->inbounds));
    }

    // --- 12. the collections of the object name the canonical uri ----------------------

    /** 12 */
    #[\PHPUnit\Framework\Attributes\DataProvider('canonicalCollectionsProvider')]
    public function test_collection_is_served_under_the_canonical_uri(string $collection): void
    {
        [$modx, , $likes, $shares, $replies] = self::env();
        self::addInboundRow($modx, ['actor' => self::BOB, 'type' => 'Like', 'remoteid' => self::BOB . '#likes/1', 'target' => self::POST7, 'resource' => 42, 'payload' => '{}', 'createdon' => 100]);
        self::addInboundRow($modx, ['actor' => self::CAROL, 'type' => 'Create', 'remoteid' => self::CAROL . '/statuses/9/activity', 'target' => self::CAROL . '/statuses/9', 'resource' => 42, 'payload' => '{}', 'createdon' => 200]);
        $object = (new ActivityBuilder($modx))->buildObject($modx->activities[0], self::OWNER);
        $controllers = ['likes' => $likes, 'shares' => $shares, 'replies' => $replies];
        $head = self::bodyOf($controllers[$collection]->get(self::collectionRequest($collection)));
        self::assertSame($object[$collection]['first'], $head['id']);
    }

    /** 12 */
    #[\PHPUnit\Framework\Attributes\DataProvider('canonicalCollectionsProvider')]
    public function test_collection_count_matches_the_object(string $collection): void
    {
        [$modx, , $likes, $shares, $replies] = self::env();
        self::addInboundRow($modx, ['actor' => self::BOB, 'type' => 'Like', 'remoteid' => self::BOB . '#likes/1', 'target' => self::POST7, 'resource' => 42, 'payload' => '{}', 'createdon' => 100]);
        self::addInboundRow($modx, ['actor' => self::CAROL, 'type' => 'Create', 'remoteid' => self::CAROL . '/statuses/9/activity', 'target' => self::CAROL . '/statuses/9', 'resource' => 42, 'payload' => '{}', 'createdon' => 200]);
        $object = (new ActivityBuilder($modx))->buildObject($modx->activities[0], self::OWNER);
        $controllers = ['likes' => $likes, 'shares' => $shares, 'replies' => $replies];
        $head = self::bodyOf($controllers[$collection]->get(self::collectionRequest($collection)));
        self::assertSame($object[$collection]['totalItems'], $head['totalItems']);
    }

    public static function canonicalCollectionsProvider(): array
    {
        return [
            'replies' => ['replies'],
            'likes' => ['likes'],
            'shares' => ['shares'],
        ];
    }
}

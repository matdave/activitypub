<?php

namespace MatDave\ActivityPub\Tests\Unit\Utils;

use GuzzleHttp\Psr7\ServerRequest;
use MatDave\ActivityPub\Api\Configuration;
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Posts\Likes;
use MatDave\ActivityPub\Model\Inbound;
use MatDave\ActivityPub\Tests\Support\ConditionModx;
use MatDave\ActivityPub\Tests\Support\FakeModx;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActivity;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActor;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeCacheManager;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeFactory;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeInbound;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeResource;
use MatDave\ActivityPub\Tests\Support\Fakes\QueryApplyingModx;
use MatDave\ActivityPub\Tests\Support\Seeds;
use MatDave\ActivityPub\Utils\ActivityBuilder;
use MatDave\ActivityPub\Utils\InboundCounts;
use MODX\Revolution\modX;
use PHPUnit\Framework\TestCase;

/**
 * The grouped inbound counts of a page of posts: the prepared statement is
 * executed through the value prepare() returns, never through the query's
 * stmt property, one query answers a whole page, and an empty store reads
 * as zero without an error.
 */
final class InboundCountsTest extends TestCase
{
    private const OWNER = 'https://social.mysite.tld/activitypub/users/alice';
    private const POST7 = self::OWNER . '/posts/7';
    private const POST8 = self::OWNER . '/posts/8';

    /**
     * The query-evaluating modX. $prepareReturnsOnly reproduces a query whose
     * prepare() hands back the statement without exposing it as $stmt, the
     * xPDOQuery::prepare() contract.
     */
    private static function modx(bool $prepareReturnsOnly = false): ConditionModx
    {
        $modx = new ConditionModx(['site_url' => Seeds::SITE_URL]);
        $modx->prepareReturnsOnly = $prepareReturnsOnly;
        $actor = new FakeActor(['id' => 1, 'username' => 'alice']);
        $actor->modx = $modx;
        $modx->actors[] = $actor;
        foreach ([42, 43] as $resource) {
            $activity = new FakeActivity(['id' => $resource, 'actor' => 1, 'resource' => $resource, 'action' => 'Create']);
            $activity->modx = $modx;
            $modx->activities[] = $activity;
        }
        return $modx;
    }

    private static function addInbound(FakeModx $modx, array $data): void
    {
        $row = new FakeInbound($data + ['createdon' => 1000]);
        $row->modx = $modx;
        $row->set('id', 500 + count($modx->inbounds));
        $modx->inbounds[] = $row;
    }

    /** One reply, two likes and one share on post 7, one like on post 8. */
    private static function countsStore(ConditionModx $modx): void
    {
        self::addInbound($modx, ['type' => 'Like', 'target' => self::POST7, 'resource' => 42]);
        self::addInbound($modx, ['type' => 'Like', 'target' => self::POST7, 'resource' => 42]);
        self::addInbound($modx, ['type' => 'Announce', 'target' => self::POST7, 'resource' => 42]);
        self::addInbound($modx, ['type' => 'Create', 'target' => 'https://remote.example/bob/statuses/101', 'resource' => 42]);
        self::addInbound($modx, ['type' => 'Like', 'target' => self::POST8, 'resource' => 43]);
    }

    private static function expectedCounts(): array
    {
        return [
            self::POST7 => ['replies' => 1, 'likes' => 2, 'shares' => 1],
            self::POST8 => ['replies' => 0, 'likes' => 1, 'shares' => 0],
        ];
    }

    private static function call(ConditionModx $modx): array
    {
        return (new InboundCounts($modx))->forPosts(
            [self::POST7, self::POST8],
            [self::POST7 => 42, self::POST8 => 43],
        );
    }

    public function test_grouped_rows_become_the_reply_like_and_share_counts(): void
    {
        $modx = self::modx();
        self::countsStore($modx);

        self::assertSame(self::expectedCounts(), self::call($modx));
    }

    public function test_counts_read_the_statement_returned_by_prepare(): void
    {
        $modx = self::modx(true);
        self::countsStore($modx);

        self::assertSame(self::expectedCounts(), self::call($modx));
        self::assertNull($modx->lastQuery?->stmt, 'the counts must not depend on the stmt property');
    }

    public function test_empty_store_yields_zeros_without_an_error(): void
    {
        $modx = self::modx();

        $counts = (new InboundCounts($modx))->forPosts([self::POST7], [self::POST7 => 42]);

        self::assertSame([self::POST7 => ['replies' => 0, 'likes' => 0, 'shares' => 0]], $counts);
        self::assertSame([], $modx->logsAt(modX::LOG_LEVEL_ERROR));
    }

    public function test_failed_moderation_scan_does_not_expose_grouped_totals(): void
    {
        $modx = new class(['site_url' => Seeds::SITE_URL]) extends ConditionModx {
            public function getIterator($className, $criteria = null, $cacheFlag = true)
            {
                if ($className === Inbound::class) {
                    return new \ArrayIterator([]);
                }
                return parent::getIterator($className, $criteria, $cacheFlag);
            }
        };
        $activity = new FakeActivity(['id' => 7, 'actor' => 1, 'resource' => 42, 'action' => 'Create']);
        $activity->modx = $modx;
        $modx->activities[] = $activity;
        self::addInbound($modx, ['type' => 'Like', 'target' => self::POST7, 'resource' => 42]);

        $counts = (new InboundCounts($modx))->forPosts([self::POST7], [self::POST7 => 42]);
        self::assertSame(0, $counts[self::POST7]['likes']);
        self::assertNotEmpty($modx->logsAt(modX::LOG_LEVEL_ERROR));
    }

    public function test_no_posts_cost_no_query(): void
    {
        $modx = self::modx();

        self::assertSame([], (new InboundCounts($modx))->forPosts([], []));
        self::assertSame([], $modx->queries);
    }

    /**
     * One grouped query provides the totals; moderation adds a fixed number
     * of batched queries (the post owners and the unlinked legacy rows),
     * never one per post.
     */
    public function test_one_query_groups_by_resource_status_type_and_target(): void
    {
        $modx = self::modx();
        self::countsStore($modx);

        self::call($modx);

        $grouped = array_values(array_filter($modx->queries, static fn ($q) => $q->groups !== []));
        self::assertCount(1, $grouped);
        self::assertCount(3, $modx->queries, 'the grouped totals, the post owners and the unlinked rows');
        self::assertSame(['resource, status, type, target'], $grouped[0]->groups);
        self::assertSame(
            ['resource' => 'resource', 'status' => 'status', 'type' => 'type', 'target' => 'target', 'total' => 'COUNT(*)'],
            $grouped[0]->selects,
        );
        self::assertSame([
            ['conj' => 'AND', 'conds' => ['resource:IN' => [42, 43], 'OR:target:IN' => [self::POST7, self::POST8]]],
            ['conj' => 'AND', 'conds' => ['type:IN' => InboundCounts::TYPES]],
        ], $grouped[0]->calls);
    }

    /**
     * The user-facing boundary: a post with three inbound likes embeds and
     * serves totalItems 3, even when prepare() only returns its statement.
     */
    public function test_post_and_likes_endpoint_serve_the_inbound_like_total(): void
    {
        $modx = new QueryApplyingModx(['site_url' => Seeds::SITE_URL]);
        $modx->cacheManager = new FakeCacheManager();
        $modx->prepareReturnsOnly = true;

        $actor = new FakeActor(['id' => 1, 'username' => 'alice']);
        $actor->modx = $modx;
        $modx->actors[] = $actor;
        $activity = new FakeActivity([
            'id' => 7, 'action' => 'Create', 'type' => 'Note', 'resource' => 42,
            'actor' => 1, 'public' => 1, 'createdon' => 500,
        ]);
        $activity->modx = $modx;
        $modx->activities[] = $activity;
        $modx->resources[42] = new FakeResource([
            'id' => 42, 'pagetitle' => 'Hello', 'description' => 'A page',
            'publishedon' => 1000, 'editedon' => 2000, 'published' => 1, 'deleted' => 0,
        ]);
        for ($i = 1; $i <= 3; $i++) {
            self::addInbound($modx, [
                'actor' => 'https://remote.example/bob',
                'type' => 'Like',
                'remoteid' => 'https://remote.example/bob#likes/' . $i,
                'target' => self::POST7,
                'resource' => 42,
                'payload' => '{}',
                'createdon' => $i,
            ]);
        }

        $object = (new ActivityBuilder($modx))->buildObject($activity, self::OWNER);
        self::assertSame(3, $object['likes']['totalItems']);

        $likes = new Likes($modx, new FakeFactory(), new Configuration(['base_path_manage' => '/activitypub']));
        $request = (new ServerRequest('GET', self::POST7 . '/likes'))
            ->withAttribute('alias', 'alice')
            ->withAttribute('id', '7');
        $body = json_decode((string)$likes->get($request)->getBody(), true);
        self::assertSame(3, $body['totalItems']);
    }
}

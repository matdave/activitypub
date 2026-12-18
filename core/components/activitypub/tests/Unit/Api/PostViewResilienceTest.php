<?php

namespace MatDave\ActivityPub\Tests\Unit\Api;

use GuzzleHttp\Psr7\ServerRequest;
use MatDave\ActivityPub\Api\Configuration;
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Posts\Post;
use MatDave\ActivityPub\Api\Exceptions\RestfulException;
use MatDave\ActivityPub\Model\Activity;
use MatDave\ActivityPub\Model\Status;
use MatDave\ActivityPub\Tests\Support\FakeModx;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActivity;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActor;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeCacheManager;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeFactory;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeResource;
use MatDave\ActivityPub\Tests\Support\Fakes\QueryApplyingModx;
use MatDave\ActivityPub\Tests\Support\Seeds;
use MatDave\ActivityPub\Utils\ActivityBuilder;
use MatDave\ActivityPub\Utils\Audience;
use PHPUnit\Framework\TestCase;

/**
 * Post-view resilience: a missing status model/row or a partial deploy
 * must not turn a resource post into a fatal Error, and an empty/default
 * MODX date_timezone must not fail the published timestamp.
 */
final class PostViewResilienceTest extends TestCase
{
    private const OWNER = 'https://social.mysite.tld/activitypub/users/alice';
    private const POST_URI = self::OWNER . '/posts/7';

    private static function modx(array $config = []): QueryApplyingModx
    {
        $modx = new QueryApplyingModx($config + ['site_url' => Seeds::SITE_URL, 'cultureKey' => 'en']);
        $modx->cacheManager = new FakeCacheManager();
        $actor = new FakeActor(['id' => 1, 'username' => 'alice']);
        $actor->modx = $modx;
        $modx->actors[] = $actor;
        $modx->resources[42] = new FakeResource([
            'id' => 42,
            'pagetitle' => 'Hello',
            'description' => 'A page',
            'publishedon' => 1000,
            'editedon' => 2000,
            'published' => 1,
            'deleted' => 0,
        ]);
        return $modx;
    }

    private static function activityWithBrokenStatusRelation(array $fields): FakeActivity
    {
        return new class($fields) extends FakeActivity {
            public function getOne($alias, $criteria = null, $cacheFlag = true)
            {
                if ($alias === 'Status') {
                    throw new \Error('Class "MatDave\\ActivityPub\\Model\\Status" not found');
                }
                return parent::getOne($alias, $criteria, $cacheFlag);
            }
        };
    }

    private static function postRequest(): ServerRequest
    {
        return (new ServerRequest('GET', self::POST_URI, ['Accept' => 'application/activity+json']))
            ->withAttribute('alias', 'alice')
            ->withAttribute('id', '7');
    }

    public function test_a_resource_post_renders_when_the_status_relation_cannot_be_loaded(): void
    {
        $modx = self::modx();
        $activity = self::activityWithBrokenStatusRelation([
            'id' => 7, 'action' => 'Create', 'type' => 'Note',
            'resource' => 42, 'status' => 0, 'actor' => 1, 'public' => 1, 'createdon' => 500,
        ]);
        $activity->modx = $modx;
        $modx->activities[] = $activity;
        $post = new Post($modx, new FakeFactory(), new Configuration(['base_path_manage' => '/activitypub']));

        $response = $post->get(self::postRequest());
        $body = json_decode((string)$response->getBody(), true);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(self::POST_URI, $body['id']);
        self::assertSame('Hello', $body['name']);
    }

    public function test_the_builder_falls_back_to_the_resource_when_the_status_relation_throws(): void
    {
        $modx = self::modx();
        $activity = self::activityWithBrokenStatusRelation([
            'id' => 7, 'action' => 'Create', 'type' => 'Note',
            'resource' => 42, 'status' => 5, 'actor' => 1, 'public' => 1, 'createdon' => 500,
        ]);
        $activity->modx = $modx;
        $modx->activities[] = $activity;

        $object = (new ActivityBuilder($modx))->buildObject($activity, self::OWNER);

        self::assertSame(self::POST_URI, $object['id']);
        self::assertSame('Hello', $object['name']);
    }

    public function test_a_status_post_whose_status_row_is_missing_is_not_found(): void
    {
        $modx = self::modx();
        $activity = new FakeActivity([
            'id' => 7, 'action' => 'Create', 'type' => 'Note',
            'resource' => 0, 'status' => 5, 'actor' => 1, 'public' => 1, 'createdon' => 500,
        ]);
        $activity->modx = $modx;
        $modx->activities[] = $activity;
        $post = new Post($modx, new FakeFactory(), new Configuration(['base_path_manage' => '/activitypub']));

        $caught = null;
        try {
            $post->get(self::postRequest());
        } catch (RestfulException $e) {
            $caught = $e;
        }

        self::assertSame(404, $caught?->getStatusCode());
    }

    public function test_status_audience_fails_open_public_when_the_status_model_lookup_throws(): void
    {
        $modx = new class(['site_url' => Seeds::SITE_URL]) extends QueryApplyingModx {
            public function getObject($className, $criteria = null, $cacheFlag = true)
            {
                if (is_a((string)$className, Status::class, true)) {
                    throw new \Error('Class "MatDave\\ActivityPub\\Model\\Status" not found');
                }
                return parent::getObject($className, $criteria, $cacheFlag);
            }
        };
        $activity = new FakeActivity([
            'id' => 7, 'action' => 'Create', 'type' => 'Note',
            'resource' => 0, 'status' => 5, 'actor' => 1, 'public' => 1, 'createdon' => 500,
        ]);
        $activity->modx = $modx;
        $modx->activities[] = $activity;

        self::assertSame('public', (new Audience($modx))->effectiveAudience($activity));
    }

    public function test_format_time_falls_back_to_utc_for_an_empty_or_invalid_timezone(): void
    {
        $activity = (new \ReflectionClass(Activity::class))->newInstanceWithoutConstructor();
        $expected = (new \DateTimeImmutable('2024-01-02 03:04:05', new \DateTimeZone('UTC')))->format(\DateTimeInterface::ATOM);

        foreach (['', 'Not/AZone'] as $timezone) {
            $activity->xpdo = new FakeModx(['date_timezone' => $timezone]);
            self::assertSame($expected, $activity->formatTime('2024-01-02 03:04:05'));
        }
    }
}

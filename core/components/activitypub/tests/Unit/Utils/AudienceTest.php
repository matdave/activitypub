<?php

namespace MatDave\ActivityPub\Tests\Unit\Utils;

use GuzzleHttp\Psr7\ServerRequest;
use MatDave\ActivityPub\Api\AccessControl;
use MatDave\ActivityPub\Api\Configuration;
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Outbox;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActivity;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeCacheManager;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeFactory;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeResourceData;
use MatDave\ActivityPub\Tests\Support\Fakes\QueryApplyingModx;
use MatDave\ActivityPub\Tests\Support\Keys;
use MatDave\ActivityPub\Tests\Support\Seeds;
use MatDave\ActivityPub\Utils\ActivityBuilder;
use MatDave\ActivityPub\Utils\Audience;
use PHPUnit\Framework\TestCase;

/**
 * The one effective-audience resolver: the newest row per resource+actor
 * decides, the stored resource audience is only the fallback, visiblePosts
 * is the outbox listing and the outbox delegates to it.
 */
final class AudienceTest extends TestCase
{
    private const OWNER = 'https://social.mysite.tld/activitypub/users/alice';

    private static function modx(): QueryApplyingModx
    {
        return new QueryApplyingModx(['site_url' => Seeds::SITE_URL]);
    }

    private static function row(QueryApplyingModx $modx, array $data): FakeActivity
    {
        $row = new FakeActivity($data + [
            'id' => 7, 'action' => 'Create', 'type' => 'Note', 'resource' => 42, 'actor' => 1, 'createdon' => 500,
        ]);
        $row->modx = $modx;
        $modx->activities[] = $row;
        return $row;
    }

    private static function addressing(string $audience): array
    {
        return match ($audience) {
            'followers' => [
                'public' => 0,
                'to' => json_encode([self::OWNER . '/followers']),
                'cc' => json_encode([]),
            ],
            'unlisted' => [
                'public' => 1,
                'to' => json_encode([self::OWNER . '/followers']),
                'cc' => json_encode([ActivityBuilder::PUBLIC_AUDIENCE]),
            ],
            'placeholder' => ['public' => 1, 'to' => json_encode([]), 'cc' => json_encode([])],
            default => [
                'public' => 1,
                'to' => json_encode([ActivityBuilder::PUBLIC_AUDIENCE]),
                'cc' => json_encode([self::OWNER . '/followers']),
            ],
        };
    }

    public function test_effective_audience_reads_the_newest_row_of_the_resource(): void
    {
        $modx = self::modx();
        $create = self::row($modx, self::addressing('public') + ['id' => 7]);
        self::row($modx, self::addressing('followers') + ['id' => 8, 'action' => 'Update']);

        self::assertSame('followers', (new Audience($modx))->effectiveAudience($create));
    }

    public function test_effective_audience_upgrade_is_public(): void
    {
        $modx = self::modx();
        $create = self::row($modx, self::addressing('followers') + ['id' => 7]);
        self::row($modx, self::addressing('public') + ['id' => 8, 'action' => 'Update']);

        self::assertSame('public', (new Audience($modx))->effectiveAudience($create));
    }

    public function test_a_delete_is_not_restricted(): void
    {
        $modx = self::modx();
        $create = self::row($modx, self::addressing('followers') + ['id' => 7]);
        self::row($modx, self::addressing('followers') + ['id' => 8, 'action' => 'Delete']);

        self::assertSame('public', (new Audience($modx))->effectiveAudience($create));
    }

    public function test_no_history_falls_back_to_the_stored_resource_audience(): void
    {
        $modx = self::modx();
        $stored = new FakeResourceData(['resource' => 42, 'audience' => 'unlisted']);
        $stored->modx = $modx;
        $modx->resourceData[42] = $stored;
        $row = new FakeActivity(['id' => 7, 'resource' => 42, 'actor' => 1]);
        $row->modx = $modx;

        self::assertSame('unlisted', (new Audience($modx))->effectiveAudience($row));
    }

    public function test_no_history_and_no_stored_audience_is_public(): void
    {
        $modx = self::modx();
        $row = new FakeActivity(['id' => 7, 'resource' => 42, 'actor' => 1]);
        $row->modx = $modx;

        self::assertSame('public', (new Audience($modx))->effectiveAudience($row));
    }

    public function test_placeholder_base_with_no_public_flag_is_followers(): void
    {
        $modx = self::modx();
        $row = self::row($modx, ['public' => 0, 'to' => json_encode([]), 'cc' => json_encode([])]);

        self::assertSame('followers', (new Audience($modx))->audienceOfRow($row));
    }

    public function test_placeholder_base_with_the_public_flag_fails_open(): void
    {
        $modx = self::modx();
        $row = self::row($modx, self::addressing('placeholder'));

        self::assertSame('public', (new Audience($modx))->audienceOfRow($row));
    }

    public function test_visible_posts_lists_once_newest_first(): void
    {
        $modx = self::modx();
        self::row($modx, self::addressing('public') + ['id' => 7, 'resource' => 42, 'createdon' => 500]);
        self::row($modx, self::addressing('public') + ['id' => 8, 'resource' => 42, 'createdon' => 900, 'action' => 'Update']);
        self::row($modx, self::addressing('public') + ['id' => 9, 'resource' => 43, 'createdon' => 700]);

        $posts = (new Audience($modx))->visiblePosts($modx->activities);

        self::assertSame([43, 42], array_map(fn(array $post) => (int)$post['row']->get('resource'), $posts));
        self::assertSame([9, 7], array_map(fn(array $post) => (int)$post['row']->get('id'), $posts));
    }

    public function test_visible_posts_drops_a_deleted_post_and_filters_audiences(): void
    {
        $modx = self::modx();
        self::row($modx, self::addressing('public') + ['id' => 7, 'resource' => 42]);
        self::row($modx, self::addressing('followers') + ['id' => 8, 'resource' => 43]);
        self::row($modx, self::addressing('public') + ['id' => 9, 'resource' => 44, 'action' => 'Delete']);

        $audience = new Audience($modx);
        self::assertCount(2, $audience->visiblePosts($modx->activities));
        self::assertSame(
            [42],
            array_map(fn(array $post) => (int)$post['row']->get('resource'), $audience->visiblePosts($modx->activities, Audience::VISIBLE)),
        );
    }

    public function test_resource_visibility_is_unknown_without_a_post_history(): void
    {
        $modx = self::modx();
        self::row($modx, self::addressing('followers') + ['id' => 8, 'resource' => 43]);
        self::row($modx, self::addressing('public') + ['id' => 9, 'resource' => 44, 'action' => 'Delete']);

        $audience = new Audience($modx);
        self::assertFalse($audience->isPublicResource(43));
        self::assertFalse($audience->isPublicResource(44), 'a deleted target has no visible post');
        self::assertFalse($audience->isPublicResource(99));
    }

    public function test_access_control_delegates_the_audience_resolution(): void
    {
        $modx = self::modx();
        $row = self::row($modx, self::addressing('followers'));

        $access = new AccessControl($modx);
        $audience = new Audience($modx);

        self::assertSame($audience->audienceOfRow($row), $access->audienceOfRow($row));
        self::assertSame($audience->effectiveAudience($row), $access->effectiveAudience($row));
        self::assertFalse((new \ReflectionClass(AccessControl::class))->hasMethod('storedResourceAudience'));
        self::assertFalse((new \ReflectionClass(AccessControl::class))->hasMethod('decodeAudience'));
    }

    public function test_the_outbox_total_is_the_visible_posts_helper_output(): void
    {
        $modx = self::modx();
        $modx->cacheManager = new FakeCacheManager();
        $modx->actors[] = Seeds::actor($modx, Keys::generate(), 'alice', 1);
        self::row($modx, self::addressing('public') + ['id' => 7, 'resource' => 42]);
        self::row($modx, self::addressing('followers') + ['id' => 8, 'resource' => 42, 'action' => 'Update']);
        self::row($modx, self::addressing('public') + ['id' => 9, 'resource' => 43]);

        $expected = count((new Audience($modx))->visiblePosts($modx->activities, Audience::VISIBLE));
        $outbox = new Outbox($modx, new FakeFactory(), new Configuration(['base_path_manage' => '/activitypub']));
        $response = $outbox->get((new ServerRequest('GET', self::OWNER . '/outbox'))->withAttribute('alias', 'alice'));

        self::assertSame(1, $expected);
        self::assertSame($expected, json_decode((string)$response->getBody(), true)['totalItems']);
        self::assertFalse((new \ReflectionClass(Outbox::class))->hasMethod('visiblePosts'));
    }
}

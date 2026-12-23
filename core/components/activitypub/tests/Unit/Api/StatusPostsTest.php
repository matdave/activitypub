<?php

namespace MatDave\ActivityPub\Tests\Unit\Api;

use MatDave\ActivityPub\Api\Controllers\Restful;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\ServerRequest;
use MatDave\ActivityPub\Api\AccessControl;
use MatDave\ActivityPub\Api\Configuration;
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Outbox;
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Posts\Activity as PostActivity;
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Posts\Likes;
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Posts\Post;
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Posts\Replies;
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Posts\Shares;
use MatDave\ActivityPub\Api\Exceptions\RestfulException;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActivity;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeCacheManager;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeFactory;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeFollower;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeInbound;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeStatus;
use MatDave\ActivityPub\Tests\Support\Fakes\QueryApplyingModx;
use MatDave\ActivityPub\Tests\Support\Http;
use MatDave\ActivityPub\Tests\Support\Keys;
use MatDave\ActivityPub\Tests\Support\RequestLog;
use MatDave\ActivityPub\Tests\Support\Seeds;
use MatDave\ActivityPub\Tests\Support\Signature;
use MatDave\ActivityPub\Utils\ActivityBuilder;
use PHPUnit\Framework\TestCase;

/**
 * Statuses at the HTTP boundary: the outbox lists one item per status (not
 * per Update row), newest first, a tombstone disappears, a followers-only
 * status is gated exactly like a resource post; the object/activity/
 * collection endpoints serve a status and its counts; a deleted status
 * renders a tombstone and loses its collections.
 */
final class StatusPostsTest extends TestCase
{
    private const OWNER = 'https://social.mysite.tld/activitypub/users/alice';
    private const DAVE = 'https://social.mysite.tld/activitypub/users/dave';
    private const POST7 = self::OWNER . '/posts/7';
    private const JSON_ACCEPT = 'application/activity+json';
    private const PRIVATE_CACHE = 'private, no-store, must-revalidate';

    /** @return array{0: QueryApplyingModx, 1: Outbox, 2: Post, 3: PostActivity, 4: Likes, 5: Replies, 6: Shares, 7: Configuration} */
    private static function env(): array
    {
        $modx = new QueryApplyingModx(['site_url' => Seeds::SITE_URL, 'cultureKey' => 'en']);
        $modx->cacheManager = new FakeCacheManager();
        $modx->actors[] = Seeds::actor($modx, Keys::generate(), 'alice', 1);
        $modx->actors[] = Seeds::actor($modx, Keys::generate(), 'dave', 2);
        $config = new Configuration(['base_path_manage' => '/activitypub']);
        return [
            $modx,
            new Outbox($modx, new FakeFactory(), $config),
            new Post($modx, new FakeFactory(), $config),
            new PostActivity($modx, new FakeFactory(), $config),
            new Likes($modx, new FakeFactory(), $config),
            new Replies($modx, new FakeFactory(), $config),
            new Shares($modx, new FakeFactory(), $config),
            $config,
        ];
    }

    private static function addStatus(QueryApplyingModx $modx, int $id, string $content = 'hello #world', string $audience = 'public', int $createdon = 500, int $actor = 1): FakeStatus
    {
        $row = new FakeStatus([
            'id' => $id,
            'actor' => $actor,
            'content' => $content,
            'audience' => $audience,
            'createdon' => $createdon,
        ]);
        $row->modx = $modx;
        $modx->statuses[$id] = $row;
        return $row;
    }

    private static function addActivity(QueryApplyingModx $modx, array $data): FakeActivity
    {
        $row = new FakeActivity($data + [
            'action' => 'Create',
            'type' => 'Note',
            'resource' => 0,
            'actor' => 1,
            'public' => 1,
            'createdon' => 500,
            'to' => json_encode([ActivityBuilder::PUBLIC_AUDIENCE]),
            'cc' => json_encode([self::OWNER . '/followers']),
        ]);
        $row->modx = $modx;
        $modx->activities[] = $row;
        return $row;
    }

    private static function addInbound(QueryApplyingModx $modx, array $data): FakeInbound
    {
        $row = new FakeInbound($data + ['createdon' => 1000, 'payload' => '{}']);
        $row->modx = $modx;
        $row->data['id'] = 500 + count($modx->inbounds);
        $modx->inbounds[] = $row;
        return $row;
    }

    private static function outboxBody(Outbox $outbox, string $query = ''): array
    {
        $url = self::OWNER . '/outbox' . $query;
        $request = (new ServerRequest('GET', $url))->withAttribute('alias', 'alice');
        if ($query !== '') {
            $request = $request->withQueryParams(['page' => 1]);
        }
        return json_decode((string)$outbox->get($request)->getBody(), true);
    }

    private static function postRequest(string $uri = self::POST7, int $id = 7, ?string $accept = self::JSON_ACCEPT): ServerRequest
    {
        $request = new ServerRequest('GET', $uri, $accept === null ? [] : ['Accept' => $accept]);
        return $request->withAttribute('alias', 'alice')->withAttribute('id', (string)$id);
    }

    private static function collectionRequest(string $collection, int $id = 7, int $page = 0): ServerRequest
    {
        $uri = self::OWNER . '/posts/' . $id . '/' . $collection . ($page > 0 ? '?page=' . $page : '');
        $request = (new ServerRequest('GET', $uri, ['Accept' => self::JSON_ACCEPT]))
            ->withAttribute('alias', 'alice')
            ->withAttribute('id', (string)$id);
        return $page > 0 ? $request->withQueryParams(['page' => $page]) : $request;
    }

    // --- outbox ---------------------------------------------------------------

    /** @return array{0: QueryApplyingModx, 1: Outbox} four statuses, one edited, one retracted, one followers-only */
    private static function outboxEnv(): array
    {
        [$modx, $outbox] = self::env();
        self::addStatus($modx, 5, 'edited #world', 'public', 500);
        self::addStatus($modx, 6, 'unlisted post', 'unlisted', 700);
        self::addStatus($modx, 7, 'followers only', 'followers', 800);
        self::addStatus($modx, 8, 'gone', 'public', 900);
        self::addActivity($modx, ['id' => 7, 'status' => 5, 'createdon' => 500]);
        self::addActivity($modx, ['id' => 8, 'status' => 6, 'createdon' => 700, 'public' => 1, 'to' => json_encode([self::OWNER . '/followers']), 'cc' => json_encode([ActivityBuilder::PUBLIC_AUDIENCE])]);
        self::addActivity($modx, ['id' => 9, 'status' => 7, 'createdon' => 800, 'public' => 0, 'to' => json_encode([self::OWNER . '/followers']), 'cc' => json_encode([])]);
        self::addActivity($modx, ['id' => 10, 'status' => 8, 'createdon' => 900]);
        self::addActivity($modx, ['id' => 11, 'action' => 'Delete', 'type' => 'Tombstone', 'status' => 8, 'createdon' => 950]);
        self::addActivity($modx, ['id' => 12, 'action' => 'Update', 'status' => 5, 'createdon' => 1000]);
        return [$modx, $outbox];
    }

    /** Freeze the row's current live document as its approved snapshot. */
    private static function approve(QueryApplyingModx $modx, FakeActivity $row, string $audience = 'public'): void
    {
        $doc = (new ActivityBuilder($modx))->buildLiveActivity($row, self::OWNER);
        unset($doc['object']['replies'], $doc['object']['likes'], $doc['object']['shares']);
        $row->set('snapshot', json_encode(['activity' => $doc, 'audience' => $audience, 'crosspost' => null]));
        $row->set('approved', 1);
    }

    public function test_approval_mode_serves_the_approved_snapshot_not_the_live_edit(): void
    {
        [$modx, $outbox, $post] = self::env();
        $modx->config['activitypub.require_approval'] = true;
        $status = self::addStatus($modx, 5, 'previously published');
        $create = self::addActivity($modx, ['id' => 7, 'status' => 5]);
        self::approve($modx, $create);

        $status->set('content', 'unreviewed edit');
        self::addActivity($modx, ['id' => 8, 'status' => 5, 'action' => 'Update', 'approved' => 0]);

        $page = self::outboxBody($outbox, '?page=1');
        self::assertSame(1, $page['totalItems']);
        self::assertStringContainsString('previously published', $page['orderedItems'][0]['object']['content']);
        self::assertStringNotContainsString('unreviewed', json_encode($page));
        $object = json_decode((string)$post->get(self::postRequest())->getBody(), true);
        self::assertStringContainsString('previously published', $object['content']);
        self::assertSame(self::POST7, $object['id']);
    }

    public function test_approval_mode_does_not_list_a_post_awaiting_its_first_approval(): void
    {
        [$modx, $outbox, $post] = self::env();
        $modx->config['activitypub.require_approval'] = true;
        self::addStatus($modx, 5, 'not reviewed yet');
        self::addActivity($modx, ['id' => 7, 'status' => 5, 'approved' => 0]);

        self::assertSame(0, self::outboxBody($outbox)['totalItems']);
        self::assertSame(404, $this->statusOf(fn() => $post->get(self::postRequest())));
    }

    public function test_approval_mode_never_widens_the_audience_before_review(): void
    {
        [$modx, $outbox] = self::env();
        $modx->config['activitypub.require_approval'] = true;
        $status = self::addStatus($modx, 5, 'for followers', 'followers');
        $create = self::addActivity($modx, ['id' => 7, 'status' => 5]);
        self::approve($modx, $create, 'followers');

        // the author widens the audience; nobody approved that yet
        $status->set('audience', 'public');

        self::assertSame(0, self::outboxBody($outbox)['totalItems']);
    }

    public function test_moderated_responses_must_revalidate(): void
    {
        [$modx, $outbox] = self::env();
        self::addStatus($modx, 5);
        self::addActivity($modx, ['id' => 7, 'status' => 5]);
        $request = (new ServerRequest('GET', self::OWNER . '/outbox'))->withAttribute('alias', 'alice');

        self::assertSame(Restful::MODERATED_CACHE, $outbox->get($request)->getHeaderLine('Cache-Control'));
    }

    public function test_approval_mode_denies_direct_fetches_of_live_edits(): void
    {
        [$modx, , $post, $activity, $likes] = self::env();
        $modx->config['activitypub.require_approval'] = true;
        self::addStatus($modx, 5, 'unreviewed edit');
        self::addActivity($modx, ['id' => 7, 'status' => 5, 'approved' => 1]);
        self::addActivity($modx, ['id' => 8, 'status' => 5, 'action' => 'Update', 'approved' => 0]);

        self::assertSame(404, $this->statusOf(fn() => $post->get(self::postRequest())));
        self::assertSame(404, $this->statusOf(fn() => $post->get(self::postRequest(self::POST7, 7, null))));
        self::assertSame(404, $this->statusOf(fn() => $activity->get(self::postRequest(self::POST7 . '/activity'))));
        self::assertSame(404, $this->statusOf(fn() => $likes->get(self::collectionRequest('likes'))));
    }

    public function test_the_outbox_counts_one_post_per_status_despite_update_rows(): void
    {
        [, $outbox] = self::outboxEnv();

        self::assertSame(2, self::outboxBody($outbox)['totalItems']);
    }

    public function test_the_outbox_excludes_a_retracted_and_a_followers_only_status(): void
    {
        [, $outbox] = self::outboxEnv();
        $ids = array_column(self::outboxBody($outbox, '?page=1')['orderedItems'], 'id');

        self::assertSame([
            self::OWNER . '/posts/8/activity',
            self::OWNER . '/posts/7/activity',
        ], $ids);
    }

    public function test_the_outbox_renders_the_live_status_content(): void
    {
        [$modx, $outbox] = self::outboxEnv();
        $modx->statuses[5]->set('attachments', json_encode([
            ['url' => 'assets/photo.jpg', 'description' => 'An outbox photo'],
        ]));
        $items = self::outboxBody($outbox, '?page=1')['orderedItems'];
        $post7 = $items[1];

        self::assertSame(self::POST7, $post7['object']['id']);
        self::assertStringContainsString('edited', $post7['object']['content']);
        self::assertArrayNotHasKey('url', $post7['object']);
        self::assertSame([
            [
                'type' => 'Image',
                'mediaType' => 'image/jpeg',
                'url' => 'https://social.mysite.tld/assets/photo.jpg',
                'name' => 'An outbox photo',
            ],
        ], $post7['object']['attachment']);
    }

    public function test_an_audience_only_change_moves_the_status_in_and_out_of_the_anonymous_outbox(): void
    {
        [$modx, $outbox] = self::env();
        $status = self::addStatus($modx, 5, 'hello', 'public', 500);
        self::addActivity($modx, ['id' => 7, 'status' => 5, 'createdon' => 500]);

        self::assertSame(1, self::outboxBody($outbox)['totalItems']);

        $status->set('audience', 'followers');
        self::assertSame(0, self::outboxBody($outbox)['totalItems']);

        $status->set('audience', 'public');
        self::assertSame(1, self::outboxBody($outbox)['totalItems']);
    }

    public function test_a_served_status_uses_the_live_audience_not_the_stored_row(): void
    {
        [$modx, $outbox, $post, $activity] = self::env();
        $status = self::addStatus($modx, 5, 'secret', 'public', 500);
        self::addActivity($modx, [
            'id' => 7,
            'status' => 5,
            'public' => 1,
            'to' => json_encode([ActivityBuilder::PUBLIC_AUDIENCE]),
            'cc' => json_encode([self::OWNER . '/followers']),
        ]);

        // the row still says Public; the live ap_status row says followers
        $status->set('audience', 'followers');

        $builder = new ActivityBuilder($modx);
        $row = $modx->activities[0];
        $object = $builder->buildObject($row, self::OWNER);
        self::assertSame([self::OWNER . '/followers'], $object['to']);
        self::assertSame([], $object['cc']);
        self::assertNotContains(ActivityBuilder::PUBLIC_AUDIENCE, $object['to']);
        self::assertNotContains(ActivityBuilder::PUBLIC_AUDIENCE, $object['cc']);

        $activityDoc = $builder->buildActivity($row, self::OWNER);
        self::assertSame([self::OWNER . '/followers'], $activityDoc['to']);
        self::assertSame([], $activityDoc['cc']);
        self::assertNotContains(ActivityBuilder::PUBLIC_AUDIENCE, $activityDoc['to']);

        self::assertSame(0, self::outboxBody($outbox)['totalItems']);
        self::assertSame(401, $this->statusOf(fn() => $post->get(self::postRequest())));
        self::assertSame(401, $this->statusOf(fn() => $activity->get(self::postRequest(self::POST7 . '/activity'))));
    }

    public function test_a_status_object_has_no_name_summary_or_url(): void
    {
        [$modx, , , , , , , $config] = self::env();
        self::addStatus($modx, 5, 'a status', 'public', 500);
        self::addActivity($modx, ['id' => 7, 'status' => 5]);
        $controller = new Post($modx, new FakeFactory(), $config);

        $object = json_decode((string)$controller->get(self::postRequest())->getBody(), true);

        self::assertSame(self::POST7, $object['id']);
        self::assertSame('<p>a status</p>', $object['content']);
        self::assertArrayNotHasKey('url', $object);
        self::assertArrayNotHasKey('name', $object);
        self::assertArrayNotHasKey('summary', $object);
    }

    // --- object / activity endpoints -------------------------------------------

    public function test_the_object_endpoint_serves_a_status(): void
    {
        [$modx, , $post, , , , , $config] = self::env();
        self::addStatus($modx, 5);
        self::addActivity($modx, ['id' => 7, 'status' => 5]);

        $response = $post->get(self::postRequest());
        $object = json_decode((string)$response->getBody(), true);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('Note', $object['type']);
        self::assertStringContainsString('class="hashtag"', $object['content']);
        self::assertSame('#world', $object['tag'][0]['name']);
        self::assertSame(self::POST7 . '/replies', $object['replies']['first']);
    }

    public function test_a_browser_gets_the_json_document_because_a_status_has_no_html_page(): void
    {
        [$modx, , $post] = self::env();
        self::addStatus($modx, 5);
        self::addActivity($modx, ['id' => 7, 'status' => 5]);

        $response = $post->get(self::postRequest(self::POST7, 7, null));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('Note', json_decode((string)$response->getBody(), true)['type']);
    }

    public function test_the_activity_endpoint_serves_the_status_create(): void
    {
        [$modx, , , $activity] = self::env();
        self::addStatus($modx, 5);
        self::addActivity($modx, ['id' => 7, 'status' => 5]);

        $body = json_decode((string)$activity->get(self::postRequest(self::POST7 . '/activity'))->getBody(), true);

        self::assertSame('Create', $body['type']);
        self::assertSame(self::OWNER, $body['actor']);
        self::assertSame(self::POST7, $body['object']['id']);
    }

    public function test_an_activity_of_a_missing_status_is_not_found(): void
    {
        [$modx, , , $activity] = self::env();
        self::addActivity($modx, ['id' => 7, 'status' => 5]);

        $caught = null;
        try {
            $activity->get(self::postRequest(self::POST7 . '/activity'));
        } catch (RestfulException $e) {
            $caught = $e;
        }
        self::assertSame(404, $caught?->getStatusCode());
    }

    // --- tombstone and collections ---------------------------------------------

    public function test_a_deleted_status_renders_a_tombstone_at_its_create_uri(): void
    {
        [$modx, , $post] = self::env();
        self::addStatus($modx, 5);
        self::addActivity($modx, ['id' => 7, 'status' => 5]);
        self::addActivity($modx, ['id' => 12, 'action' => 'Delete', 'type' => 'Tombstone', 'status' => 5, 'createdon' => 900]);

        $object = json_decode((string)$post->get(self::postRequest())->getBody(), true);

        self::assertSame('Tombstone', $object['type']);
        self::assertSame(self::POST7, $object['id']);
        self::assertArrayNotHasKey('content', $object);
    }

    public function test_a_deleted_status_loses_its_collections(): void
    {
        [$modx, , , , $likes] = self::env();
        self::addStatus($modx, 5);
        self::addActivity($modx, ['id' => 7, 'status' => 5]);
        self::addActivity($modx, ['id' => 12, 'action' => 'Delete', 'type' => 'Tombstone', 'status' => 5, 'createdon' => 900]);

        $caught = null;
        try {
            $likes->get(self::collectionRequest('likes'));
        } catch (RestfulException $e) {
            $caught = $e;
        }
        self::assertSame(404, $caught?->getStatusCode());
    }

    /** @return array{0: QueryApplyingModx, 1: Likes, 2: Replies, 3: Shares, 4: Post} one reply, like and share on status 5, plus one on another status */
    private static function countsEnv(): array
    {
        [$modx, , $post, , $likes, $replies, $shares] = self::env();
        self::addStatus($modx, 5, 'counted', 'public', 500);
        self::addStatus($modx, 6, 'other', 'public', 600);
        self::addActivity($modx, ['id' => 7, 'status' => 5]);
        self::addActivity($modx, ['id' => 8, 'status' => 6]);
        $postUri = self::POST7;
        self::addInbound($modx, ['actor' => 'https://remote.example/bob', 'type' => 'Like', 'target' => $postUri, 'status' => 5, 'createdon' => 100]);
        self::addInbound($modx, ['actor' => 'https://remote.example/carol', 'type' => 'Announce', 'target' => $postUri, 'status' => 5, 'createdon' => 200]);
        self::addInbound($modx, ['actor' => 'https://remote.example/bob', 'type' => 'Create', 'target' => 'https://remote.example/bob/statuses/1', 'status' => 5, 'createdon' => 300]);
        self::addInbound($modx, ['actor' => 'https://remote.example/erin', 'type' => 'Like', 'target' => self::OWNER . '/posts/8', 'status' => 6, 'createdon' => 400]);
        return [$modx, $likes, $replies, $shares, $post];
    }

    public function test_the_object_counts_the_inbound_rows_of_a_status(): void
    {
        [$modx, , , , $post] = self::countsEnv();
        self::addActivity($modx, ['id' => 7, 'status' => 5]);

        $object = json_decode((string)$post->get(self::postRequest())->getBody(), true);

        self::assertSame(1, $object['replies']['totalItems']);
        self::assertSame(1, $object['likes']['totalItems']);
        self::assertSame(1, $object['shares']['totalItems']);
    }

    public function test_the_likes_collection_serves_the_status_rows_only(): void
    {
        [$modx, $likes] = self::countsEnv();

        $body = json_decode((string)$likes->get(self::collectionRequest('likes', 7, 1))->getBody(), true);

        self::assertSame(1, $body['totalItems']);
        self::assertSame('https://remote.example/bob', $body['orderedItems'][0]['actor']);
    }

    public function test_the_replies_and_shares_collections_serve_the_status(): void
    {
        [, , $replies, $shares] = self::countsEnv();

        self::assertSame(1, json_decode((string)$replies->get(self::collectionRequest('replies', 7))->getBody(), true)['totalItems']);
        self::assertSame(1, json_decode((string)$shares->get(self::collectionRequest('shares', 7))->getBody(), true)['totalItems']);
    }

    // --- audience gating --------------------------------------------------------

    private static function followersStatusEnv(): array
    {
        $log = new RequestLog();
        [$modx, , $post] = self::env();
        self::addStatus($modx, 5, 'secret', 'followers', 500);
        self::addActivity($modx, [
            'id' => 7, 'status' => 5, 'public' => 0,
            'to' => json_encode([self::OWNER . '/followers']),
            'cc' => json_encode([]),
        ]);
        $daveKeys = Keys::generate();
        $access = new AccessControl($modx, Http::client([self::keyDoc(self::DAVE, $daveKeys)], $log), new HttpFactory());
        $post->setAccessControl($access);
        return [$modx, $post, $daveKeys, $log];
    }

    private static function keyDoc(string $uri, array $keys): \GuzzleHttp\Psr7\Response
    {
        return Http::jsonResponse(Seeds::remoteActorDoc($uri, $uri . '/inbox', $keys['public']));
    }

    private static function addFollower(QueryApplyingModx $modx, string $user): void
    {
        $row = new FakeFollower(['id' => 300, 'actor' => 1, 'user' => $user, 'approved' => 1, 'createdon' => 100]);
        $row->modx = $modx;
        $modx->followers[] = $row;
    }

    private static function signed(array $keys, string $uri, string $url, ServerRequest $request): ServerRequest
    {
        return Signature::getRequest($url, $uri . '#main-key', $keys['private'])
            ->withAttribute('alias', $request->getAttribute('alias'))
            ->withAttribute('id', $request->getAttribute('id'));
    }

    public function test_a_followers_only_status_is_401_anonymous(): void
    {
        [, $post] = self::followersStatusEnv();

        $caught = null;
        try {
            $post->get(self::postRequest());
        } catch (RestfulException $e) {
            $caught = $e;
        }
        self::assertSame(401, $caught?->getStatusCode());
    }

    public function test_a_followers_only_status_is_200_private_for_an_approved_follower(): void
    {
        [$modx, $post, $daveKeys] = self::followersStatusEnv();
        self::addFollower($modx, self::DAVE);

        $response = $post->get(self::signed($daveKeys, self::DAVE, self::POST7, self::postRequest()));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(self::PRIVATE_CACHE, $response->getHeaderLine('Cache-Control'));
        self::assertSame('Note', json_decode((string)$response->getBody(), true)['type']);
    }

    public function test_an_audience_only_update_gates_the_canonical_create_row(): void
    {
        [$modx, $post] = self::followersStatusEnv();
        $status = $modx->statuses[5];
        $status->set('audience', 'followers');
        self::assertSame(401, $this->statusOf(fn() => $post->get(self::postRequest())));

        // a fresh policy instance reads the changed audience (the memo lives one request)
        $status->set('audience', 'public');
        $fresh = new Post($modx, new FakeFactory(), new Configuration(['base_path_manage' => '/activitypub']));
        self::assertSame(200, $fresh->get(self::postRequest())->getStatusCode());
    }

    private function statusOf(callable $request): int
    {
        try {
            $request();
        } catch (RestfulException $e) {
            return $e->getStatusCode();
        }
        return 200;
    }
}

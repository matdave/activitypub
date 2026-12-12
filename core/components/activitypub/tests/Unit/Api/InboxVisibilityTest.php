<?php

namespace MatDave\ActivityPub\Tests\Unit\Api;

use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\ServerRequest;
use MatDave\ActivityPub\Api\AccessControl;
use MatDave\ActivityPub\Api\Configuration;
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Inbox;
use MatDave\ActivityPub\Api\Exceptions\RestfulException;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActivity;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeCacheManager;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeFactory;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeInbound;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeUser;
use MatDave\ActivityPub\Tests\Support\Fakes\QueryApplyingModx;
use MatDave\ActivityPub\Tests\Support\Http;
use MatDave\ActivityPub\Tests\Support\Keys;
use MatDave\ActivityPub\Tests\Support\RequestLog;
use MatDave\ActivityPub\Tests\Support\Seeds;
use MatDave\ActivityPub\Tests\Support\Signature;
use PHPUnit\Framework\TestCase;

/**
 * The inbox GET audience filter: only rows whose local target post is
 * public or unlisted are listed (personal and shared), an unresolvable
 * target is excluded, and secure mode gates the listing by owner/manager
 * while the shared inbox accepts any verified actor.
 */
final class InboxVisibilityTest extends TestCase
{
    private const OWNER = 'https://social.mysite.tld/activitypub/users/alice';
    private const DAVE = 'https://social.mysite.tld/activitypub/users/dave';
    private const INBOX = self::OWNER . '/inbox';
    private const SHARED = 'https://social.mysite.tld/activitypub/inbox';
    private const POST7 = self::OWNER . '/posts/7';
    private const FOLLOWERS_POST = self::OWNER . '/posts/9';
    private const DAVE_POST = self::DAVE . '/posts/8';
    private const EXTERNAL = 'https://remote.example/users/bob/posts/1';
    private const BOB = 'https://remote.example/bob';
    private const PRIVATE_CACHE = 'private, no-store, must-revalidate';
    private const CHALLENGE = 'Signature realm="ActivityPub",headers="(request-target) host date",algorithm="rsa-sha256"';

    /**
     * @return array{modx: QueryApplyingModx, inbox: Inbox, keys: array, log: RequestLog}
     */
    private static function env(array $config = [], array $responses = []): array
    {
        $log = new RequestLog();
        $modx = new QueryApplyingModx($config + ['site_url' => Seeds::SITE_URL]);
        $modx->cacheManager = new FakeCacheManager();
        $keys = [];
        foreach (['alice' => 1, 'dave' => 2] as $name => $id) {
            $keys[$name] = Keys::generate();
            $modx->actors[] = Seeds::actor($modx, $keys[$name], $name, $id);
        }
        self::addActivity($modx, ['id' => 7, 'resource' => 42, 'actor' => 1, 'public' => 1]);
        self::addActivity($modx, ['id' => 9, 'resource' => 43, 'actor' => 1, 'public' => 0]);
        self::addActivity($modx, ['id' => 8, 'resource' => 44, 'actor' => 2, 'public' => 1]);

        self::addInbound($modx, ['actor' => self::BOB, 'type' => 'Like', 'remoteid' => self::BOB . '#likes/1', 'target' => self::POST7, 'resource' => 42, 'createdon' => 100]);
        self::addInbound($modx, ['actor' => self::BOB, 'type' => 'Like', 'remoteid' => self::BOB . '#likes/9', 'target' => self::FOLLOWERS_POST, 'resource' => 43, 'createdon' => 200]);
        self::addInbound($modx, ['actor' => self::BOB, 'type' => 'Like', 'remoteid' => self::BOB . '#likes/ext', 'target' => self::EXTERNAL, 'resource' => null, 'createdon' => 300]);
        self::addInbound($modx, ['actor' => self::BOB, 'type' => 'Like', 'remoteid' => self::BOB . '#likes/8', 'target' => self::DAVE_POST, 'resource' => 44, 'createdon' => 400]);

        $access = new AccessControl($modx, Http::client($responses, $log), new HttpFactory());
        $inbox = new Inbox($modx, new FakeFactory(), new Configuration(['base_path_manage' => '/activitypub']), Http::client($responses, $log), new HttpFactory());
        $inbox->setAccessControl($access);
        return ['modx' => $modx, 'inbox' => $inbox, 'keys' => $keys, 'log' => $log];
    }

    private static function addActivity(QueryApplyingModx $modx, array $data): FakeActivity
    {
        $row = new FakeActivity($data + ['action' => 'Create', 'type' => 'Note', 'to' => json_encode([]), 'cc' => json_encode([])]);
        $row->modx = $modx;
        $modx->activities[] = $row;
        return $row;
    }

    private static function addInbound(QueryApplyingModx $modx, array $data): FakeInbound
    {
        $row = new FakeInbound($data + ['payload' => '{}']);
        $row->modx = $modx;
        $row->data['id'] = 500 + count($modx->inbounds);
        $modx->inbounds[] = $row;
        return $row;
    }

    private static function request(string $url, ?string $alias = 'alice', int $page = 0): ServerRequest
    {
        $request = new ServerRequest('GET', $url . ($page > 0 ? '?page=' . $page : ''));
        if ($alias !== null) {
            $request = $request->withAttribute('alias', $alias);
        }
        return $request->withQueryParams($page > 0 ? ['page' => $page] : []);
    }

    private static function signed(string $url, string $actorUri, string $privateKey, ?string $alias): ServerRequest
    {
        $request = Signature::getRequest($url, $actorUri . '#main-key', $privateKey);
        if ($alias !== null) {
            $request = $request->withAttribute('alias', $alias);
        }
        return $request;
    }

    private static function keyDoc(string $uri, string $publicKey): \GuzzleHttp\Psr7\Response
    {
        return Http::jsonResponse(Seeds::remoteActorDoc($uri, $uri . '/inbox', $publicKey));
    }

    private static function bodyOf($response): array
    {
        return json_decode((string)$response->getBody(), true);
    }

    private static function loginManager(QueryApplyingModx $modx): void
    {
        $modx->user = new class extends FakeUser {
            public function isAuthenticated($sessionContext = 'web')
            {
                return $sessionContext === 'mgr';
            }
        };
    }

    // --- audience filter --------------------------------------------------

    public function test_personal_inbox_hides_a_followers_only_target(): void
    {
        $env = self::env();
        $body = self::bodyOf($env['inbox']->get(self::request(self::INBOX, 'alice', 1)));

        self::assertSame(1, $body['totalItems']);
        self::assertSame([self::BOB . '#likes/1'], array_column($body['orderedItems'], 'id'));
    }

    public function test_shared_inbox_hides_a_followers_only_target(): void
    {
        $env = self::env();
        $body = self::bodyOf($env['inbox']->get(self::request(self::SHARED, null, 1)));

        self::assertSame(2, $body['totalItems']);
        self::assertSame(
            [self::BOB . '#likes/8', self::BOB . '#likes/1'],
            array_column($body['orderedItems'], 'id'),
        );
        self::assertNotContains(self::BOB . '#likes/9', array_column($body['orderedItems'], 'id'));
    }

    public function test_a_like_on_a_public_post_is_listed(): void
    {
        $env = self::env();
        $body = self::bodyOf($env['inbox']->get(self::request(self::SHARED, null, 1)));

        self::assertContains(self::BOB . '#likes/1', array_column($body['orderedItems'], 'id'));
        self::assertContains(self::BOB . '#likes/8', array_column($body['orderedItems'], 'id'));
    }

    public function test_an_unresolvable_target_is_excluded(): void
    {
        $env = self::env();
        $body = self::bodyOf($env['inbox']->get(self::request(self::SHARED, null, 1)));

        self::assertNotContains(self::BOB . '#likes/ext', array_column($body['orderedItems'], 'id'));
        self::assertSame(2, $body['totalItems']);
    }

    // --- secure mode -------------------------------------------------------

    public function test_secure_mode_anonymous_is_401_with_a_challenge(): void
    {
        $env = self::env(['activitypub.require_signed_requests' => '1']);
        try {
            $env['inbox']->get(self::request(self::INBOX, 'alice'));
            self::fail('RestfulException not thrown');
        } catch (RestfulException $e) {
            self::assertSame(401, $e->getStatusCode());
            self::assertSame(self::CHALLENGE, $e->getHeaders()['WWW-Authenticate'] ?? null);
            self::assertSame(self::PRIVATE_CACHE, $e->getHeaders()['Cache-Control'] ?? null);
        }
    }

    public function test_secure_mode_verified_non_owner_is_404(): void
    {
        $env = self::env(['activitypub.require_signed_requests' => '1']);
        $env['inbox']->setAccessControl(new AccessControl(
            $env['modx'],
            Http::client([self::keyDoc(self::DAVE, $env['keys']['dave']['public'])], $env['log']),
            new HttpFactory(),
        ));
        try {
            $env['inbox']->get(self::signed(self::INBOX, self::DAVE, $env['keys']['dave']['private'], 'alice'));
            self::fail('RestfulException not thrown');
        } catch (RestfulException $e) {
            self::assertSame(404, $e->getStatusCode());
            self::assertSame(self::PRIVATE_CACHE, $e->getHeaders()['Cache-Control'] ?? null);
            self::assertArrayNotHasKey('WWW-Authenticate', $e->getHeaders());
        }
    }

    public function test_secure_mode_owner_is_200_private(): void
    {
        $env = self::env(['activitypub.require_signed_requests' => '1']);
        $env['inbox']->setAccessControl(new AccessControl(
            $env['modx'],
            Http::client([self::keyDoc(self::OWNER, $env['keys']['alice']['public'])], $env['log']),
            new HttpFactory(),
        ));
        $response = $env['inbox']->get(self::signed(self::INBOX, self::OWNER, $env['keys']['alice']['private'], 'alice'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(self::PRIVATE_CACHE, $response->getHeaderLine('Cache-Control'));
        self::assertSame(1, self::bodyOf($response)['totalItems']);
    }

    public function test_secure_mode_manager_is_200_private(): void
    {
        $env = self::env(['activitypub.require_signed_requests' => '1']);
        self::loginManager($env['modx']);
        $response = $env['inbox']->get(self::request(self::INBOX, 'alice'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(self::PRIVATE_CACHE, $response->getHeaderLine('Cache-Control'));
    }

    public function test_secure_mode_shared_inbox_accepts_any_verified_actor(): void
    {
        $env = self::env(['activitypub.require_signed_requests' => '1']);
        $env['inbox']->setAccessControl(new AccessControl(
            $env['modx'],
            Http::client([self::keyDoc(self::DAVE, $env['keys']['dave']['public'])], $env['log']),
            new HttpFactory(),
        ));
        $response = $env['inbox']->get(self::signed(self::SHARED, self::DAVE, $env['keys']['dave']['private'], null));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(self::PRIVATE_CACHE, $response->getHeaderLine('Cache-Control'));
        self::assertSame(2, self::bodyOf($response)['totalItems']);
    }

    public function test_upstream_unchecked_keeps_the_anonymous_listing(): void
    {
        $env = self::env();
        $response = $env['inbox']->get(self::request(self::INBOX, 'alice', 1));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(self::PRIVATE_CACHE, $response->getHeaderLine('Cache-Control'));
        self::assertSame(1, self::bodyOf($response)['totalItems']);
    }
}

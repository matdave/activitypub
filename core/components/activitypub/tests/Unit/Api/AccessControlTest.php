<?php

namespace MatDave\ActivityPub\Tests\Unit\Api;

use MatDave\ActivityPub\Api\Controllers\Restful;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\ServerRequest;
use MatDave\ActivityPub\Api\AccessControl;
use MatDave\ActivityPub\Api\Configuration;
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Actor;
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Followers;
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Liked;
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Outbox;
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Posts\Activity as PostActivity;
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Posts\Likes;
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Posts\Post;
use MatDave\ActivityPub\Api\Controllers\WebFinger\Resource as WebFingerResource;
use MatDave\ActivityPub\Api\Exceptions\RestfulException;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActivity;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeCacheManager;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeFactory;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeFollower;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeUser;
use MatDave\ActivityPub\Tests\Support\Fakes\QueryApplyingModx;
use MatDave\ActivityPub\Tests\Support\Http;
use MatDave\ActivityPub\Tests\Support\Keys;
use MatDave\ActivityPub\Tests\Support\RequestLog;
use MatDave\ActivityPub\Tests\Support\Seeds;
use MatDave\ActivityPub\Tests\Support\Signature;
use MatDave\ActivityPub\Utils\ActivityBuilder;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The permalink access control: effective-audience resolution, the
 * 401/404 entitlement matrix, the no-store cache headers, the secure mode
 * and its exemptions, and the outbox audience fix.
 */
final class AccessControlTest extends TestCase
{
    private const SITE = 'https://social.mysite.tld';
    private const OWNER = self::SITE . '/activitypub/users/alice';
    private const DAVE = self::SITE . '/activitypub/users/dave';
    private const POST = self::OWNER . '/posts/7';
    private const JSON_ACCEPT = 'application/activity+json';
    private const PRIVATE_CACHE = 'private, no-store, must-revalidate';
    private const CHALLENGE = 'Signature realm="ActivityPub",headers="(request-target) host date",algorithm="rsa-sha256"';

    /**
     * A fresh environment: alice (1) and dave (2) with real keys, resource
     * 42, the cache manager and a recorded HTTP client.
     *
     * @return array{modx: QueryApplyingModx, access: AccessControl, config: Configuration, keys: array, log: RequestLog}
     */
    private static function env(array $responses = [], array $config = []): array
    {
        $log = new RequestLog();
        $modx = new QueryApplyingModx($config + ['site_url' => Seeds::SITE_URL]);
        $modx->cacheManager = new FakeCacheManager();
        $keys = [];
        foreach (['alice' => 1, 'dave' => 2] as $name => $id) {
            $keys[$name] = Keys::generate();
            $modx->actors[] = Seeds::actor($modx, $keys[$name], $name, $id);
        }
        $modx->resources[42] = Seeds::resource([
            'id' => 42, 'pagetitle' => 'Hello', 'description' => 'A hello',
            'publishedon' => 1000, 'editedon' => 2000,
        ]);
        $client = Http::client($responses, $log);
        return [
            'modx' => $modx,
            'access' => new AccessControl($modx, $client, new HttpFactory()),
            'config' => new Configuration(['base_path_manage' => '/activitypub']),
            'keys' => $keys,
            'log' => $log,
        ];
    }

    /** The remote actor document a key fetch resolves. */
    private static function keyDoc(string $uri, array $keys): \GuzzleHttp\Psr7\Response
    {
        return Http::jsonResponse(Seeds::remoteActorDoc($uri, $uri . '/inbox', $keys['public']));
    }

    /** The addressing of one audience level, as the writer stores it. */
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
            default => [
                'public' => 1,
                'to' => json_encode([ActivityBuilder::PUBLIC_AUDIENCE]),
                'cc' => json_encode([self::OWNER . '/followers']),
            ],
        };
    }

    private static function addRow(QueryApplyingModx $modx, array $data): FakeActivity
    {
        $row = new FakeActivity($data);
        $row->modx = $modx;
        $modx->activities[] = $row;
        return $row;
    }

    private static function postRow(QueryApplyingModx $modx, string $audience, array $data = []): FakeActivity
    {
        return self::addRow($modx, $data + self::addressing($audience) + [
            'id' => 7, 'action' => 'Create', 'type' => 'Note', 'resource' => 42, 'actor' => 1, 'createdon' => 500,
        ]);
    }

    private static function addFollower(QueryApplyingModx $modx, string $user, int $approved = 1): void
    {
        $row = new FakeFollower(['id' => 300 + count($modx->followers), 'actor' => 1, 'user' => $user, 'approved' => $approved, 'createdon' => 100]);
        $row->modx = $modx;
        $modx->followers[] = $row;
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

    private static function postRequest(string $accept = self::JSON_ACCEPT): ServerRequest
    {
        return (new ServerRequest('GET', self::POST, $accept === '' ? [] : ['Accept' => $accept]))
            ->withAttribute('alias', 'alice')
            ->withAttribute('id', '7');
    }

    private static function activityRequest(): ServerRequest
    {
        return (new ServerRequest('GET', self::POST . '/activity', ['Accept' => self::JSON_ACCEPT]))
            ->withAttribute('alias', 'alice')
            ->withAttribute('id', '7');
    }

    private static function collectionRequest(): ServerRequest
    {
        return (new ServerRequest('GET', self::POST . '/likes', ['Accept' => self::JSON_ACCEPT]))
            ->withAttribute('alias', 'alice')
            ->withAttribute('id', '7');
    }

    private static function outboxRequest(): ServerRequest
    {
        return (new ServerRequest('GET', self::OWNER . '/outbox', ['Accept' => self::JSON_ACCEPT]))
            ->withAttribute('alias', 'alice');
    }

    private static function outboxPageRequest(): ServerRequest
    {
        return (new ServerRequest('GET', self::OWNER . '/outbox?page=1', ['Accept' => self::JSON_ACCEPT]))
            ->withAttribute('alias', 'alice')
            ->withQueryParams(['page' => 1]);
    }

    private static function signed(array $env, string $actor, string $url, ServerRequest $request): ServerRequest
    {
        $uri = $actor === 'dave' ? self::DAVE : self::OWNER;
        $signed = Signature::getRequest($url, $uri . '#main-key', $env['keys'][$actor]['private']);
        return $signed->withAttribute('alias', $request->getAttribute('alias'))
            ->withAttribute('id', $request->getAttribute('id'));
    }

    private static function controller(array $env, string $class, ServerRequestInterface $request): ResponseInterface
    {
        $controller = new $class($env['modx'], new FakeFactory(), $env['config']);
        $controller->setAccessControl($env['access']);
        return $controller->get($request);
    }

    private static function thrown(array $env, string $class, ServerRequestInterface $request): ?RestfulException
    {
        try {
            self::controller($env, $class, $request);
        } catch (RestfulException $e) {
            return $e;
        }
        return null;
    }

    private static function assertDenied(?RestfulException $exception, int $status, bool $challenge): void
    {
        self::assertSame($status, $exception?->getStatusCode());
        self::assertSame(self::PRIVATE_CACHE, $exception?->getHeaders()['Cache-Control'] ?? null);
        self::assertSame('no-cache', $exception?->getHeaders()['Pragma'] ?? null);
        if ($challenge) {
            self::assertSame(self::CHALLENGE, $exception?->getHeaders()['WWW-Authenticate'] ?? null);
        } else {
            self::assertArrayNotHasKey('WWW-Authenticate', $exception?->getHeaders() ?? []);
        }
    }

    private static function assertPrivateResponse(ResponseInterface $response): void
    {
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(self::PRIVATE_CACHE, $response->getHeaderLine('Cache-Control'));
        self::assertSame('no-cache', $response->getHeaderLine('Pragma'));
    }

    // --- 1. the 401/404 matrix ---------------------------------------------

    public function test_followers_object_anonymous_is_401_with_challenge(): void
    {
        $env = self::env();
        self::postRow($env['modx'], 'followers');
        self::assertDenied(self::thrown($env, Post::class, self::postRequest()), 401, true);
    }

    public function test_followers_activity_anonymous_is_401(): void
    {
        $env = self::env();
        self::postRow($env['modx'], 'followers');
        self::assertDenied(self::thrown($env, PostActivity::class, self::activityRequest()), 401, true);
    }

    public function test_followers_collection_anonymous_is_401(): void
    {
        $env = self::env();
        self::postRow($env['modx'], 'followers');
        self::assertDenied(self::thrown($env, Likes::class, self::collectionRequest()), 401, true);
    }

    public function test_followers_object_signed_stranger_is_404(): void
    {
        $env = self::env();
        self::postRow($env['modx'], 'followers');
        $env = self::envWithKeys($env);
        $request = self::signed($env, 'dave', self::POST, self::postRequest());
        self::assertDenied(self::thrown($env, Post::class, $request), 404, false);
    }

    public function test_a_key_document_cannot_claim_a_foreign_owner(): void
    {
        $env = self::env();
        self::postRow($env['modx'], 'followers');
        self::addFollower($env['modx'], self::DAVE);
        // the entitled follower keyId, but the document claims a foreign owner
        $doc = Http::jsonResponse([
            'id' => self::DAVE,
            'type' => 'Person',
            'publicKey' => [
                'id' => self::DAVE . '#main-key',
                'owner' => 'https://evil.example/actor',
                'publicKeyPem' => $env['keys']['dave']['public'],
            ],
        ]);
        $env['access'] = new AccessControl($env['modx'], Http::client([$doc], $env['log']), new HttpFactory());
        $request = Signature::getRequest(self::POST, self::DAVE . '#main-key', $env['keys']['dave']['private'])
            ->withAttribute('alias', 'alice')
            ->withAttribute('id', '7');
        self::assertDenied(self::thrown($env, Post::class, $request), 401, true);
    }

    public function test_denied_404_body_is_the_standard_not_found(): void
    {
        $env = self::env();
        self::postRow($env['modx'], 'followers');
        $env = self::envWithKeys($env);
        $request = self::signed($env, 'dave', self::POST, self::postRequest());
        $exception = self::thrown($env, Post::class, $request);
        self::assertSame(404, $exception?->getBody()['status']);
        self::assertSame('Not Found', $exception?->getBody()['title']);
        self::assertSame('https://tools.ietf.org/html/rfc2616#section-10.4.5', $exception?->getBody()['type']);
    }

    // --- 2. entitlement ----------------------------------------------------

    public function test_followers_object_approved_follower_is_200_private(): void
    {
        $env = self::env();
        self::postRow($env['modx'], 'followers');
        self::addFollower($env['modx'], self::DAVE);
        $env = self::envWithKeys($env);
        $response = self::controller($env, Post::class, self::signed($env, 'dave', self::POST, self::postRequest()));
        self::assertPrivateResponse($response);
        self::assertSame(self::POST, json_decode((string)$response->getBody(), true)['id']);
    }

    private static function envWithKeys(array $env): array
    {
        // queue the dave key document before the signature is verified
        $env['access'] = new AccessControl($env['modx'], Http::client([self::keyDoc(self::DAVE, $env['keys']['dave'])], $env['log']), new HttpFactory());
        return $env;
    }

    public function test_followers_activity_approved_follower_is_200_private(): void
    {
        $env = self::env();
        self::postRow($env['modx'], 'followers');
        self::addFollower($env['modx'], self::DAVE);
        $env = self::envWithKeys($env);
        self::assertPrivateResponse(self::controller($env, PostActivity::class, self::signed($env, 'dave', self::POST . '/activity', self::activityRequest())));
    }

    public function test_followers_collection_approved_follower_is_200_private(): void
    {
        $env = self::env();
        self::postRow($env['modx'], 'followers');
        self::addFollower($env['modx'], self::DAVE);
        $env = self::envWithKeys($env);
        self::assertPrivateResponse(self::controller($env, Likes::class, self::signed($env, 'dave', self::POST . '/likes', self::collectionRequest())));
    }

    public function test_followers_object_manager_is_200_private(): void
    {
        $env = self::env();
        self::postRow($env['modx'], 'followers');
        self::loginManager($env['modx']);
        self::assertPrivateResponse(self::controller($env, Post::class, self::postRequest()));
    }

    public function test_followers_object_owning_actor_is_200_private(): void
    {
        $env = self::env();
        self::postRow($env['modx'], 'followers');
        $env['access'] = new AccessControl($env['modx'], Http::client([self::keyDoc(self::OWNER, $env['keys']['alice'])], $env['log']), new HttpFactory());
        self::assertPrivateResponse(self::controller($env, Post::class, self::signed($env, 'alice', self::POST, self::postRequest())));
    }

    public function test_followers_object_mentioned_actor_is_200_private(): void
    {
        $env = self::env();
        self::postRow($env['modx'], 'followers')->pinnedContent = 'hello @dave';
        $env['access'] = new AccessControl($env['modx'], Http::client([self::keyDoc(self::DAVE, $env['keys']['dave'])], $env['log']), new HttpFactory());
        $response = self::controller($env, Post::class, self::signed($env, 'dave', self::POST, self::postRequest()));
        self::assertPrivateResponse($response);
        self::assertStringContainsString('u-url mention', (string)$response->getBody());
    }

    // --- 3. effective audience, not the fetched row -------------------------

    public function test_old_public_create_of_a_downgraded_post_is_gated(): void
    {
        $env = self::env();
        self::postRow($env['modx'], 'public', ['id' => 7]);
        self::postRow($env['modx'], 'followers', ['id' => 8, 'action' => 'Update', 'createdon' => 900]);
        self::assertDenied(self::thrown($env, Post::class, self::postRequest()), 401, true);
    }

    public function test_old_public_activity_of_a_downgraded_post_is_gated(): void
    {
        $env = self::env();
        self::postRow($env['modx'], 'public', ['id' => 7]);
        self::postRow($env['modx'], 'followers', ['id' => 8, 'action' => 'Update', 'createdon' => 900]);
        self::assertDenied(self::thrown($env, PostActivity::class, self::activityRequest()), 401, true);
    }

    public function test_upgraded_post_is_anonymously_readable(): void
    {
        $env = self::env();
        self::postRow($env['modx'], 'followers', ['id' => 7]);
        self::postRow($env['modx'], 'public', ['id' => 8, 'action' => 'Update', 'createdon' => 900]);
        $response = self::controller($env, Post::class, self::postRequest());
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(Restful::MODERATED_CACHE, $response->getHeaderLine('Cache-Control'));
    }

    public function test_deleted_newest_row_does_not_restrict_the_tombstone(): void
    {
        $env = self::env();
        self::postRow($env['modx'], 'followers', ['id' => 7]);
        self::postRow($env['modx'], 'followers', ['id' => 8, 'action' => 'Delete', 'type' => 'Tombstone', 'createdon' => 900]);
        $env['modx']->resources[42]->set('published', 0);
        $response = self::controller($env, PostActivity::class, self::activityRequest());
        self::assertSame(200, $response->getStatusCode());
        self::assertArrayNotHasKey('content', json_decode((string)$response->getBody(), true)['object']);
        self::assertSame(Restful::MODERATED_CACHE, $response->getHeaderLine('Cache-Control'));
    }

    // --- 3b. the browser branch -------------------------------------------

    public function test_followers_browser_gets_404_not_a_redirect(): void
    {
        $env = self::env();
        self::postRow($env['modx'], 'followers');
        self::assertDenied(self::thrown($env, Post::class, self::postRequest('text/html')), 404, false);
    }

    public function test_public_browser_keeps_the_redirect_in_secure_mode(): void
    {
        $env = self::env([], ['activitypub.require_signed_requests' => '1']);
        self::postRow($env['modx'], 'public');
        $response = self::controller($env, Post::class, self::postRequest('text/html'));
        self::assertSame(302, $response->getStatusCode());
        self::assertSame(self::SITE . '/r42', $response->getHeaderLine('Location'));
    }

    // --- 4. public and unlisted stay anonymous -----------------------------

    public function test_public_row_is_anonymous_public_cache(): void
    {
        $env = self::env();
        self::postRow($env['modx'], 'public');
        $response = self::controller($env, Post::class, self::postRequest());
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(Restful::MODERATED_CACHE, $response->getHeaderLine('Cache-Control'));
    }

    public function test_unlisted_row_is_anonymous_public_cache(): void
    {
        $env = self::env();
        self::postRow($env['modx'], 'unlisted');
        $response = self::controller($env, Post::class, self::postRequest());
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(Restful::MODERATED_CACHE, $response->getHeaderLine('Cache-Control'));
    }

    // --- 5. secure mode ----------------------------------------------------

    public function test_secure_mode_makes_a_public_object_401_unsigned(): void
    {
        $env = self::env([], ['activitypub.require_signed_requests' => '1']);
        self::postRow($env['modx'], 'public');
        self::assertDenied(self::thrown($env, Post::class, self::postRequest()), 401, true);
    }

    public function test_secure_mode_public_object_is_200_private_when_signed(): void
    {
        $env = self::env([], ['activitypub.require_signed_requests' => '1']);
        self::postRow($env['modx'], 'public');
        $env = self::envWithKeys($env);
        $response = self::controller($env, Post::class, self::signed($env, 'dave', self::POST, self::postRequest()));
        self::assertPrivateResponse($response);
    }

    public function test_secure_mode_off_keeps_public_object_anonymous(): void
    {
        $env = self::env();
        self::postRow($env['modx'], 'public');
        $response = self::controller($env, Post::class, self::postRequest());
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(Restful::MODERATED_CACHE, $response->getHeaderLine('Cache-Control'));
    }

    public function test_secure_mode_leaves_webfinger_anonymous(): void
    {
        $env = self::env([], ['activitypub.require_signed_requests' => '1']);
        $request = (new ServerRequest('GET', self::SITE . '/activitypub/webfinger'))
            ->withQueryParams(['resource' => 'acct:alice@social.mysite.tld']);
        $response = self::controller($env, WebFingerResource::class, $request);
        self::assertSame(200, $response->getStatusCode());
    }

    public function test_secure_mode_leaves_the_actor_document_anonymous(): void
    {
        $env = self::env([], ['activitypub.require_signed_requests' => '1']);
        $request = (new ServerRequest('GET', self::OWNER))->withAttribute('alias', 'alice');
        $response = self::controller($env, Actor::class, $request);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('public, max-age=3600', $response->getHeaderLine('Cache-Control'));
    }

    public function test_secure_mode_gates_the_followers_collection(): void
    {
        $env = self::env([], ['activitypub.require_signed_requests' => '1']);
        $request = (new ServerRequest('GET', self::OWNER . '/followers'))->withAttribute('alias', 'alice');
        self::assertDenied(self::thrown($env, Followers::class, $request), 401, true);
    }

    public function test_secure_mode_gates_the_liked_collection(): void
    {
        $env = self::env([], ['activitypub.require_signed_requests' => '1']);
        $request = (new ServerRequest('GET', self::OWNER . '/liked'))->withAttribute('alias', 'alice');
        self::assertDenied(self::thrown($env, Liked::class, $request), 401, true);
    }

    public function test_secure_mode_gates_the_outbox(): void
    {
        $env = self::env([], ['activitypub.require_signed_requests' => '1']);
        self::postRow($env['modx'], 'public');
        self::assertDenied(self::thrown($env, Outbox::class, self::outboxRequest()), 401, true);
    }

    // --- 6. outbox audience fix -------------------------------------------

    public function test_outbox_does_not_list_a_downgraded_post_anonymously(): void
    {
        $env = self::env();
        self::postRow($env['modx'], 'public', ['id' => 7]);
        self::postRow($env['modx'], 'followers', ['id' => 8, 'action' => 'Update', 'createdon' => 900]);
        $body = json_decode((string)self::controller($env, Outbox::class, self::outboxRequest())->getBody(), true);
        self::assertSame(0, $body['totalItems']);
    }

    public function test_outbox_lists_an_upgraded_post_anonymously(): void
    {
        $env = self::env();
        self::postRow($env['modx'], 'followers', ['id' => 7]);
        self::postRow($env['modx'], 'public', ['id' => 8, 'action' => 'Update', 'createdon' => 900]);
        $body = json_decode((string)self::controller($env, Outbox::class, self::outboxRequest())->getBody(), true);
        self::assertSame(1, $body['totalItems']);
    }

    public function test_secure_mode_outbox_lists_a_downgraded_post_to_a_signed_follower(): void
    {
        $env = self::env([], ['activitypub.require_signed_requests' => '1']);
        self::postRow($env['modx'], 'public', ['id' => 7]);
        self::postRow($env['modx'], 'followers', ['id' => 8, 'action' => 'Update', 'createdon' => 900]);
        self::addFollower($env['modx'], self::DAVE);
        $env['access'] = new AccessControl($env['modx'], Http::client([self::keyDoc(self::DAVE, $env['keys']['dave'])], $env['log']), new HttpFactory());
        $request = self::signed($env, 'dave', self::OWNER . '/outbox?page=1', self::outboxPageRequest());
        $response = self::controller($env, Outbox::class, $request);
        self::assertPrivateResponse($response);
        $body = json_decode((string)$response->getBody(), true);
        self::assertSame(1, $body['totalItems']);
        self::assertSame(self::POST . '/activity', $body['orderedItems'][0]['id']);
    }
}

<?php

namespace MatDave\ActivityPub\Tests\Unit\Api;

use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use MatDave\ActivityPub\Api\Configuration;
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Actor;
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Followers;
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Following;
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Inbox;
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Liked;
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Outbox;
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Posts\Activity;
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Posts\Post;
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Posts\Replies;
use MatDave\ActivityPub\Api\Controllers\WebFinger\Resource as WebFingerResource;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActivity;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActor;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActorAlias;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeCacheManager;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeFactory;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeResource;
use MatDave\ActivityPub\Tests\Support\Fakes\QueryApplyingModx;
use MatDave\ActivityPub\Tests\Support\Http;
use MatDave\ActivityPub\Tests\Support\Keys;
use MatDave\ActivityPub\Tests\Support\RequestLog;
use MatDave\ActivityPub\Tests\Support\Seeds;
use MatDave\ActivityPub\Tests\Support\Signature;
use MatDave\ActivityPub\Utils\ActivityBuilder;
use MatDave\ActivityPub\Utils\Mentions;
use MatDave\ActivityPub\Utils\TargetResolver;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

/**
 * The old-name surfaces of a renamed actor: every content endpoint answers a
 * 301 to the canonical URI (path remainder and query preserved), the inbox
 * POST is processed instead of redirected, inbound targets and @mentions
 * resolve through the retired name, and WebFinger keeps the requested
 * subject while pointing aliases/self at the canonical actor.
 */
final class ActorRenameRedirectTest extends TestCase
{
    private const NEW_USERNAME = 'alicia';
    private const OLD = 'https://social.mysite.tld/activitypub/users/alice';
    private const NEW = 'https://social.mysite.tld/activitypub/users/alicia';
    private const OLD_POST = self::OLD . '/posts/7';
    private const NEW_POST = self::NEW . '/posts/7';
    private const BOB = 'https://remote.example/bob';

    /**
     * The renamed actor: alicia with the retired alice, one Create row on
     * resource 42 and the cache manager installed.
     */
    private static function env(array $responses = []): array
    {
        $log = new RequestLog();
        $modx = new QueryApplyingModx(['site_url' => Seeds::SITE_URL]);
        $modx->cacheManager = new FakeCacheManager();
        $actor = Seeds::actor($modx, Keys::generate(), self::NEW_USERNAME, 1);
        $modx->actors[] = $actor;
        $alias = new FakeActorAlias(['actor' => 1, 'username' => 'alice', 'createdon' => 100]);
        $alias->modx = $modx;
        $modx->actorAliases[] = $alias;
        $activity = new FakeActivity([
            'id' => 7, 'action' => 'Create', 'type' => 'Note', 'resource' => 42,
            'actor' => 1, 'public' => 1, 'createdon' => 500,
        ]);
        $activity->modx = $modx;
        $modx->activities[] = $activity;
        $modx->resources[42] = new FakeResource([
            'id' => 42, 'pagetitle' => 'Hello', 'context_key' => 'web', 'published' => 1, 'deleted' => 0,
        ]);
        $config = new Configuration(['base_path_manage' => '/activitypub']);
        $inbox = new Inbox($modx, new FakeFactory(), $config, Http::client($responses, $log), new HttpFactory());
        return [$modx, $config, $inbox, $log];
    }

    private static function request(string $url, string $alias, array $attributes = []): ServerRequest
    {
        $request = (new ServerRequest('GET', $url))->withAttribute('alias', $alias);
        foreach ($attributes as $name => $value) {
            $request = $request->withAttribute($name, $value);
        }
        return $request;
    }

    /** @return array<string, array{0: class-string, 1: string, 2: string}> controller, old URL, expected Location */
    public static function redirectProvider(): array
    {
        return [
            'actor document' => [Actor::class, self::OLD, self::NEW],
            'outbox' => [Outbox::class, self::OLD . '/outbox', self::NEW . '/outbox'],
            'outbox page' => [Outbox::class, self::OLD . '/outbox?page=2', self::NEW . '/outbox?page=2'],
            'followers' => [Followers::class, self::OLD . '/followers', self::NEW . '/followers'],
            'followers page' => [Followers::class, self::OLD . '/followers?page=3', self::NEW . '/followers?page=3'],
            'following' => [Following::class, self::OLD . '/following', self::NEW . '/following'],
            'liked' => [Liked::class, self::OLD . '/liked', self::NEW . '/liked'],
            'post object' => [Post::class, self::OLD_POST, self::NEW_POST],
            'post activity' => [Activity::class, self::OLD_POST . '/activity', self::NEW_POST . '/activity'],
            'post replies' => [Replies::class, self::OLD_POST . '/replies', self::NEW_POST . '/replies'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('redirectProvider')]
    public function test_an_old_name_redirects_to_the_canonical_uri(string $controller, string $url, string $location): void
    {
        [$modx, $config] = self::env();
        $request = self::request($url, 'alice', [
            'id' => '7',
            'params' => str_contains($url, '?') ? 'page:' . substr($url, strpos($url, 'page=') + 5) : '',
        ]);
        if (str_contains($url, '?')) {
            $request = $request->withQueryParams(['page' => (int)substr($url, strpos($url, 'page=') + 5)]);
        }

        /** @var \MatDave\ActivityPub\Api\Controllers\Restful $instance */
        $instance = new $controller($modx, new FakeFactory(), $config);
        $response = $instance->get($request);

        self::assertSame(301, $response->getStatusCode());
        self::assertSame($location, $response->getHeaderLine('Location'));
        self::assertSame('', (string)$response->getBody());
    }

    public function test_the_redirect_is_cacheable(): void
    {
        [$modx, $config] = self::env();
        $response = (new Actor($modx, new FakeFactory(), $config))->get(self::request(self::OLD, 'alice'));

        self::assertSame('public, max-age=3600', $response->getHeaderLine('Cache-Control'));
    }

    public function test_the_current_name_is_served_and_not_redirected(): void
    {
        [$modx, $config] = self::env();

        $actor = (new Actor($modx, new FakeFactory(), $config))->get(self::request(self::NEW, self::NEW_USERNAME));
        self::assertSame(200, $actor->getStatusCode());
        self::assertSame('', $actor->getHeaderLine('Location'));

        $outbox = (new Outbox($modx, new FakeFactory(), $config))->get(self::request(self::NEW . '/outbox', self::NEW_USERNAME));
        self::assertSame(200, $outbox->getStatusCode());
        self::assertSame('', $outbox->getHeaderLine('Location'));
    }

    /** The document shape is byte-exact in key order: the builder extraction must not drift. */
    public function test_the_actor_document_keeps_its_exact_shape(): void
    {
        [$modx, $config] = self::env();
        $actor = $modx->actors[0];
        $body = (new Actor($modx, new FakeFactory(), $config))->get(self::request(self::NEW, self::NEW_USERNAME))->getBody();

        $expected = [
            '@context' => ActivityBuilder::CONTEXT,
            'id' => self::NEW,
            'type' => 'Person',
            'following' => self::NEW . '/following',
            'followers' => self::NEW . '/followers',
            'inbox' => self::NEW . '/inbox',
            'outbox' => self::NEW . '/outbox',
            'preferredUsername' => self::NEW_USERNAME,
            'name' => '',
            'manuallyApprovesFollowers' => false,
            'published' => '1970-01-01T00:00:00+00:00',
            'publicKey' => [
                'id' => self::NEW . '#main-key',
                'owner' => self::NEW,
                'publicKeyPem' => $actor->get('publickey'),
            ],
            'alsoKnownAs' => [self::OLD],
        ];

        self::assertSame(json_encode($expected), (string)$body);
    }

    public function test_a_case_variant_of_the_current_name_is_canonicalised(): void
    {
        [$modx, $config] = self::env();

        $response = (new Actor($modx, new FakeFactory(), $config))->get(self::request(self::NEW, 'ALICIA'));

        self::assertSame(301, $response->getStatusCode());
        self::assertSame(self::NEW, $response->getHeaderLine('Location'));
    }

    public function test_an_unknown_name_still_404s(): void
    {
        [$modx, $config] = self::env();

        $this->expectException(\MatDave\ActivityPub\Api\Exceptions\RestfulException::class);
        (new Actor($modx, new FakeFactory(), $config))->get(self::request(self::OLD, 'nobody'));
    }

    // --- the inbox --------------------------------------------------------

    public function test_the_inbox_get_redirects_to_the_canonical_uri(): void
    {
        [$modx, $config] = self::env();

        $response = self::inbox($modx, $config)->get(self::request(self::OLD . '/inbox?page=2', 'alice'));

        self::assertSame(301, $response->getStatusCode());
        self::assertSame(self::NEW . '/inbox?page=2', $response->getHeaderLine('Location'));
    }

    public function test_the_inbox_post_at_an_old_alias_is_processed_not_redirected(): void
    {
        $bobKeys = Keys::generate();
        $bobDoc = Seeds::remoteActorDoc(self::BOB, self::BOB . '/inbox', $bobKeys['public']);
        [$modx, , $inbox, $log] = self::env([
            Http::jsonResponse($bobDoc),
            Http::jsonResponse($bobDoc),
            new Response(202),
        ]);
        $activity = Seeds::followActivity(self::BOB, self::OLD);
        $request = Signature::inboxRequest(self::OLD . '/inbox', $activity, self::BOB . '#main-key', $bobKeys['private'], 'alice');

        $response = $inbox->post($request);

        self::assertSame(202, $response->getStatusCode());
        self::assertSame('', $response->getHeaderLine('Location'));
        self::assertCount(1, $modx->followers);
        self::assertSame(1, (int)$modx->followers[0]->get('actor'));
        $accept = json_decode((string)$log->posts()[0]->getBody(), true);
        self::assertSame(self::NEW, $accept['actor']);
        self::assertSame(self::NEW, $accept['object']['object']);
    }

    // --- inbound targets and mentions -------------------------------------

    public function test_a_like_on_a_retired_post_uri_attributes_to_the_same_resource(): void
    {
        $bobKeys = Keys::generate();
        $bobDoc = Seeds::remoteActorDoc(self::BOB, self::BOB . '/inbox', $bobKeys['public']);
        [$modx, , $inbox] = self::env([Http::jsonResponse($bobDoc)]);
        $like = [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'id' => self::BOB . '#likes/1',
            'type' => 'Like',
            'actor' => self::BOB,
            'object' => self::OLD_POST,
        ];
        $request = Signature::inboxRequest(self::OLD . '/inbox', $like, self::BOB . '#main-key', $bobKeys['private'], 'alice');

        $response = $inbox->post($request);

        self::assertSame(202, $response->getStatusCode());
        self::assertCount(1, $modx->inbounds);
        self::assertSame(self::NEW_POST, $modx->inbounds[0]->get('target'));
        self::assertSame(42, (int)$modx->inbounds[0]->get('resource'));
    }

    public function test_the_target_resolver_maps_a_retired_post_uri_to_the_live_post(): void
    {
        [$modx] = self::env();
        $resolver = new TargetResolver($modx);

        $old = $resolver->resolve(self::OLD_POST);
        $new = $resolver->resolve(self::NEW_POST);

        self::assertNotNull($old);
        self::assertSame(self::NEW_POST, $old['uri']);
        self::assertSame($new['activity'], $old['activity']);
        self::assertSame(42, (int)$old['resource']->get('id'));
    }

    public function test_a_mention_of_the_retired_name_links_to_the_canonical_uri(): void
    {
        [$modx] = self::env();

        $result = (new Mentions($modx))->process('Hello @alice!', Seeds::SITE_URL);

        self::assertSame([['type' => 'Mention', 'href' => self::NEW, 'name' => '@alice@social.mysite.tld']], $result['tags']);
        self::assertContains(self::NEW, $result['cc']);
        self::assertStringContainsString('href="' . self::NEW . '"', $result['content']);
    }

    // --- WebFinger --------------------------------------------------------

    public function test_webfinger_resolves_the_retired_handle_to_the_canonical_actor(): void
    {
        [$modx, $config] = self::env();

        $response = (new WebFingerResource($modx, new FakeFactory(), $config))->get(
            (new ServerRequest('GET', 'https://social.mysite.tld/activitypub/webfinger'))
                ->withQueryParams(['resource' => 'acct:alice@social.mysite.tld'])
        );

        self::assertSame(200, $response->getStatusCode());
        $body = json_decode((string)$response->getBody(), true);
        self::assertSame('acct:alice@social.mysite.tld', $body['subject']);
        self::assertSame([self::NEW], $body['aliases']);
        self::assertSame(self::NEW, $body['links'][0]['href']);
    }

    public function test_webfinger_keeps_the_current_handle(): void
    {
        [$modx, $config] = self::env();

        $response = (new WebFingerResource($modx, new FakeFactory(), $config))->get(
            (new ServerRequest('GET', 'https://social.mysite.tld/activitypub/webfinger'))
                ->withQueryParams(['resource' => 'acct:alicia@social.mysite.tld'])
        );

        $body = json_decode((string)$response->getBody(), true);
        self::assertSame('acct:alicia@social.mysite.tld', $body['subject']);
        self::assertSame([self::NEW], $body['aliases']);
    }

    // --- pre-upgrade ------------------------------------------------------

    public function test_before_the_alias_table_exists_an_old_name_404s(): void
    {
        [$modx, $config] = self::env();
        $modx->existingTables = ['modx_ap_actor', 'modx_ap_activity', 'modx_ap_follower', 'modx_ap_inbound', 'modx_ap_outbound', 'modx_ap_resource', 'modx_ap_status'];

        $this->expectException(\MatDave\ActivityPub\Api\Exceptions\RestfulException::class);
        (new Actor($modx, new FakeFactory(), $config))->get(self::request(self::OLD, 'alice'));
    }

    private static function inbox(QueryApplyingModx $modx, Configuration $config): Inbox
    {
        return new Inbox($modx, new FakeFactory(), $config, Http::client([]), new HttpFactory());
    }
}

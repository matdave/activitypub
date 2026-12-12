<?php

namespace MatDave\ActivityPub\Tests\Unit\Api;

use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use MatDave\ActivityPub\Api\AccessControl;
use MatDave\ActivityPub\Api\Configuration;
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Inbox;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActivity;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeCacheManager;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeFactory;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeFollower;
use MatDave\ActivityPub\Tests\Support\Fakes\QueryApplyingModx;
use MatDave\ActivityPub\Tests\Support\Http;
use MatDave\ActivityPub\Tests\Support\Keys;
use MatDave\ActivityPub\Tests\Support\RequestLog;
use MatDave\ActivityPub\Tests\Support\Seeds;
use MatDave\ActivityPub\Tests\Support\Signature;
use MatDave\ActivityPub\Utils\Signatures\MessageVerifier;
use MODX\Revolution\modX;
use PHPUnit\Framework\TestCase;

/**
 * The key-fetch policy: the followers-only pre-screen (no outbound request
 * for a claimant outside the entitlement set), the fetch bounds and the
 * shared per-minute cap, and the inbound POST path that stays unscreened.
 */
final class KeyFetchPolicyTest extends TestCase
{
    private const SITE = 'https://social.mysite.tld';
    private const OWNER = self::SITE . '/activitypub/users/alice';
    private const DAVE = self::SITE . '/activitypub/users/dave';
    private const POST = self::OWNER . '/posts/7';
    private const INBOX = self::OWNER . '/inbox';
    private const JSON_ACCEPT = 'application/activity+json';
    private const REMOTE = 'https://remote.example/bob';

    /**
     * A fresh access-control environment: alice (1) and dave (2) with real
     * keys, resource 42, the cache and a recorded HTTP client.
     *
     * @return array{modx: QueryApplyingModx, access: AccessControl, keys: array, log: RequestLog}
     */
    private static function env(array $responses = [], array $config = [], ?array $keys = null): array
    {
        $log = new RequestLog();
        $modx = new QueryApplyingModx($config + ['site_url' => Seeds::SITE_URL]);
        $modx->cacheManager = new FakeCacheManager();
        $keys ??= ['alice' => Keys::generate(), 'dave' => Keys::generate()];
        foreach (['alice' => 1, 'dave' => 2] as $name => $id) {
            $modx->actors[] = Seeds::actor($modx, $keys[$name], $name, $id);
        }
        $modx->resources[42] = Seeds::resource(['id' => 42, 'pagetitle' => 'Hello', 'publishedon' => 1000, 'editedon' => 2000]);
        return [
            'modx' => $modx,
            'access' => new AccessControl($modx, Http::client($responses, $log), new HttpFactory()),
            'keys' => $keys,
            'log' => $log,
        ];
    }

    private static function postRow(QueryApplyingModx $modx, string $audience): FakeActivity
    {
        $public = $audience === 'public' ? 1 : 0;
        $row = new FakeActivity([
            'id' => 7,
            'action' => 'Create',
            'type' => 'Note',
            'resource' => 42,
            'actor' => 1,
            'public' => $public,
            'to' => json_encode([$audience === 'public' ? 'https://www.w3.org/ns/activitystreams#Public' : self::OWNER . '/followers']),
            'cc' => json_encode([]),
            'createdon' => 500,
        ]);
        $row->modx = $modx;
        $modx->activities[] = $row;
        return $row;
    }

    private static function addFollower(QueryApplyingModx $modx, string $user): void
    {
        $row = new FakeFollower(['id' => 300 + count($modx->followers), 'actor' => 1, 'user' => $user, 'approved' => 1, 'createdon' => 100]);
        $row->modx = $modx;
        $modx->followers[] = $row;
    }

    private static function keyDoc(string $uri, array $keys): Response
    {
        return Http::jsonResponse(Seeds::remoteActorDoc($uri, $uri . '/inbox', $keys['public']));
    }

    private static function signed(array $env, string $actor, string $url = self::POST): ServerRequest
    {
        $uri = $actor === 'dave' ? self::DAVE : self::OWNER;
        return Signature::getRequest($url, $uri . '#main-key', $env['keys'][$actor]['private']);
    }

    /** A signature carrying the mandatory headers but an unverifiable value. */
    private static function junkRequest(string $keyId): ServerRequest
    {
        return new ServerRequest('GET', self::POST, [
            'Accept' => self::JSON_ACCEPT,
            'Date' => gmdate('D, d M Y H:i:s \G\M\T'),
            'Signature' => 'keyId="' . $keyId . '",algorithm="rsa-sha256",headers="(request-target) host date",signature="' . base64_encode('x') . '"',
        ]);
    }

    private static function owner(array $env): object
    {
        return $env['modx']->actors[0];
    }

    // --- 1. the followers-only pre-screen ---------------------------------

    public function test_a_non_follower_claim_is_404_without_any_fetch(): void
    {
        $env = self::env();
        $row = self::postRow($env['modx'], 'followers');
        $decision = $env['access']->authorize(self::signed($env, 'dave'), $row, self::owner($env));
        self::assertCount(0, $env['log']->gets());
        self::assertSame(AccessControl::DENY_NOT_FOUND, $decision);
        self::assertSame(404, $env['access']->exception($decision)->getStatusCode());
    }

    public function test_an_approved_follower_is_fetched_once_then_served_from_cache(): void
    {
        $keys = ['alice' => Keys::generate(), 'dave' => Keys::generate()];
        $env = self::env([self::keyDoc(self::DAVE, $keys['dave'])], [], $keys);
        self::addFollower($env['modx'], self::DAVE);
        $row = self::postRow($env['modx'], 'followers');
        self::assertSame(AccessControl::ALLOW, $env['access']->authorize(self::signed($env, 'dave'), $row, self::owner($env)));
        self::assertCount(1, $env['log']->gets());
        self::assertSame(AccessControl::ALLOW, $env['access']->authorize(self::signed($env, 'dave'), $row, self::owner($env)));
        self::assertCount(1, $env['log']->gets());
    }

    public function test_a_mentioned_actor_is_entitled_and_fetched_once(): void
    {
        $keys = ['alice' => Keys::generate(), 'dave' => Keys::generate()];
        $env = self::env([self::keyDoc(self::DAVE, $keys['dave'])], [], $keys);
        $row = self::postRow($env['modx'], 'followers');
        $row->pinnedContent = 'hello @dave';
        $decision = $env['access']->authorize(self::signed($env, 'dave'), $row, self::owner($env));
        self::assertSame(AccessControl::ALLOW, $decision);
        self::assertCount(1, $env['log']->gets());
        self::assertSame(self::DAVE, (string)$env['log']->gets()[0]->getUri());
    }

    // --- 2. the fetch bounds and the global cap ---------------------------

    public function test_the_fetch_carries_the_three_second_options(): void
    {
        $keys = ['alice' => Keys::generate(), 'dave' => Keys::generate()];
        $env = self::env([self::keyDoc(self::DAVE, $keys['dave'])], [], $keys);
        self::addFollower($env['modx'], self::DAVE);
        $row = self::postRow($env['modx'], 'followers');
        self::assertSame(AccessControl::ALLOW, $env['access']->authorize(self::signed($env, 'dave'), $row, self::owner($env)));
        $options = $env['log']->optionsAt(0);
        self::assertSame(3.0, $options['timeout'] ?? null);
        self::assertSame(3.0, $options['connect_timeout'] ?? null);
        self::assertFalse($options['allow_redirects'] ?? null);
    }

    public function test_an_oversized_key_document_is_rejected_without_parsing(): void
    {
        $keys = ['alice' => Keys::generate(), 'dave' => Keys::generate()];
        $doc = Seeds::remoteActorDoc(self::DAVE, self::DAVE . '/inbox', $keys['dave']['public']);
        // valid JSON plus padding: parsing it would succeed, the 1 MB cap must not
        $oversized = json_encode($doc) . str_repeat(' ', 1048576);
        $env = self::env([new Response(200, ['Content-Type' => self::JSON_ACCEPT], $oversized)], [], $keys);
        self::addFollower($env['modx'], self::DAVE);
        $row = self::postRow($env['modx'], 'followers');
        $decision = $env['access']->authorize(self::signed($env, 'dave'), $row, self::owner($env));
        self::assertSame(AccessControl::DENY_UNAUTHORIZED, $decision);
        self::assertCount(1, $env['log']->gets());
        self::assertGreaterThan(0, $env['modx']->logCount(modX::LOG_LEVEL_WARN, 'larger than'));
    }

    public function test_the_global_cap_stops_the_next_fetch_and_answers_with_retry_after(): void
    {
        $env = self::env(
            array_fill(0, MessageVerifier::KEY_FETCH_LIMIT_PER_MINUTE, new Response(404)),
            ['activitypub.require_signed_requests' => '1'],
        );
        $row = self::postRow($env['modx'], 'public');
        $owner = self::owner($env);
        $access = $env['access'];
        for ($i = 0; $i < MessageVerifier::KEY_FETCH_LIMIT_PER_MINUTE; $i++) {
            $decision = $access->authorize(self::junkRequest('https://junk.example/actors/' . $i . '#main-key'), $row, $owner);
            self::assertSame(AccessControl::DENY_UNAUTHORIZED, $decision, 'request ' . $i);
        }
        self::assertCount(MessageVerifier::KEY_FETCH_LIMIT_PER_MINUTE, $env['log']->gets());
        $decision = $access->authorize(self::junkRequest('https://junk.example/actors/over#main-key'), $row, $owner);
        self::assertCount(MessageVerifier::KEY_FETCH_LIMIT_PER_MINUTE, $env['log']->gets());
        self::assertSame(AccessControl::DENY_THROTTLED, $decision);
        $exception = $access->exception($decision);
        self::assertSame(401, $exception->getStatusCode());
        self::assertGreaterThan(0, (int)($exception->getHeaders()['Retry-After'] ?? 0));
    }

    // --- 3. the inbound POST path is not pre-screened ---------------------

    /**
     * @return array{modx: QueryApplyingModx, inbox: Inbox, log: RequestLog}
     */
    private static function inboxEnv(array $responses = []): array
    {
        $log = new RequestLog();
        $modx = new QueryApplyingModx(['site_url' => Seeds::SITE_URL]);
        $modx->cacheManager = new FakeCacheManager();
        $modx->actors[] = Seeds::actor($modx, Keys::generate(), 'alice', 1);
        $row = new FakeActivity(['id' => 7, 'action' => 'Create', 'type' => 'Note', 'resource' => 42, 'actor' => 1, 'public' => 1]);
        $row->modx = $modx;
        $modx->activities[] = $row;
        $modx->resources[42] = Seeds::resource(['id' => 42, 'pagetitle' => 'Hello']);
        $inbox = new Inbox(
            $modx,
            new FakeFactory(),
            new Configuration(['base_path_manage' => '/activitypub']),
            Http::client($responses, $log),
            new HttpFactory(),
        );
        return ['modx' => $modx, 'inbox' => $inbox, 'log' => $log];
    }

    private static function like(string $remoteId): array
    {
        return [
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'id' => $remoteId,
            'type' => 'Like',
            'actor' => self::REMOTE,
            'object' => self::POST,
        ];
    }

    public function test_an_inbox_post_from_a_new_actor_is_not_pre_screened(): void
    {
        $bobKeys = Keys::generate();
        $env = self::inboxEnv([Http::jsonResponse(Seeds::remoteActorDoc(self::REMOTE, self::REMOTE . '/inbox', $bobKeys['public']))]);
        $like = self::like(self::REMOTE . '#likes/1');
        $response = $env['inbox']->post(Signature::inboxRequest(self::INBOX, $like, self::REMOTE . '#main-key', $bobKeys['private'], 'alice'));
        self::assertSame(202, $response->getStatusCode());
        self::assertCount(1, $env['log']->gets());
    }

    public function test_a_post_with_a_cached_key_makes_no_fetch(): void
    {
        $bobKeys = Keys::generate();
        $env = self::inboxEnv([Http::jsonResponse(Seeds::remoteActorDoc(self::REMOTE, self::REMOTE . '/inbox', $bobKeys['public']))]);
        $env['inbox']->post(Signature::inboxRequest(self::INBOX, self::like(self::REMOTE . '#likes/1'), self::REMOTE . '#main-key', $bobKeys['private'], 'alice'));
        $log = new RequestLog();
        $second = new Inbox(
            $env['modx'],
            new FakeFactory(),
            new Configuration(['base_path_manage' => '/activitypub']),
            Http::client([new Response(500)], $log),
            new HttpFactory(),
        );
        $response = $second->post(Signature::inboxRequest(self::INBOX, self::like(self::REMOTE . '#likes/2'), self::REMOTE . '#main-key', $bobKeys['private'], 'alice'));
        self::assertSame(202, $response->getStatusCode());
        self::assertCount(0, $log->all());
    }
}

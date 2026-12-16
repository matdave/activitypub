<?php

namespace MatDave\ActivityPub\Tests\Unit\Processors;

use GuzzleHttp\Psr7\Response;
use MatDave\ActivityPub\Processors\Credential\Get;
use MatDave\ActivityPub\Processors\Credential\Link;
use MatDave\ActivityPub\Processors\Credential\SetEnabled;
use MatDave\ActivityPub\Processors\Credential\Unlink;
use MatDave\ActivityPub\Tests\Support\ConditionModx;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActor;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeCredential;
use MatDave\ActivityPub\Tests\Support\Http;
use MatDave\ActivityPub\Tests\Support\RequestLog;
use MatDave\ActivityPub\Tests\Support\Seeds;
use MatDave\ActivityPub\Utils\MastodonClient;
use MatDave\ActivityPub\Utils\Permissions;
use MatDave\ActivityPub\Utils\SecretBox;
use PHPUnit\Framework\TestCase;

/**
 * The linked-account lifecycle: link, re-link, unlink and the cross-post
 * toggle. The stored secret is always ciphertext, the responses never carry
 * the token or its ciphertext, and every processor acts on the caller's own
 * actor only.
 */
final class CredentialProcessorsTest extends TestCase
{
    private const TOKEN = 'mastodon-token-123';
    private const KEY = 'credential-secret-key';

    private static function modx(bool $withKey = true): ConditionModx
    {
        $config = ['site_url' => 'https://social.mysite.tld/'];
        if ($withKey) {
            $config[SecretBox::SETTING_KEY] = base64_encode(random_bytes(32));
        }
        $modx = new ConditionModx($config);
        $modx->user = Seeds::user(1, 'alice');
        $modx->permissions = [Permissions::ACCOUNT => true];

        self::addActor($modx, 1, 1, 'alice');
        self::addActor($modx, 2, 2, 'bob');

        return $modx;
    }

    private static function addActor(ConditionModx $modx, int $id, int $userId, string $username): void
    {
        $actor = new FakeActor(['id' => $id, 'user' => $userId, 'username' => $username, 'type' => 'Person']);
        $actor->modx = $modx;
        $modx->actors[] = $actor;
    }

    private static function seedCredential(ConditionModx $modx, int $actorId, array $meta = []): FakeCredential
    {
        $row = new FakeCredential([
            'actor' => $actorId,
            'service' => 'mastodon',
            'secret' => (string)(new SecretBox($modx))->encrypt(self::TOKEN),
            'meta' => json_encode($meta + [
                'instance' => 'mastodon.social',
                'account_id' => '99',
                'acct' => 'bob',
                'username' => 'bob',
                'display_name' => 'Bob',
                'avatar' => '',
                'enabled' => true,
            ]),
            'verifiedon' => 1000,
            'createdon' => 500,
        ]);
        $row->modx = $modx;
        $modx->credentials[] = $row;

        return $row;
    }

    private static function accountResponse(): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'id' => '42',
            'acct' => 'alice',
            'username' => 'alice',
            'display_name' => 'Alice',
            'avatar' => 'https://files.mastodon.social/avatar.png',
        ]));
    }

    /** @param array<int, mixed> $responses */
    private static function client(ConditionModx $modx, array $responses, ?RequestLog $log = null): MastodonClient
    {
        return new MastodonClient(
            $modx,
            Http::client($responses, $log),
            static fn (string $host): array => ['93.184.216.34']
        );
    }

    private static function runProcessor(ConditionModx $modx, string $class, array $props = [], ?MastodonClient $client = null): array
    {
        $modx->error->reset();
        $processor = $class::getInstance($modx, $class, $props);
        if ($client !== null) {
            $processor->client = $client;
        }
        $response = $processor->run()->response;

        return is_string($response) ? (json_decode($response, true) ?? []) : (is_array($response) ? $response : []);
    }

    private static function link(ConditionModx $modx, string $token = self::TOKEN, array $props = []): array
    {
        return self::runProcessor($modx, Link::class, $props + [
            'instance' => 'mastodon.social',
            'token' => $token,
        ], self::client($modx, [self::accountResponse()]));
    }

    private static function credential(ConditionModx $modx): ?FakeCredential
    {
        foreach ($modx->credentials as $row) {
            return $row;
        }
        return null;
    }

    public function test_a_valid_token_is_stored_as_ciphertext(): void
    {
        $modx = self::modx();
        $response = self::link($modx);

        self::assertTrue($response['success']);
        self::assertCount(1, $modx->credentials);
        $row = $modx->credentials[0];
        self::assertSame(1, (int)$row->get('actor'));
        self::assertSame('mastodon', $row->get('service'));
        self::assertNotSame(self::TOKEN, $row->get('secret'));
        self::assertStringStartsWith(SecretBox::VERSION . ':', (string)$row->get('secret'));
        self::assertSame(self::TOKEN, (new SecretBox($modx))->decrypt($row->get('secret')));
        self::assertGreaterThan(0, (int)$row->get('verifiedon'));
        self::assertGreaterThan(0, (int)$row->get('createdon'));
    }

    public function test_the_stored_meta_is_the_account_summary(): void
    {
        $modx = self::modx();
        self::link($modx);

        $meta = json_decode((string)$modx->credentials[0]->get('meta'), true);
        self::assertSame('mastodon.social', $meta['instance']);
        self::assertSame('42', $meta['account_id']);
        self::assertSame('alice', $meta['acct']);
        self::assertSame('alice', $meta['username']);
        self::assertSame('Alice', $meta['display_name']);
        self::assertSame('https://files.mastodon.social/avatar.png', $meta['avatar']);
        self::assertTrue($meta['enabled']);
    }

    public function test_the_link_response_carries_no_token_or_ciphertext(): void
    {
        $modx = self::modx();
        $response = self::link($modx);
        $object = $response['object'];
        $json = (string)json_encode($response);

        self::assertSame(true, $object['linked']);
        self::assertSame('alice@mastodon.social', $object['handle']);
        self::assertArrayNotHasKey('token', $object);
        self::assertArrayNotHasKey('secret', $object);
        self::assertArrayNotHasKey('meta', $object);
        self::assertStringNotContainsString(self::TOKEN, $json);
        self::assertStringNotContainsString((string)$modx->credentials[0]->get('secret'), $json);
    }

    public function test_re_linking_replaces_the_single_row_and_keeps_the_enabled_flag(): void
    {
        $modx = self::modx();
        self::link($modx);
        $modx->credentials[0]->set('createdon', 1000);
        self::runProcessor($modx, SetEnabled::class, ['enabled' => '0']);

        $newToken = 'new-token-456';
        $response = self::runProcessor($modx, Link::class, [
            'instance' => 'mastodon.social',
            'token' => $newToken,
        ], self::client($modx, [self::accountResponse()]));

        self::assertTrue($response['success']);
        self::assertCount(1, $modx->credentials);
        $row = $modx->credentials[0];
        self::assertSame($newToken, (new SecretBox($modx))->decrypt($row->get('secret')));
        self::assertSame(1000, (int)$row->get('createdon'));
        self::assertFalse(json_decode((string)$row->get('meta'), true)['enabled']);
        self::assertSame(false, $response['object']['enabled']);
    }

    public function test_get_never_returns_the_token_or_ciphertext(): void
    {
        $modx = self::modx();
        self::link($modx);

        $response = self::runProcessor($modx, Get::class);
        $object = $response['object'];
        $json = (string)json_encode($response);

        self::assertTrue($response['success']);
        self::assertSame(true, $object['linked']);
        self::assertSame('mastodon.social', $object['instance']);
        self::assertSame('alice@mastodon.social', $object['handle']);
        self::assertSame('Alice', $object['display_name']);
        self::assertGreaterThan(0, (int)$object['verifiedon']);
        self::assertArrayNotHasKey('token', $object);
        self::assertArrayNotHasKey('secret', $object);
        self::assertArrayNotHasKey('meta', $object);
        self::assertStringNotContainsString(self::TOKEN, $json);
        self::assertStringNotContainsString((string)$modx->credentials[0]->get('secret'), $json);
    }

    public function test_get_without_a_credential_is_unlinked(): void
    {
        $object = self::runProcessor(self::modx(), Get::class)['object'];

        self::assertFalse($object['linked']);
        self::assertSame('', $object['instance']);
        self::assertFalse($object['enabled']);
    }

    public function test_unlink_removes_the_row_and_is_idempotent(): void
    {
        $modx = self::modx();
        self::link($modx);

        $first = self::runProcessor($modx, Unlink::class);
        self::assertTrue($first['success']);
        self::assertFalse($first['object']['linked']);
        self::assertSame([], $modx->credentials);

        $second = self::runProcessor($modx, Unlink::class);
        self::assertTrue($second['success']);
        self::assertFalse($second['object']['linked']);
    }

    public function test_an_invalid_token_stores_nothing(): void
    {
        $modx = self::modx();
        $response = self::runProcessor($modx, Link::class, [
            'instance' => 'mastodon.social',
            'token' => self::TOKEN,
        ], self::client($modx, [new Response(401)]));

        self::assertFalse($response['success']);
        self::assertSame(MastodonClient::ERROR_UNAUTHORIZED, $response['object']['error']);
        self::assertSame([], $modx->credentials);
    }

    public function test_a_rate_limit_error_surfaces_the_retry_after(): void
    {
        $modx = self::modx();
        $response = self::runProcessor($modx, Link::class, [
            'instance' => 'mastodon.social',
            'token' => self::TOKEN,
        ], self::client($modx, [new Response(429, ['Retry-After' => '90'])]));

        self::assertFalse($response['success']);
        self::assertSame(MastodonClient::ERROR_RATE_LIMITED, $response['object']['error']);
        self::assertSame(90, $response['object']['retry_after']);
    }

    public function test_an_invalid_instance_stores_nothing_and_makes_no_request(): void
    {
        $modx = self::modx();
        $log = new RequestLog();
        $response = self::runProcessor($modx, Link::class, [
            'instance' => 'http://mastodon.social',
            'token' => self::TOKEN,
        ], self::client($modx, [self::accountResponse()], $log));

        self::assertFalse($response['success']);
        self::assertSame([], $log->requests);
        self::assertSame([], $modx->credentials);
    }

    public function test_a_missing_key_stores_nothing(): void
    {
        $modx = self::modx(false);
        $response = self::link($modx);

        self::assertFalse($response['success']);
        self::assertSame([], $modx->credentials);
        self::assertGreaterThanOrEqual(1, $modx->logCount(\MODX\Revolution\modX::LOG_LEVEL_WARN, SecretBox::SETTING_KEY));
    }

    public function test_the_enabled_toggle_persists(): void
    {
        $modx = self::modx();
        self::link($modx);

        $disabled = self::runProcessor($modx, SetEnabled::class, ['enabled' => '0']);
        self::assertTrue($disabled['success']);
        self::assertFalse($disabled['object']['enabled']);
        self::assertFalse(json_decode((string)$modx->credentials[0]->get('meta'), true)['enabled']);

        $enabled = self::runProcessor($modx, SetEnabled::class, ['enabled' => '1']);
        self::assertTrue($enabled['success']);
        self::assertTrue($enabled['object']['enabled']);
        self::assertTrue(json_decode((string)$modx->credentials[0]->get('meta'), true)['enabled']);
    }

    public function test_the_toggle_requires_a_linked_account(): void
    {
        $response = self::runProcessor(self::modx(), SetEnabled::class, ['enabled' => '0']);

        self::assertFalse($response['success']);
    }

    public function test_a_foreign_actor_id_is_denied_and_changes_nothing(): void
    {
        $modx = self::modx();
        self::link($modx);
        $bob = self::seedCredential($modx, 2, ['username' => 'bob', 'acct' => 'bob']);

        $link = self::runProcessor($modx, Link::class, [
            'actor' => 2,
            'instance' => 'mastodon.social',
            'token' => self::TOKEN,
        ], self::client($modx, [self::accountResponse()]));
        self::assertFalse($link['success']);
        self::assertCount(2, $modx->credentials);

        $unlink = self::runProcessor($modx, Unlink::class, ['actor' => 2]);
        self::assertFalse($unlink['success']);
        self::assertCount(2, $modx->credentials);
        self::assertSame(1, (int)$modx->credentials[0]->get('actor'));
        self::assertSame(2, (int)$bob->get('actor'));

        $get = self::runProcessor($modx, Get::class, ['actor' => 2]);
        self::assertFalse($get['success']);
    }

    public function test_the_processors_require_the_account_permission(): void
    {
        $modx = self::modx();
        $modx->permissions[Permissions::ACCOUNT] = false;

        foreach ([Link::class, Get::class, Unlink::class, SetEnabled::class] as $class) {
            $response = self::runProcessor($modx, $class, [
                'instance' => 'mastodon.social',
                'token' => self::TOKEN,
            ], self::client($modx, [self::accountResponse()]));
            self::assertFalse($response['success'], $class);
        }
        self::assertSame([], $modx->credentials);
    }

    public function test_a_user_without_an_actor_cannot_link(): void
    {
        $modx = self::modx();
        $modx->actors = [];

        $response = self::runProcessor($modx, Link::class, [
            'instance' => 'mastodon.social',
            'token' => self::TOKEN,
        ], self::client($modx, [self::accountResponse()]));

        self::assertFalse($response['success']);
        self::assertSame([], $modx->credentials);
    }
}

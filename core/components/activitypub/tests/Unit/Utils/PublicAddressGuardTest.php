<?php

namespace MatDave\ActivityPub\Tests\Unit\Utils;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use MatDave\ActivityPub\Utils\PublicAddressGuard;
use MatDave\ActivityPub\Utils\Signatures\MessageVerifier;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Federation requests go to URLs taken from remote documents (keyIds,
 * actor ids, inboxes). The guard keeps them on the public internet: no
 * loopback, private, link-local (cloud metadata) or reserved address, no
 * non-http scheme, and the vetted address is pinned against DNS rebinding.
 */
final class PublicAddressGuardTest extends TestCase
{
    private MockHandler $mock;

    /** @param array<string, string[]> $dns */
    private function client(array $dns = []): \GuzzleHttp\Client
    {
        $this->mock = new MockHandler([new Response(200)]);
        return PublicAddressGuard::client(
            ['handler' => HandlerStack::create($this->mock)],
            static fn (string $host): array => $dns[$host] ?? [],
        );
    }

    /** @return array<string, array{string, array<string, string[]>}> */
    public static function refused(): array
    {
        return [
            'loopback literal' => ['http://127.0.0.1:8080/admin', []],
            'cloud metadata' => ['http://169.254.169.254/latest/meta-data/', []],
            'private ipv6' => ['http://[fd00::1]/', []],
            'mapped loopback' => ['http://[::ffff:127.0.0.1]/', []],
            'name on a private network' => ['https://intranet.example/key', ['intranet.example' => ['10.0.0.5']]],
            'one private answer among public ones' => ['https://mixed.example/key', ['mixed.example' => ['93.184.216.34', '192.168.1.2']]],
            'unresolvable' => ['https://nowhere.example/key', []],
            'file scheme' => ['file:///etc/passwd', []],
        ];
    }

    /** @param array<string, string[]> $dns */
    #[DataProvider('refused')]
    public function test_non_public_targets_are_refused_before_any_connection(string $url, array $dns): void
    {
        $client = $this->client($dns);
        try {
            $client->request('GET', $url);
            self::fail('the request to ' . $url . ' was sent');
        } catch (ConnectException $e) {
            self::assertStringStartsWith('refused', $e->getMessage());
        }
        self::assertCount(1, $this->mock, 'nothing reached the handler');
    }

    public function test_a_public_host_is_sent_with_its_vetted_address_pinned(): void
    {
        $client = $this->client(['remote.example' => ['93.184.216.34']]);

        self::assertSame(200, $client->request('GET', 'https://remote.example/users/bob')->getStatusCode());
        self::assertSame(['remote.example:443:93.184.216.34'], $this->mock->getLastOptions()['curl'][CURLOPT_RESOLVE]);
    }

    public function test_the_key_owner_must_share_the_key_origin(): void
    {
        self::assertTrue(MessageVerifier::sameOrigin('https://remote.example/users/bob#main-key', 'https://remote.example/users/bob'));
        self::assertTrue(MessageVerifier::sameOrigin('https://Remote.example:443/key', 'https://remote.example/users/bob'));
        self::assertFalse(MessageVerifier::sameOrigin('https://evil.example/key', 'https://mastodon.example/users/victim'));
        self::assertFalse(MessageVerifier::sameOrigin('http://remote.example/key', 'https://remote.example/users/bob'));
        self::assertFalse(MessageVerifier::sameOrigin('https://remote.example:8443/key', 'https://remote.example/users/bob'));
        self::assertFalse(MessageVerifier::sameOrigin('relative/key', 'relative/owner'));
    }
}

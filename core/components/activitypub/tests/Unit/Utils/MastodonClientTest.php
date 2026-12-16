<?php

namespace MatDave\ActivityPub\Tests\Unit\Utils;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request as PsrRequest;
use GuzzleHttp\Psr7\Response;
use MatDave\ActivityPub\Tests\Support\FakeModx;
use MatDave\ActivityPub\Tests\Support\Http;
use MatDave\ActivityPub\Tests\Support\RequestLog;
use MatDave\ActivityPub\Utils\MastodonClient;
use PHPUnit\Framework\TestCase;

/**
 * The Mastodon token verification: the account document is parsed, every
 * failure is classified (never thrown), the token never reaches the log, and
 * the host guard refuses everything that is not a public HTTPS hostname
 * before a request is made.
 */
final class MastodonClientTest extends TestCase
{
    private const TOKEN = 'super-secret-token';

    private static function client(array $responses, ?RequestLog $log = null, ?array $addresses = null): MastodonClient
    {
        $addresses ??= ['93.184.216.34'];

        return new MastodonClient(
            new FakeModx(),
            Http::client($responses, $log),
            static fn (string $host): array => $addresses
        );
    }

    private static function accountResponse(): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'id' => '42',
            'acct' => 'alice',
            'username' => 'alice',
            'display_name' => 'Alice',
            'avatar' => 'https://files.mastodon.social/avatar.png',
            'note' => 'ignored',
        ]));
    }

    public function test_a_successful_verification_returns_the_account_summary(): void
    {
        $result = self::client([self::accountResponse()])->verifyCredentials('mastodon.social', self::TOKEN);

        self::assertTrue($result['ok']);
        self::assertSame(200, $result['status']);
        self::assertNull($result['error']);
        self::assertSame([
            'id' => '42',
            'acct' => 'alice',
            'username' => 'alice',
            'display_name' => 'Alice',
            'avatar' => 'https://files.mastodon.social/avatar.png',
        ], $result['account']);
    }

    public function test_the_request_uses_the_house_options_and_the_bearer_token(): void
    {
        $log = new RequestLog();
        self::client([self::accountResponse()], $log)->verifyCredentials('https://Mastodon.Social/', self::TOKEN);

        self::assertCount(1, $log->requests);
        $request = $log->requests[0];
        self::assertSame('GET', $request->getMethod());
        self::assertSame('https://mastodon.social/api/v1/accounts/verify_credentials', (string)$request->getUri());
        self::assertSame('Bearer ' . self::TOKEN, $request->getHeaderLine('Authorization'));
        self::assertSame('application/json', $request->getHeaderLine('Accept'));

        $options = $log->options[0];
        self::assertSame(10.0, $options['timeout']);
        self::assertSame(3.0, $options['connect_timeout']);
        self::assertFalse($options['allow_redirects']);
        self::assertFalse($options['http_errors']);
    }

    public function test_the_token_is_never_logged(): void
    {
        $modx = new FakeModx();
        // the exception path is the one that logs, so it is the one that can leak
        $exception = new ConnectException(
            'failed GET https://mastodon.social/api/v1/accounts/verify_credentials',
            new PsrRequest('GET', 'https://mastodon.social/api/v1/accounts/verify_credentials')
        );
        $client = new MastodonClient($modx, Http::client([$exception]), static fn (): array => ['93.184.216.34']);

        $client->verifyCredentials('mastodon.social', self::TOKEN);

        $log = implode("\n", $modx->messages());
        self::assertNotSame('', $log);
        self::assertStringNotContainsString(self::TOKEN, $log);
        self::assertStringNotContainsString('Bearer', $log);
        self::assertStringNotContainsString('Authorization', $log);
    }

    public function test_401_and_403_are_unauthorized(): void
    {
        foreach ([401, 403] as $status) {
            $result = self::client([new Response($status)])->verifyCredentials('mastodon.social', self::TOKEN);
            self::assertFalse($result['ok'], (string)$status);
            self::assertSame(MastodonClient::ERROR_UNAUTHORIZED, $result['error'], (string)$status);
            self::assertSame($status, $result['status']);
        }
    }

    public function test_404_and_422_are_an_invalid_instance(): void
    {
        foreach ([404, 422] as $status) {
            $result = self::client([new Response($status)])->verifyCredentials('mastodon.social', self::TOKEN);
            self::assertSame(MastodonClient::ERROR_INVALID_INSTANCE, $result['error'], (string)$status);
        }
    }

    public function test_429_surfaces_the_retry_after_seconds(): void
    {
        $result = self::client([new Response(429, ['Retry-After' => '120'])])
            ->verifyCredentials('mastodon.social', self::TOKEN);

        self::assertSame(MastodonClient::ERROR_RATE_LIMITED, $result['error']);
        self::assertSame(120, $result['retry_after']);
    }

    public function test_429_surfaces_an_http_date_retry_after(): void
    {
        $header = gmdate('D, d M Y H:i:s \G\M\T', time() + 60);
        $result = self::client([new Response(429, ['Retry-After' => $header])])
            ->verifyCredentials('mastodon.social', self::TOKEN);

        self::assertSame(MastodonClient::ERROR_RATE_LIMITED, $result['error']);
        self::assertNotNull($result['retry_after']);
        self::assertGreaterThan(50, $result['retry_after']);
        self::assertLessThanOrEqual(60, $result['retry_after']);
    }

    public function test_a_server_error_is_classified(): void
    {
        $result = self::client([new Response(503)])->verifyCredentials('mastodon.social', self::TOKEN);

        self::assertSame(MastodonClient::ERROR_SERVER_ERROR, $result['error']);
    }

    public function test_an_unexpected_4xx_is_an_invalid_instance(): void
    {
        $result = self::client([new Response(418)])->verifyCredentials('mastodon.social', self::TOKEN);

        self::assertSame(MastodonClient::ERROR_INVALID_INSTANCE, $result['error']);
    }

    public function test_a_transport_failure_is_unreachable_and_not_thrown(): void
    {
        $exception = new ConnectException('connection timed out', new PsrRequest('GET', 'https://mastodon.social'));

        $result = self::client([$exception])->verifyCredentials('mastodon.social', self::TOKEN);

        self::assertFalse($result['ok']);
        self::assertSame(MastodonClient::ERROR_UNREACHABLE, $result['error']);
        self::assertNull($result['status']);
    }

    public function test_a_broken_document_is_an_invalid_response(): void
    {
        $result = self::client([new Response(200, [], 'not json')])->verifyCredentials('mastodon.social', self::TOKEN);

        self::assertSame(MastodonClient::ERROR_INVALID_RESPONSE, $result['error']);
    }

    public function test_a_document_without_an_account_id_is_an_invalid_response(): void
    {
        $result = self::client([new Response(200, [], json_encode(['username' => 'alice']))])
            ->verifyCredentials('mastodon.social', self::TOKEN);

        self::assertSame(MastodonClient::ERROR_INVALID_RESPONSE, $result['error']);
    }

    public function test_an_oversized_document_is_rejected(): void
    {
        $body = str_repeat('a', MastodonClient::MAX_BODY_BYTES + 1);
        $result = self::client([new Response(200, [], $body)])->verifyCredentials('mastodon.social', self::TOKEN);

        self::assertSame(MastodonClient::ERROR_INVALID_RESPONSE, $result['error']);
    }

    public function test_an_empty_token_is_unauthorized_without_a_request(): void
    {
        $log = new RequestLog();
        $result = self::client([self::accountResponse()], $log)->verifyCredentials('mastodon.social', '   ');

        self::assertSame(MastodonClient::ERROR_UNAUTHORIZED, $result['error']);
        self::assertSame([], $log->requests);
    }

    public function test_an_unresolvable_host_is_unreachable_without_a_request(): void
    {
        $log = new RequestLog();
        $result = self::client([self::accountResponse()], $log, [])->verifyCredentials('mastodon.social', self::TOKEN);

        self::assertSame(MastodonClient::ERROR_UNREACHABLE, $result['error']);
        self::assertSame([], $log->requests);
    }

    public static function rejectedInstanceProvider(): array
    {
        return [
            'plain http' => ['http://mastodon.social'],
            'ipv4 literal' => ['https://93.184.216.34'],
            'bare ipv4 literal' => ['93.184.216.34'],
            'ipv6 literal' => ['https://[2606:4700:4700::1111]'],
            'localhost' => ['localhost'],
            'localhost with scheme' => ['https://localhost'],
            'localhost subdomain' => ['https://mastodon.localhost'],
            'path' => ['https://mastodon.social/users/alice'],
            'bare path' => ['mastodon.social/users'],
            'query' => ['https://mastodon.social?foo=bar'],
            'fragment' => ['https://mastodon.social#x'],
            'userinfo' => ['https://user:pass@mastodon.social'],
            'explicit port' => ['https://mastodon.social:8443'],
            'single label' => ['intranet'],
            'reserved name' => ['mastodon.example'],
            'reserved suffix' => ['social.test'],
            'underscore' => ['mastodon_social.example.org'],
        ];
    }

    /**
     * @dataProvider rejectedInstanceProvider
     */
    public function test_the_host_guard_rejects_the_input_before_a_request(string $instance): void
    {
        $log = new RequestLog();
        $result = self::client([self::accountResponse()], $log)->verifyCredentials($instance, self::TOKEN);

        self::assertFalse($result['ok'], $instance);
        self::assertSame(MastodonClient::ERROR_INVALID_INSTANCE, $result['error'], $instance);
        self::assertSame([], $log->requests, $instance);
    }

    public static function privateAddressProvider(): array
    {
        return [
            'rfc1918' => ['10.0.0.5'],
            'rfc1918 172' => ['172.16.4.4'],
            'rfc1918 192' => ['192.168.1.10'],
            'loopback' => ['127.0.0.1'],
            'link local' => ['169.254.169.254'],
            'cgnat' => ['100.64.0.1'],
            'documentation' => ['203.0.113.7'],
            'multicast' => ['224.0.0.1'],
            'ipv6 loopback' => ['::1'],
            'ipv6 unique local' => ['fc00::1'],
            'ipv6 link local' => ['fe80::1'],
            'ipv4 mapped private' => ['::ffff:10.0.0.5'],
        ];
    }

    /**
     * @dataProvider privateAddressProvider
     */
    public function test_a_host_resolving_to_a_non_public_address_is_rejected(string $address): void
    {
        $log = new RequestLog();
        $result = self::client([self::accountResponse()], $log, [$address])
            ->verifyCredentials('mastodon.social', self::TOKEN);

        self::assertSame(MastodonClient::ERROR_INVALID_INSTANCE, $result['error'], $address);
        self::assertSame([], $log->requests, $address);
    }

    public function test_one_private_answer_rejects_a_mixed_resolution(): void
    {
        $log = new RequestLog();
        $result = self::client([self::accountResponse()], $log, ['93.184.216.34', '192.168.0.2'])
            ->verifyCredentials('mastodon.social', self::TOKEN);

        self::assertSame(MastodonClient::ERROR_INVALID_INSTANCE, $result['error']);
        self::assertSame([], $log->requests);
    }

    public static function acceptedInstanceProvider(): array
    {
        return [
            'bare host' => ['mastodon.social', 'mastodon.social'],
            'scheme and trailing slash' => ['https://Mastodon.Social/', 'mastodon.social'],
            'mixcase bare host' => ['Mastodon.Social', 'mastodon.social'],
            'trailing dot' => ['https://mastodon.social.', 'mastodon.social'],
            'subdomain' => ['https://social.othersite.tld', 'social.othersite.tld'],
        ];
    }

    /**
     * @dataProvider acceptedInstanceProvider
     */
    public function test_a_public_https_host_is_accepted_and_normalised(string $instance, string $host): void
    {
        self::assertSame(['host' => $host, 'error' => null], MastodonClient::normalizeInstance($instance));
    }
}

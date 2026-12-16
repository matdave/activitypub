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
 * The write half of the Mastodon client: post, edit and delete use the same
 * house transport and classify every outcome without throwing. The token and
 * the Authorization header never reach the log.
 */
final class MastodonStatusClientTest extends TestCase
{
    private const TOKEN = 'super-secret-token';

    private static function client(array $responses, ?RequestLog $log = null): MastodonClient
    {
        return new MastodonClient(
            new FakeModx(),
            Http::client($responses, $log),
            static fn (string $host): array => ['93.184.216.34']
        );
    }

    private static function statusResponse(): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'id' => '9001',
            'url' => 'https://mastodon.social/@alice/9001',
            'content' => '<p>Hello</p>',
        ]));
    }

    public function test_a_post_sends_the_form_and_returns_the_remote_id_and_url(): void
    {
        $log = new RequestLog();
        $result = self::client([self::statusResponse()], $log)->postStatus('mastodon.social', self::TOKEN, [
            'status' => 'Hello',
            'visibility' => 'unlisted',
        ]);

        self::assertTrue($result['ok']);
        self::assertSame('9001', $result['id']);
        self::assertSame('https://mastodon.social/@alice/9001', $result['url']);
        self::assertSame(200, $result['status']);

        self::assertCount(1, $log->requests);
        $request = $log->requests[0];
        self::assertSame('POST', $request->getMethod());
        self::assertSame('https://mastodon.social/api/v1/statuses', (string)$request->getUri());
        self::assertSame('Bearer ' . self::TOKEN, $request->getHeaderLine('Authorization'));
        self::assertSame('application/x-www-form-urlencoded', $request->getHeaderLine('Content-Type'));
        parse_str((string)$request->getBody(), $form);
        self::assertSame('Hello', $form['status']);
        self::assertSame('unlisted', $form['visibility']);

        $options = $log->options[0];
        self::assertSame(10.0, $options['timeout']);
        self::assertSame(3.0, $options['connect_timeout']);
        self::assertFalse($options['allow_redirects']);
        self::assertFalse($options['http_errors']);
    }

    public function test_an_edit_puts_the_payload_to_the_status_endpoint(): void
    {
        $log = new RequestLog();
        $result = self::client([self::statusResponse()], $log)->editStatus(
            'mastodon.social',
            self::TOKEN,
            '9001',
            ['status' => 'Edited']
        );

        self::assertTrue($result['ok']);
        $request = $log->requests[0];
        self::assertSame('PUT', $request->getMethod());
        self::assertSame('https://mastodon.social/api/v1/statuses/9001', (string)$request->getUri());
        parse_str((string)$request->getBody(), $form);
        self::assertSame(['status' => 'Edited'], $form);
    }

    public function test_a_delete_calls_the_status_endpoint(): void
    {
        $log = new RequestLog();
        $result = self::client([new Response(200, [], json_encode(['id' => '9001']))], $log)
            ->deleteStatus('mastodon.social', self::TOKEN, '9001');

        self::assertTrue($result['ok']);
        self::assertSame(200, $result['status']);
        self::assertSame('DELETE', $log->requests[0]->getMethod());
        self::assertSame('https://mastodon.social/api/v1/statuses/9001', (string)$log->requests[0]->getUri());
    }

    public static function failureProvider(): array
    {
        return [
            'unauthorized' => [401, MastodonClient::ERROR_UNAUTHORIZED],
            'forbidden' => [403, MastodonClient::ERROR_UNAUTHORIZED],
            'gone' => [404, MastodonClient::ERROR_GONE],
            'rejected' => [422, MastodonClient::ERROR_REJECTED],
            'server error' => [503, MastodonClient::ERROR_SERVER_ERROR],
            'unexpected' => [418, MastodonClient::ERROR_INVALID_RESPONSE],
        ];
    }

    /**
     * @dataProvider failureProvider
     */
    public function test_every_http_failure_is_classified(int $status, string $error): void
    {
        $result = self::client([new Response($status)])->postStatus('mastodon.social', self::TOKEN, ['status' => 'Hello']);

        self::assertFalse($result['ok']);
        self::assertSame($error, $result['error']);
        self::assertSame($status, $result['status']);
    }

    public function test_a_429_surfaces_retry_after(): void
    {
        $result = self::client([new Response(429, ['Retry-After' => '90'])])
            ->editStatus('mastodon.social', self::TOKEN, '9001', ['status' => 'x']);

        self::assertSame(MastodonClient::ERROR_RATE_LIMITED, $result['error']);
        self::assertSame(90, $result['retry_after']);
    }

    public function test_a_transport_failure_is_unreachable_and_never_thrown(): void
    {
        $exception = new ConnectException('timed out', new PsrRequest('POST', 'https://mastodon.social'));

        $result = self::client([$exception])->postStatus('mastodon.social', self::TOKEN, ['status' => 'Hello']);

        self::assertFalse($result['ok']);
        self::assertSame(MastodonClient::ERROR_UNREACHABLE, $result['error']);
    }

    public function test_a_malformed_success_document_is_invalid_response(): void
    {
        $result = self::client([new Response(200, [], 'not json')])
            ->postStatus('mastodon.social', self::TOKEN, ['status' => 'Hello']);

        self::assertSame(MastodonClient::ERROR_INVALID_RESPONSE, $result['error']);
    }

    public function test_an_empty_token_makes_no_request(): void
    {
        $log = new RequestLog();
        $result = self::client([self::statusResponse()], $log)->postStatus('mastodon.social', '  ', ['status' => 'x']);

        self::assertSame(MastodonClient::ERROR_UNAUTHORIZED, $result['error']);
        self::assertSame([], $log->requests);
    }

    public function test_an_invalid_instance_makes_no_request(): void
    {
        $log = new RequestLog();
        $result = self::client([self::statusResponse()], $log)
            ->postStatus('http://mastodon.social', self::TOKEN, ['status' => 'x']);

        self::assertSame(MastodonClient::ERROR_INVALID_INSTANCE, $result['error']);
        self::assertSame([], $log->requests);
    }

    public function test_the_token_is_never_logged_on_a_failure(): void
    {
        $modx = new FakeModx();
        $exception = new ConnectException(
            'failed POST https://mastodon.social/api/v1/statuses',
            new PsrRequest('POST', 'https://mastodon.social/api/v1/statuses')
        );
        $client = new MastodonClient($modx, Http::client([$exception]), static fn (): array => ['93.184.216.34']);

        $client->postStatus('mastodon.social', self::TOKEN, ['status' => 'Hello']);

        $log = implode("\n", $modx->messages());
        self::assertNotSame('', $log);
        self::assertStringNotContainsString(self::TOKEN, $log);
        self::assertStringNotContainsString('Bearer', $log);
        self::assertStringNotContainsString('Authorization', $log);
    }
}

<?php

namespace MatDave\ActivityPub\Tests\Unit\Api;

use GuzzleHttp\Psr7\ServerRequest;
use MatDave\ActivityPub\Api\Exceptions\RestfulException;
use MatDave\ActivityPub\Api\Middleware\ErrorHandler;
use MatDave\ActivityPub\Api\Renderers\HttpExceptionRenderer;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Slim\CallableResolver;
use Slim\Psr7\Factory\ResponseFactory;

/**
 * The error middleware must never replace an error with a renderer crash:
 * restful responses keep their shape, generic Throwables answer a generic
 * 500 without leaking the message, and the log keeps the real class,
 * message and stack trace.
 */
final class ErrorHandlingTest extends TestCase
{
    private const URL = 'https://social.mysite.tld/activitypub/users/alice/posts/7';

    /** @return array{0: ErrorHandler, 1: AbstractLogger} */
    private static function handler(): array
    {
        $logger = new class extends AbstractLogger {
            public array $messages = [];

            public function log($level, $message, array $context = []): void
            {
                $this->messages[] = (string)$message;
            }
        };
        $handler = new ErrorHandler(new CallableResolver(), new ResponseFactory(), $logger, []);
        return [$handler, $logger];
    }

    private static function request(): ServerRequest
    {
        return new ServerRequest('GET', self::URL);
    }

    public function test_restful_exception_responses_keep_their_shape(): void
    {
        $factories = [
            400 => RestfulException::badRequest(),
            401 => RestfulException::unauthorized(),
            403 => RestfulException::forbidden(),
            404 => RestfulException::notFound(),
        ];

        foreach ($factories as $status => $exception) {
            [$handler] = self::handler();
            $response = $handler(self::request(), $exception, false, false, false);

            self::assertSame($status, $response->getStatusCode());
            self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
            self::assertSame($exception->getBody(), json_decode((string)$response->getBody(), true));
        }
    }

    public function test_a_generic_error_answers_a_generic_500_and_logs_the_real_error(): void
    {
        [$handler, $logger] = self::handler();
        $error = new \Error('secret details from the post view');

        $response = $handler(self::request(), $error, false, true, true);
        $raw = (string)$response->getBody();
        $body = json_decode($raw, true);

        self::assertSame(500, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame(500, $body['status'] ?? null);
        self::assertSame('Internal Server Error', $body['title'] ?? null);
        self::assertStringNotContainsString('secret details from the post view', $raw);
        self::assertArrayNotHasKey('exception', $body);

        self::assertCount(1, $logger->messages);
        $log = $logger->messages[0];
        self::assertStringContainsString('Type: Error', $log);
        self::assertStringContainsString('Message: secret details from the post view', $log);
        self::assertStringContainsString('Previous Error:', $log);
        self::assertStringContainsString('Trace:', $log);
        self::assertStringContainsString('ErrorHandlingTest.php', $log);
        self::assertStringNotContainsString('TypeError', $log);
    }

    public function test_a_restful_exception_with_a_previous_error_logs_every_fragment(): void
    {
        [$handler, $logger] = self::handler();
        $error = new \Error('the real failure');
        $exception = RestfulException::internalServerError([], [], $error);

        $handler(self::request(), $exception, false, true, true);

        $log = $logger->messages[0] ?? '';
        self::assertStringContainsString('Type: MatDave\\ActivityPub\\Api\\Exceptions\\RestfulException', $log);
        self::assertStringContainsString('Previous Error:', $log);
        self::assertStringContainsString('Type: Error', $log);
        self::assertStringContainsString('Message: the real failure', $log);
        self::assertStringContainsString('Trace:', $log);
    }

    public function test_the_renderer_handles_a_generic_error_without_leaking_or_throwing(): void
    {
        $renderer = new HttpExceptionRenderer();
        $rendered = $renderer(new \Error('private detail'), false);
        $decoded = json_decode($rendered, true);

        self::assertSame(RestfulException::internalServerError()->getBody(), $decoded);
        self::assertStringNotContainsString('private detail', $rendered);
        self::assertStringNotContainsString('private detail', $renderer(new \Error('private detail'), true));
    }

    public function test_the_renderer_formats_a_previous_throwable_beyond_restful_exceptions(): void
    {
        $renderer = new HttpExceptionRenderer();
        $exception = RestfulException::notFound([], [], new \Error('previous boom'));

        $rendered = $renderer($exception, true);

        self::assertStringContainsString('Type: MatDave\\ActivityPub\\Api\\Exceptions\\RestfulException', $rendered);
        self::assertStringContainsString('Previous Error:', $rendered);
        self::assertStringContainsString('Type: Error', $rendered);
        self::assertStringContainsString('Message: previous boom', $rendered);
    }
}

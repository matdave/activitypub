<?php

namespace MatDave\ActivityPub\Tests\Support;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;

/**
 * The recorded HTTP client of the suite: a MockHandler queue wrapped in a
 * stack that records every request and its resolved options. A test queues
 * the remote actor documents a delivery or an inbox POST will fetch, then
 * reads what went out from its RequestLog.
 *
 * $withMiddleware turns on Guzzle's real handler middlewares (http_errors,
 * redirects, ...), which the default bare stack omits; delivery tests use it
 * to prove that options such as http_errors => false are honoured.
 */
final class Http
{
    public static function client(array $responses, ?RequestLog $log = null, bool $withMiddleware = false): Client
    {
        $handler = new MockHandler($responses);
        $stack = $withMiddleware ? HandlerStack::create($handler) : new HandlerStack($handler);
        if ($log !== null) {
            $stack->push(function ($next) use ($log) {
                return function ($request, $options) use ($next, $log) {
                    $log->requests[] = $request;
                    $log->options[] = $options;
                    return $next($request, $options);
                };
            });
        }
        return new Client(['handler' => $stack, 'timeout' => 10]);
    }

    /** A 200 activity+json response carrying an encoded document. */
    public static function jsonResponse(array $doc): Response
    {
        return new Response(200, ['Content-Type' => 'application/activity+json'], json_encode($doc));
    }
}

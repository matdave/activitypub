<?php

namespace MatDave\ActivityPub\Tests\Support;

use GuzzleHttp\Psr7\ServerRequest;
use MatDave\ActivityPub\Utils\Signatures\MessageSigner;
use MatDave\ActivityPub\Utils\Signatures\MessageVerifier;
use Psr\Http\Message\RequestInterface;

/**
 * The signed-request builders of the suite: a delivered inbox POST exactly as
 * a remote server puts it on the wire, and the verify round-trip over the
 * real MessageVerifier.
 */
final class Signature
{
    /** A signed ServerRequest as a remote server would deliver it to our inbox. */
    public static function inboxRequest(
        string $url,
        array $activity,
        string $keyId,
        string $privatePem,
        ?string $alias = null,
    ): ServerRequest {
        $request = new ServerRequest('POST', $url, ['Content-Type' => 'application/activity+json'], json_encode($activity));
        $request = $request->withParsedBody($activity);
        if ($alias !== null) {
            $request = $request->withAttribute('alias', $alias);
        }
        return (new MessageSigner())->sign($request, $keyId, $privatePem);
    }

    /** A signed body-less GET as a remote server would fetch a protected document. */
    public static function getRequest(
        string $url,
        string $keyId,
        string $privatePem,
        string $accept = 'application/activity+json',
    ): ServerRequest {
        $request = new ServerRequest('GET', $url, ['Accept' => $accept]);
        return (new MessageSigner())->sign($request, $keyId, $privatePem);
    }

    /** The verify round-trip: does the local key accept what was signed? */
    public static function verifies(RequestInterface $request, string $publicPem): bool
    {
        return (new MessageVerifier())->verify($request, $publicPem);
    }
}

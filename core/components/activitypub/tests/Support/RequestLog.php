<?php

namespace MatDave\ActivityPub\Tests\Support;

use Psr\Http\Message\RequestInterface;

/**
 * Every request the recorded client stack saw, in order, with the method
 * filters and the keyId reader the signature assertions use.
 */
final class RequestLog
{
    /** @var RequestInterface[] */
    public array $requests = [];

    /** @var array[] request options, index-aligned with $requests */
    public array $options = [];

    /** @return RequestInterface[] */
    public function all(): array
    {
        return $this->requests;
    }

    /** The resolved Guzzle options of one recorded request (timeouts, redirects, ...). */
    public function optionsAt(int $index): array
    {
        return $this->options[$index] ?? [];
    }

    /** @return RequestInterface[] the POSTs in order (the deliveries) */
    public function posts(): array
    {
        return array_values(array_filter($this->requests, fn($r) => $r->getMethod() === 'POST'));
    }

    /** @return RequestInterface[] the GETs in order (the remote fetches) */
    public function gets(): array
    {
        return array_values(array_filter($this->requests, fn($r) => $r->getMethod() === 'GET'));
    }

    /** The keyId a recorded request's HTTP signature is made with. */
    public function keyIdOf(RequestInterface $request): string
    {
        preg_match('/keyId="([^"]+)"/', $request->getHeaderLine('signature'), $m);
        return $m[1] ?? '';
    }
}

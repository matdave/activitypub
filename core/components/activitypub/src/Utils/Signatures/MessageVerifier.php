<?php

namespace MatDave\ActivityPub\Utils\Signatures;

use DateTimeImmutable;
use MODX\Revolution\modX;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;
use xPDO\xPDO;

/**
 * Verify HTTP requests.
 *
 * Based on https://github.com/aaronpk/Nautilus/blob/main/app/ActivityPub/HTTPSignature.php
 * from https://github.com/aaronpk/Nautilus licensed under Apache 2.0
 */

class MessageVerifier
{
    use SignatureKit;

    /**
     * Seconds until an incoming request is considered "expired." Currently 1 day.
     */
    public const SECONDS_UNTIL_REQUEST_EXPIRED = 60 * 60 * 24;

    /** Seconds a fetched public key document stays in the MODX cache */
    public const KEY_CACHE_TTL = 3600;

    /** Seconds a failed key fetch is remembered (negative cache) */
    public const KEY_MISS_TTL = 300;

    /** A key document larger than this is rejected without parsing (1 MB) */
    public const KEY_DOCUMENT_MAX_BYTES = 1048576;

    /** Global cap of outbound key fetches per minute, shared by both paths */
    public const KEY_FETCH_LIMIT_PER_MINUTE = 120;

    /** Per-request key fetch timeout in seconds */
    private const FETCH_TIMEOUT = 3.0;

    /** Per-request key fetch connect timeout in seconds */
    private const FETCH_CONNECT_TIMEOUT = 3.0;

    /** Lifetime of one minute's fetch counter, seconds */
    private const FETCH_WINDOW_TTL = 90;

    private ?modX $modx;

    /** Did the last fetchKey() call stop at the global rate cap? */
    private bool $rateLimited = false;

    public function __construct(?modX $modx = null)
    {
        $this->modx = $modx;
    }

    /**
     * Verify the request date, digest, and signature.
     *
     * @param RequestInterface $request Request that has a signature.
     * @param string           $keyPem  Public key to use to verify the request.
     * @return boolean
     */
    public function verify(RequestInterface $request, string $keyPem): bool {
        if ($request->hasHeader('date')) {
            try {
                $headerDate = new DateTimeImmutable($request->getHeaderLine('date'));
            } catch (\Throwable $e) {
                // the unparseable date must still fail exactly as before
                $this->modx?->log(modX::LOG_LEVEL_WARN, 'ActivityPub: date check failed: Date header "' . $request->getHeaderLine('date') . '" is unparseable (' . $e->getMessage() . ').');
                throw $e;
            }
            if (time() - $headerDate->getTimestamp() > self::SECONDS_UNTIL_REQUEST_EXPIRED) {
                $this->modx?->log(modX::LOG_LEVEL_WARN, 'ActivityPub: date check failed: Date header "' . $request->getHeaderLine('date') . '" is ' . (time() - $headerDate->getTimestamp()) . ' seconds older than now, tolerance is ' . self::SECONDS_UNTIL_REQUEST_EXPIRED . ' seconds.');
                return false;
            }
        }

        return $this->verifyDigest($request) && $this->verifySignature($request, $keyPem);
    }

    /**
     * Verify that the given request is signed by the given key.
     *
     * If the request is not signed, this function will return false.
     *
     * @param RequestInterface $request Request that has a signature.
     * @param string           $keyPem  Public key to use to verify the request.
     * @return RequestInterface
     */
    public function verifySignature(RequestInterface $request, string $keyPem): bool {
        if (!$request->hasHeader('signature')) {
            // This function answers the question "Is this request signed by this key?"
            // If the request is not signed, then the answer is "no".
            $this->modx?->log(modX::LOG_LEVEL_WARN, 'ActivityPub: signature check failed: the request carries no Signature header, so there is no signature to verify.');
            return false;
        }

        $parts = $this->getSignatureHeaderParts($request->getHeaderLine('signature'));
        $signingString = $this->generateSignatureSource($request, explode(' ', $parts['headers']));

        $result = openssl_verify($signingString, base64_decode($parts['signature']), $keyPem, OPENSSL_ALGO_SHA256);
        if ($result !== 1) {
            $opensslErrors = [];
            while (($opensslError = openssl_error_string()) !== false) {
                $opensslErrors[] = $opensslError;
            }
            $this->modx?->log(modX::LOG_LEVEL_WARN, 'ActivityPub: signature check failed: openssl_verify returned ' . $result . ' (0 = the signature does not verify against the public key, -1 = openssl error)' . ($opensslErrors === [] ? '' : ', openssl reported: ' . implode('; ', $opensslErrors)) . ' for the signing string ' . json_encode($signingString, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . ' rebuilt from the signed headers "' . ($parts['headers'] ?? '') . '".');
        }
        return 1 === $result;
    }

    /**
     * Get the keyId used to sign this request.
     *
     * @param RequestInterface $request Signed request.
     * @return string
     */
    public function getKeyId(RequestInterface $request): string {
        return $this->getSignatureHeaderParts($request->getHeaderLine('signature'))['keyId'] ?? '';
    }

    /**
     * The header names the Signature header claims to cover, lowercased.
     *
     * @param RequestInterface $request Signed request.
     * @return string[]
     */
    public function signedHeaders(RequestInterface $request): array {
        $parts = $this->getSignatureHeaderParts($request->getHeaderLine('signature'));
        $headers = (string)($parts['headers'] ?? '');
        return array_values(array_filter(array_map('strtolower', explode(' ', $headers))));
    }

    /**
     * Verify that the Digest header matches the hash of the request body.
     *
     * - Lack of both a digest and body will return TRUE.
     * - Lack of either a digest or body (but not both) will return FALSE.
     *
     * @param RequestInterface $request Request to verify.
     * @return boolean
     */
    public function verifyDigest(RequestInterface $request): bool {
        if ($request->getBody()->getSize() === 0 && !$request->hasHeader('digest')) {
            return true;
        }
        $headerLine = $request->getHeaderLine('digest');

        $equalPosition = strpos($headerLine, '=');
        if ($equalPosition === false) {
            // No '=' means this isn't even base64 encoded much less contains the sha-256 opener. Bail out!
            $this->modx?->log(modX::LOG_LEVEL_WARN, 'ActivityPub: digest check failed: Digest header "' . $headerLine . '" carries no sha-256 value, while the request body hashes to sha-256=' . $this->bodyDigest($request) . '.');
            return false;
        }

        $expected = substr($headerLine, $equalPosition + 1);
        $actual = base64_encode(hash('sha256', $request->getBody()->__toString(), true));
        if ($request->getBody()->isSeekable()) {
            $request->getBody()->rewind();
        }

        if ($expected !== $actual) {
            $this->modx?->log(modX::LOG_LEVEL_WARN, 'ActivityPub: digest check failed: Digest header "' . $headerLine . '" does not match the request body, which hashes to sha-256=' . $actual . '.');
        }
        return $expected === $actual;
    }

    /**
     * The base64 sha-256 of the request body for a log message, reading the
     * stream without consuming it: rewound before and after.
     *
     * @param RequestInterface $request Request to hash.
     * @return string
     */
    private function bodyDigest(RequestInterface $request): string
    {
        $body = $request->getBody();
        if ($body->isSeekable()) {
            $body->rewind();
        }
        $digest = base64_encode(hash('sha256', $body->getContents(), true));
        if ($body->isSeekable()) {
            $body->rewind();
        }
        return $digest;
    }



    /** Did the last fetchKey() call stop at the global rate cap? */
    public function rateLimited(): bool
    {
        return $this->rateLimited;
    }

    /**
     * Fetch the document that publishes $keyId once and return the public key
     * PEM together with the actor that owns the key, so callers can check
     * keyId-to-actor ownership without a second fetch. Fetches are cached by
     * keyId (fragment stripped) under the activitypub cache provider. The GET
     * is signed with the local credentials of $signer, as secure-mode remotes
     * refuse unsigned fetches; without usable credentials it goes out
     * unsigned, as before.
     *
     * The fetch itself is bounded: 3 s timeout/connect timeout, no redirects,
     * and a 1 MB body cap checked before parsing. A failure is negative-cached
     * for KEY_MISS_TTL, and a global per-minute cap stops a junk-keyId flood
     * from turning this into an outbound request amplifier.
     *
     * @param array{keyId: string, privateKey: string}|null $signer
     * The owner is null unless the key document names one on its own
     * origin (scheme, host and port), so callers can trust a non-null owner.
     *
     * @return array{pem: string, owner: ?string}|null
     */
    public function fetchKey(RequestFactoryInterface $requestFactory, ClientInterface $client, string $keyId, ?array $signer = null): ?array
    {
        $this->rateLimited = false;
        $url = explode("#", $keyId)[0] ?? null;
        if (empty($url) || empty($keyId)) {
            $this->modx?->log(modX::LOG_LEVEL_WARN, 'ActivityPub: unable to fetch remote public key for a malformed keyId: ' . $keyId . '.');
            return null;
        }
        $cacheKey = 'keys/' . md5($keyId);
        $cached = $this->cacheGet($cacheKey);
        if (is_array($cached) && is_string($cached['pem'] ?? null)) {
            return $cached;
        }
        if ($this->cacheGet($this->missKey($keyId)) !== null) {
            return null;
        }
        if (!$this->takeFetchSlot()) {
            $this->rateLimited = true;
            $this->modx?->log(modX::LOG_LEVEL_WARN, 'ActivityPub: key fetch rate cap of ' . self::KEY_FETCH_LIMIT_PER_MINUTE . ' per minute reached, not fetching ' . $url . '.');
            return null;
        }
        $request = $requestFactory->createRequest('GET', $url)
            ->withHeader('Accept', 'application/activity+json');
        $request = $this->signRequest($request, $signer);
        try {
            $response = $this->sendFetch($client, $request);
            if ($response->getStatusCode() !== 200) {
                $this->modx?->log(modX::LOG_LEVEL_WARN, 'ActivityPub: unable to fetch remote public key from ' . $url . ': HTTP status ' . $response->getStatusCode() . '.');
                $this->rememberMiss($keyId);
                return null;
            }
            $actor = $this->readDocument($response->getBody(), $url);
            if ($actor === null) {
                $this->rememberMiss($keyId);
                return null;
            }
            $actor = json_decode($actor, true);
        } catch (\Throwable $e) {
            $this->modx?->log(modX::LOG_LEVEL_WARN, 'ActivityPub: unable to fetch remote public key from ' . $url . ': ' . $e->getMessage());
            $this->rememberMiss($keyId);
            return null;
        }
        if (!is_array($actor) || !isset($actor['publicKey'])) {
            $this->modx?->log(modX::LOG_LEVEL_WARN, 'ActivityPub: unable to fetch remote public key from ' . $url . ': the response is not a usable actor document with a publicKey.');
            $this->rememberMiss($keyId);
            return null;
        }
        $keys = [];
        if (is_array($actor['publicKey'])) {
            // a single key document or a list of them; either way, match by key id
            $keys = isset($actor['publicKey']['id']) ? [$actor['publicKey']] : $actor['publicKey'];
        }
        $pem = null;
        $owner = null;
        foreach ($keys as $key) {
            if (is_array($key) && ($key['id'] ?? null) === $keyId) {
                $pem = $key['publicKeyPem'] ?? null;
                $owner = $key['owner'] ?? null;
                break;
            }
        }
        if (!is_string($pem) || $pem === '') {
            $this->modx?->log(modX::LOG_LEVEL_WARN, 'ActivityPub: unable to fetch remote public key from ' . $url . ': the document lists no key with id ' . $keyId . '.');
            $this->rememberMiss($keyId);
            return null;
        }
        if (!is_string($owner) || $owner === '') {
            // key documents without an owner claim the actor document's id
            $owner = is_string($actor['id'] ?? null) ? $actor['id'] : null;
        }
        // the document at $url says who owns the key, but whoever serves $url
        // chooses that answer: a key served by another origin cannot vouch
        // for an actor (evil.example claiming mastodon.social/users/victim)
        if (is_string($owner) && !self::sameOrigin($url, $owner)) {
            $this->modx?->log(modX::LOG_LEVEL_WARN, 'ActivityPub: the key ' . $keyId . ' claims the owner ' . $owner . ' on another origin; no owner is accepted for it.');
            $owner = null;
        }
        $key = ['pem' => $pem, 'owner' => $owner];
        $this->cacheSet($cacheKey, $key);
        return $key;
    }

    /**
     * @param array{keyId: string, privateKey: string}|null $signer
     * @return string|null the public key PEM of the requested keyId, if resolvable
     */
    public function getPublicKeyPem(RequestFactoryInterface $requestFactory, ClientInterface $client, string $keyId, ?array $signer = null)
    {
        return $this->fetchKey($requestFactory, $client, $keyId, $signer)['pem'] ?? null;
    }

    /**
     * Sign an outgoing fetch with a local actor's key — the same signature
     * the POST delivery carries. A malformed credential array or a signing
     * failure is warned once and the fetch goes out unsigned, as before.
     *
     * @param array{keyId: string, privateKey: string}|null $signer
     */
    private function signRequest(RequestInterface $request, ?array $signer): RequestInterface
    {
        if ($signer === null) {
            return $request;
        }
        $keyId = is_string($signer['keyId'] ?? null) ? $signer['keyId'] : null;
        $privateKey = is_string($signer['privateKey'] ?? null) ? $signer['privateKey'] : null;
        if ($keyId === null || $keyId === '' || $privateKey === null || $privateKey === '') {
            $this->modx?->log(modX::LOG_LEVEL_WARN, 'ActivityPub: no usable local key to sign the fetch of ' . $request->getUri() . ', continuing unsigned.');
            return $request;
        }
        try {
            return (new MessageSigner())->sign($request, $keyId, $privateKey);
        } catch (\Throwable $e) {
            $this->modx?->log(modX::LOG_LEVEL_WARN, 'ActivityPub: unable to sign the fetch of ' . $request->getUri() . ', continuing unsigned: ' . $e->getMessage());
            return $request;
        }
    }

    /** One bounded GET with the fixed fetch policy; options need the Guzzle send(). */
    private function sendFetch(ClientInterface $client, RequestInterface $request): ResponseInterface
    {
        $options = [
            'timeout' => self::FETCH_TIMEOUT,
            'connect_timeout' => min(self::FETCH_CONNECT_TIMEOUT, self::FETCH_TIMEOUT),
            'allow_redirects' => false,
            'http_errors' => false,
        ];
        if ($client instanceof \GuzzleHttp\ClientInterface) {
            return $client->send($request, $options);
        }
        // a bare PSR-18 client has no per-request options
        return $client->sendRequest($request);
    }

    /**
     * The response body up to the cap, or null when it is larger. Reading one
     * byte past the cap is enough to reject it without parsing the rest.
     */
    private function readDocument(StreamInterface $body, string $url): ?string
    {
        $size = $body->getSize();
        if ($size !== null && $size > self::KEY_DOCUMENT_MAX_BYTES) {
            $this->logOversized($url, $size);
            return null;
        }
        $document = '';
        while (!$body->eof() && strlen($document) <= self::KEY_DOCUMENT_MAX_BYTES) {
            $chunk = $body->read(self::KEY_DOCUMENT_MAX_BYTES + 1 - strlen($document));
            if ($chunk === '') {
                break;
            }
            $document .= $chunk;
        }
        if (strlen($document) > self::KEY_DOCUMENT_MAX_BYTES) {
            $this->logOversized($url, strlen($document));
            return null;
        }
        return $document;
    }

    private function logOversized(string $url, ?int $size): void
    {
        $this->modx?->log(modX::LOG_LEVEL_WARN, 'ActivityPub: key document at ' . $url . ' is larger than ' . self::KEY_DOCUMENT_MAX_BYTES . ' bytes (' . ($size ?? 'unknown') . '), rejecting it unparsed.');
    }

    /**
     * The global fetch cap: a fixed one-minute bucket in the MODX cache. The
     * get/set increment is best effort (a race can undercount by one), and a
     * broken cache disables the cap rather than breaking verification.
     */
    private function takeFetchSlot(): bool
    {
        $key = 'keyfetch/' . (int)floor(time() / 60);
        $count = (int)$this->cacheGet($key);
        if ($count >= self::KEY_FETCH_LIMIT_PER_MINUTE) {
            return false;
        }
        $this->cacheSet($key, $count + 1, self::FETCH_WINDOW_TTL);
        return true;
    }

    private function missKey(string $keyId): string
    {
        return 'keys/miss/' . md5($keyId);
    }

    private function rememberMiss(string $keyId): void
    {
        $this->cacheSet($this->missKey($keyId), ['miss' => true], self::KEY_MISS_TTL);
    }

    private function cacheGet(string $cacheKey): mixed
    {
        if ($this->modx?->cacheManager === null) {
            return null;
        }
        try {
            return $this->modx->cacheManager->get($cacheKey, [xPDO::OPT_CACHE_KEY => 'activitypub']);
        } catch (\Throwable) {
            // a broken cache must never break verification
            return null;
        }
    }

    private function cacheSet(string $cacheKey, mixed $value, int $ttl = self::KEY_CACHE_TTL): void
    {
        try {
            $this->modx?->cacheManager?->set($cacheKey, $value, $ttl, [xPDO::OPT_CACHE_KEY => 'activitypub']);
        } catch (\Throwable) {
            // a broken cache must never break verification
        }
    }

    /**
     * Do two URLs share scheme, host and port? A key document may claim any
     * owner; only a document served from the owner's own origin may vouch
     * for it.
     */
    public static function sameOrigin(string $a, string $b): bool
    {
        $left = parse_url(explode('#', $a)[0]);
        $right = parse_url(explode('#', $b)[0]);
        if (!is_array($left) || !is_array($right) || empty($left['host']) || empty($right['host'])) {
            return false;
        }
        $port = static fn (array $u): int => (int)($u['port'] ?? (strtolower((string)($u['scheme'] ?? '')) === 'https' ? 443 : 80));

        return strtolower((string)($left['scheme'] ?? '')) === strtolower((string)($right['scheme'] ?? ''))
            && strtolower((string)$left['host']) === strtolower((string)$right['host'])
            && $port($left) === $port($right);
    }
}

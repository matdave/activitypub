<?php

namespace MatDave\ActivityPub\Utils;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Psr7\Request;
use MODX\Revolution\modX;
use Psr\Http\Message\StreamInterface;
use Throwable;

/**
 * The tiny slice of the Mastodon API this extra needs: verify the pasted
 * access token against one instance and read back the account it belongs to.
 *
 * The client never throws. Every outcome is a classified result:
 *
 *   ['ok' => bool, 'status' => ?int, 'error' => ?string, 'account' => ?array,
 *    'retry_after' => ?int]
 *
 * `error` is one of invalid_instance, unauthorized, rate_limited,
 * unreachable, server_error or invalid_response. Requests use the same house
 * options as delivery: no redirects (a redirect must not become an SSRF
 * bypass), http_errors off, a 10 s timeout and a 3 s connect timeout, and a
 * 1 MB body cap.
 *
 * SSRF guard. The host is taken from the user's input, so it must be a public
 * HTTPS hostname:
 *
 * - rejected: a non-HTTPS scheme, a path/query/fragment, userinfo, an
 *   explicit port, an IP literal (v4 or v6), localhost and *.localhost, a
 *   single-label host (intranet names), reserved names (example.com/org/net,
 *   *.local, *.test, *.invalid, *.internal), and any host that resolves to a
 *   private, loopback, link-local, CGNAT, documentation, multicast or
 *   otherwise reserved address;
 * - not defended: DNS rebinding between the check and the connection, and a
 *   compromised DNS resolver. There is no OAuth revocation callback either.
 */
final class MastodonClient
{
    public const MAX_BODY_BYTES = 1048576;

    public const ERROR_INVALID_INSTANCE = 'invalid_instance';
    public const ERROR_UNAUTHORIZED = 'unauthorized';
    public const ERROR_RATE_LIMITED = 'rate_limited';
    public const ERROR_UNREACHABLE = 'unreachable';
    public const ERROR_SERVER_ERROR = 'server_error';
    public const ERROR_INVALID_RESPONSE = 'invalid_response';
    /** The remote status (or endpoint) no longer exists; a delete is already done */
    public const ERROR_GONE = 'gone';
    /** The instance refused the status itself (422); retrying cannot help */
    public const ERROR_REJECTED = 'rejected';

    private const TIMEOUT = 10.0;
    private const CONNECT_TIMEOUT = 3.0;

    /** Reserved second-level names that never host a real instance */
    private const RESERVED_HOSTS = ['example.com', 'example.org', 'example.net'];

    /** Reserved suffixes; a self-hosted instance never lives there */
    private const RESERVED_SUFFIXES = ['.local', '.test', '.invalid', '.internal', '.localhost', '.example'];

    /** CIDR blocks that are not public destinations */
    private const BLOCKED_CIDRS = [
        '0.0.0.0/8',
        '10.0.0.0/8',
        '100.64.0.0/10',
        '127.0.0.0/8',
        '169.254.0.0/16',
        '172.16.0.0/12',
        '192.0.0.0/24',
        '192.0.2.0/24',
        '192.168.0.0/16',
        '198.18.0.0/15',
        '198.51.100.0/24',
        '203.0.113.0/24',
        '224.0.0.0/4',
        '240.0.0.0/4',
        '::/127',
        '::ffff:0:0/96',
        'fc00::/7',
        'fe80::/10',
        'ff00::/8',
        '2001:db8::/32',
    ];

    private ?modX $modx;

    private ?ClientInterface $client;

    /** @var callable(string): string[] */
    private $resolver;

    /**
     * @param callable(string): string[]|null $resolver DNS seam for the tests;
     *        the default resolves A and AAAA records.
     */
    public function __construct(?modX $modx = null, ?ClientInterface $client = null, ?callable $resolver = null)
    {
        $this->modx = $modx;
        $this->client = $client;
        $this->resolver = $resolver ?? static fn (string $host): array => self::resolveHost($host);
    }

    /**
     * Normalise the user's instance input to a bare lowercase host.
     *
     * @return array{host: ?string, error: ?string}
     */
    public static function normalizeInstance(string $instance): array
    {
        $value = trim($instance);
        if ($value === '') {
            return ['host' => null, 'error' => self::ERROR_INVALID_INSTANCE];
        }

        if (str_contains($value, '://')) {
            $parts = parse_url($value);
            if (!is_array($parts)) {
                return ['host' => null, 'error' => self::ERROR_INVALID_INSTANCE];
            }
            $scheme = strtolower((string)($parts['scheme'] ?? ''));
            if ($scheme !== 'https') {
                return ['host' => null, 'error' => self::ERROR_INVALID_INSTANCE];
            }
            if (isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])) {
                return ['host' => null, 'error' => self::ERROR_INVALID_INSTANCE];
            }
            $path = (string)($parts['path'] ?? '');
            if ($path !== '' && $path !== '/') {
                return ['host' => null, 'error' => self::ERROR_INVALID_INSTANCE];
            }
            if (isset($parts['query']) || isset($parts['fragment'])) {
                return ['host' => null, 'error' => self::ERROR_INVALID_INSTANCE];
            }
            $host = (string)($parts['host'] ?? '');
        } else {
            // a bare host must not smuggle a path, a query or credentials
            if (preg_match('~[/?#@\s]~', $value)) {
                return ['host' => null, 'error' => self::ERROR_INVALID_INSTANCE];
            }
            $host = $value;
        }

        $host = strtolower(rtrim($host, '.'));
        if ($host === '' || $host === 'localhost' || str_ends_with($host, '.localhost')) {
            return ['host' => null, 'error' => self::ERROR_INVALID_INSTANCE];
        }
        // an IP literal, including a bracketed IPv6 one
        $bare = trim($host, '[]');
        if (filter_var($bare, FILTER_VALIDATE_IP) !== false) {
            return ['host' => null, 'error' => self::ERROR_INVALID_INSTANCE];
        }
        // a public instance is a dotted DNS name, never a single intranet label
        if (!str_contains($host, '.') || !preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/', $host)) {
            return ['host' => null, 'error' => self::ERROR_INVALID_INSTANCE];
        }
        foreach (self::RESERVED_HOSTS as $reserved) {
            if ($host === $reserved || str_ends_with($host, '.' . $reserved)) {
                return ['host' => null, 'error' => self::ERROR_INVALID_INSTANCE];
            }
        }
        foreach (self::RESERVED_SUFFIXES as $suffix) {
            if (str_ends_with($host, $suffix)) {
                return ['host' => null, 'error' => self::ERROR_INVALID_INSTANCE];
            }
        }

        return ['host' => $host, 'error' => null];
    }

    /**
     * Verify a token against an instance and return the account summary.
     *
     * @return array{ok: bool, status: ?int, error: ?string, account: ?array, retry_after: ?int}
     */
    public function verifyCredentials(string $instance, string $token): array
    {
        $token = trim($token);
        if ($token === '') {
            return self::result(false, null, self::ERROR_UNAUTHORIZED);
        }

        $normalized = self::normalizeInstance($instance);
        $host = $normalized['host'];
        if ($host === null) {
            return self::result(false, null, self::ERROR_INVALID_INSTANCE);
        }

        $guard = $this->guardAddresses($host);
        if ($guard !== null) {
            return self::result(false, null, $guard);
        }

        $url = 'https://' . $host . '/api/v1/accounts/verify_credentials';
        $request = new Request('GET', $url, [
            'Authorization' => 'Bearer ' . $token,
            'Accept' => 'application/json',
        ]);

        try {
            $response = $this->client()->send($request, [
                'timeout' => self::TIMEOUT,
                'connect_timeout' => self::CONNECT_TIMEOUT,
                'allow_redirects' => false,
                'http_errors' => false,
            ]);
        } catch (Throwable $e) {
            // the host is safe to name; the request headers are not logged
            $this->log('verify of ' . $host . ' failed: ' . $e->getMessage());
            return self::result(false, null, self::ERROR_UNREACHABLE);
        }

        $status = $response->getStatusCode();
        if ($status === 401 || $status === 403) {
            return self::result(false, $status, self::ERROR_UNAUTHORIZED);
        }
        if ($status === 404 || $status === 422) {
            return self::result(false, $status, self::ERROR_INVALID_INSTANCE);
        }
        if ($status === 429) {
            return self::result(false, $status, self::ERROR_RATE_LIMITED, null, self::retryAfter($response->getHeaderLine('Retry-After')));
        }
        if ($status >= 500) {
            return self::result(false, $status, self::ERROR_SERVER_ERROR);
        }
        if ($status !== 200) {
            return self::result(false, $status, self::ERROR_INVALID_INSTANCE);
        }

        try {
            $body = $this->readBody($response->getBody());
        } catch (Throwable) {
            return self::result(false, $status, self::ERROR_INVALID_RESPONSE);
        }
        if ($body === null) {
            return self::result(false, $status, self::ERROR_INVALID_RESPONSE);
        }
        $account = json_decode($body, true);
        if (!is_array($account) || empty($account['id']) || empty($account['username'])) {
            return self::result(false, $status, self::ERROR_INVALID_RESPONSE);
        }

        return self::result(true, $status, null, [
            'id' => (string)$account['id'],
            'acct' => (string)($account['acct'] ?? $account['username']),
            'username' => (string)$account['username'],
            'display_name' => (string)($account['display_name'] ?? ''),
            'avatar' => (string)($account['avatar'] ?? ''),
        ]);
    }

    /**
     * Publish one status. $payload carries the form fields the instance
     * understands: status and visibility (and, later, spoiler_text or
     * sensitive). Every outcome is classified, and the never-throw contract
     * and the token handling of verifyCredentials() apply unchanged.
     *
     * @param array<string, scalar|null> $payload
     * @return array{ok: bool, status: ?int, error: ?string, id: ?string, url: ?string, retry_after: ?int}
     */
    public function postStatus(string $instance, string $token, array $payload): array
    {
        return $this->writeStatus('POST', $instance, $token, '/api/v1/statuses', $payload);
    }

    /**
     * Edit the status the queue created. Mastodon 3.5 added the endpoint; an
     * older instance answers 404, which is classified as gone.
     *
     * @param array<string, scalar|null> $payload
     * @return array{ok: bool, status: ?int, error: ?string, id: ?string, url: ?string, retry_after: ?int}
     */
    public function editStatus(string $instance, string $token, string $remoteId, array $payload): array
    {
        $remoteId = trim($remoteId);
        if ($remoteId === '') {
            return self::writeResult(false, null, self::ERROR_REJECTED);
        }

        return $this->writeStatus('PUT', $instance, $token, '/api/v1/statuses/' . rawurlencode($remoteId), $payload);
    }

    /**
     * Delete the status the queue created. A 404 means the status is already
     * gone and is reported as gone so the caller can settle the row.
     *
     * @return array{ok: bool, status: ?int, error: ?string, id: ?string, url: ?string, retry_after: ?int}
     */
    public function deleteStatus(string $instance, string $token, string $remoteId): array
    {
        $remoteId = trim($remoteId);
        if ($remoteId === '') {
            return self::writeResult(false, null, self::ERROR_REJECTED);
        }
        $transport = $this->transport('DELETE', $instance, '/api/v1/statuses/' . rawurlencode($remoteId), $token, null);
        if ($transport['response'] === null) {
            return self::writeResult(false, $transport['status'], $transport['error'], null, null, $transport['retry_after']);
        }

        $status = (int)$transport['status'];
        if ($status === 401 || $status === 403) {
            return self::writeResult(false, $status, self::ERROR_UNAUTHORIZED);
        }
        if ($status === 404) {
            return self::writeResult(false, $status, self::ERROR_GONE);
        }
        if ($status === 429) {
            return self::writeResult(false, $status, self::ERROR_RATE_LIMITED, null, null, $transport['retry_after']);
        }
        if ($status >= 500) {
            return self::writeResult(false, $status, self::ERROR_SERVER_ERROR);
        }
        if ($status < 200 || $status >= 300) {
            return self::writeResult(false, $status, self::ERROR_REJECTED);
        }

        return self::writeResult(true, $status, null);
    }

    /**
     * Read one status (GET /api/v1/statuses/:id); an empty token reads
     * anonymously. The counts
     * replies_count, favourites_count and reblogs_count, and its url.
     *
     * @return array{ok: bool, status: ?int, error: ?string, document: ?array, retry_after: ?int}
     */
    public function getStatus(string $instance, string $token, string $remoteId): array
    {
        return $this->readStatusPath($instance, $token, $remoteId, '');
    }

    /**
     * Read the thread of a status (GET /api/v1/statuses/:id/context): the
     * replies are its descendants, in thread order.
     *
     * @return array{ok: bool, status: ?int, error: ?string, document: ?array, retry_after: ?int}
     */
    public function getContext(string $instance, string $token, string $remoteId): array
    {
        return $this->readStatusPath($instance, $token, $remoteId, '/context');
    }

    /** @return array{ok: bool, status: ?int, error: ?string, document: ?array, retry_after: ?int} */
    private function readStatusPath(string $instance, string $token, string $remoteId, string $suffix): array
    {
        $remoteId = trim($remoteId);
        $token = trim($token);
        $fail = static fn(?int $status, string $error, ?int $retry = null): array
            => ['ok' => false, 'status' => $status, 'error' => $error, 'document' => null, 'retry_after' => $retry];
        if ($remoteId === '') {
            return $fail(null, self::ERROR_REJECTED);
        }
        // an empty token reads anonymously, like any visitor of the instance
        $transport = $this->transport('GET', $instance, '/api/v1/statuses/' . rawurlencode($remoteId) . $suffix, $token, null);
        if ($transport['response'] === null) {
            return $fail($transport['status'], (string)$transport['error'], $transport['retry_after']);
        }
        $status = (int)$transport['status'];
        if ($status === 401 || $status === 403) {
            return $fail($status, self::ERROR_UNAUTHORIZED);
        }
        if ($status === 404 || $status === 410) {
            return $fail($status, self::ERROR_GONE);
        }
        if ($status === 429) {
            return $fail($status, self::ERROR_RATE_LIMITED, $transport['retry_after']);
        }
        if ($status >= 500) {
            return $fail($status, self::ERROR_SERVER_ERROR);
        }
        if ($status !== 200) {
            return $fail($status, self::ERROR_INVALID_RESPONSE);
        }
        try {
            $body = $transport['response']->getBody();
            $size = $body->getSize();
            if ($size !== null && $size > self::MAX_BODY_BYTES) {
                return $fail($status, self::ERROR_INVALID_RESPONSE);
            }
            $document = $this->readBody($body);
        } catch (Throwable) {
            return $fail($status, self::ERROR_INVALID_RESPONSE);
        }
        $decoded = is_string($document) ? json_decode($document, true) : null;
        if (!is_array($decoded)) {
            return $fail($status, self::ERROR_INVALID_RESPONSE);
        }
        return ['ok' => true, 'status' => $status, 'error' => null, 'document' => $decoded, 'retry_after' => null];
    }

    /**
     * @param array<string, scalar|null> $payload
     * @return array{ok: bool, status: ?int, error: ?string, id: ?string, url: ?string, retry_after: ?int}
     */
    private function writeStatus(string $method, string $instance, string $token, string $path, array $payload): array
    {
        $token = trim($token);
        if ($token === '') {
            return self::writeResult(false, null, self::ERROR_UNAUTHORIZED);
        }
        $transport = $this->transport($method, $instance, $path, $token, $payload);
        if ($transport['response'] === null) {
            return self::writeResult(false, $transport['status'], $transport['error'], null, null, $transport['retry_after']);
        }

        $status = (int)$transport['status'];
        if ($status === 401 || $status === 403) {
            return self::writeResult(false, $status, self::ERROR_UNAUTHORIZED);
        }
        if ($status === 404) {
            return self::writeResult(false, $status, self::ERROR_GONE);
        }
        if ($status === 422) {
            return self::writeResult(false, $status, self::ERROR_REJECTED);
        }
        if ($status === 429) {
            return self::writeResult(false, $status, self::ERROR_RATE_LIMITED, null, null, $transport['retry_after']);
        }
        if ($status >= 500) {
            return self::writeResult(false, $status, self::ERROR_SERVER_ERROR);
        }
        if ($status < 200 || $status >= 300) {
            return self::writeResult(false, $status, self::ERROR_INVALID_RESPONSE);
        }

        try {
            $body = $transport['response']->getBody();
            $size = $body->getSize();
            if ($size !== null && $size > self::MAX_BODY_BYTES) {
                return self::writeResult(false, $status, self::ERROR_INVALID_RESPONSE);
            }
            $document = $this->readBody($body);
        } catch (Throwable) {
            return self::writeResult(false, $status, self::ERROR_INVALID_RESPONSE);
        }
        $decoded = is_string($document) ? json_decode($document, true) : null;
        if (!is_array($decoded) || empty($decoded['id'])) {
            return self::writeResult(false, $status, self::ERROR_INVALID_RESPONSE);
        }

        return self::writeResult(true, $status, null, (string)$decoded['id'], isset($decoded['url']) ? (string)$decoded['url'] : null);
    }

    /**
     * The one HTTP path of the client: the instance guard, the house options
     * and the bearer header. Returns the response or a classified transport
     * failure; nothing is thrown and no header is ever logged.
     *
     * @param array<string, scalar|null>|null $form
     * @return array{response: mixed, status: ?int, error: ?string, retry_after: ?int}
     */
    private function transport(string $method, string $instance, string $path, string $token, ?array $form): array
    {
        $normalized = self::normalizeInstance($instance);
        $host = $normalized['host'];
        if ($host === null) {
            return ['response' => null, 'status' => null, 'error' => self::ERROR_INVALID_INSTANCE, 'retry_after' => null];
        }
        $guard = $this->guardAddresses($host);
        if ($guard !== null) {
            return ['response' => null, 'status' => null, 'error' => $guard, 'retry_after' => null];
        }

        $headers = ['Accept' => 'application/json'];
        if ($token !== '') {
            $headers['Authorization'] = 'Bearer ' . $token;
        }
        $body = null;
        if ($form !== null) {
            $body = http_build_query($form, '', '&', PHP_QUERY_RFC3986);
            $headers['Content-Type'] = 'application/x-www-form-urlencoded';
        }
        $request = new Request($method, 'https://' . $host . $path, $headers, $body);

        try {
            $response = $this->client()->send($request, [
                'timeout' => self::TIMEOUT,
                'connect_timeout' => self::CONNECT_TIMEOUT,
                'allow_redirects' => false,
                'http_errors' => false,
            ]);
        } catch (Throwable $e) {
            $this->log($method . ' ' . $path . ' on ' . $host . ' failed: ' . $e->getMessage());
            return ['response' => null, 'status' => null, 'error' => self::ERROR_UNREACHABLE, 'retry_after' => null];
        }

        return [
            'response' => $response,
            'status' => $response->getStatusCode(),
            'error' => null,
            'retry_after' => self::retryAfter($response->getHeaderLine('Retry-After')),
        ];
    }

    /**
     * The resolver + public-address guard of the instance host. Null means
     * the host may be contacted; a string is the classified refusal.
     */
    private function guardAddresses(string $host): ?string
    {
        try {
            $addresses = ($this->resolver)($host);
        } catch (Throwable $e) {
            $this->log('resolving ' . $host . ' failed: ' . $e->getMessage());
            return self::ERROR_UNREACHABLE;
        }
        if ($addresses === []) {
            return self::ERROR_UNREACHABLE;
        }
        foreach ($addresses as $address) {
            if (!self::isPublicAddress((string)$address)) {
                return self::ERROR_INVALID_INSTANCE;
            }
        }

        return null;
    }

    /** @return array{ok: bool, status: ?int, error: ?string, id: ?string, url: ?string, retry_after: ?int} */
    private static function writeResult(bool $ok, ?int $status, ?string $error, ?string $id = null, ?string $url = null, ?int $retryAfter = null): array
    {
        return [
            'ok' => $ok,
            'status' => $status,
            'error' => $error,
            'id' => $id,
            'url' => $url,
            'retry_after' => $retryAfter,
        ];
    }

    /** @return array{ok: bool, status: ?int, error: ?string, account: ?array, retry_after: ?int} */
    private static function result(bool $ok, ?int $status, ?string $error, ?array $account = null, ?int $retryAfter = null): array
    {
        return [
            'ok' => $ok,
            'status' => $status,
            'error' => $error,
            'account' => $account,
            'retry_after' => $retryAfter,
        ];
    }

    private function client(): ClientInterface
    {
        return $this->client ??= new Client();
    }

    /** The 1 MB read cap of the key fetcher, applied to the account document. */
    private function readBody(StreamInterface $body): ?string
    {
        $size = $body->getSize();
        if ($size !== null && $size > self::MAX_BODY_BYTES) {
            $this->log('the account document is larger than ' . self::MAX_BODY_BYTES . ' bytes, rejecting it unparsed');
            return null;
        }
        $document = '';
        while (!$body->eof() && strlen($document) <= self::MAX_BODY_BYTES) {
            $chunk = $body->read(self::MAX_BODY_BYTES + 1 - strlen($document));
            if ($chunk === '') {
                break;
            }
            $document .= $chunk;
        }
        if (strlen($document) > self::MAX_BODY_BYTES) {
            $this->log('the account document is larger than ' . self::MAX_BODY_BYTES . ' bytes, rejecting it unparsed');
            return null;
        }

        return $document;
    }

    private static function retryAfter(string $header): ?int
    {
        $header = trim($header);
        if ($header === '') {
            return null;
        }
        if (ctype_digit($header)) {
            return (int)$header;
        }
        $timestamp = strtotime($header);

        return $timestamp === false ? null : max(0, $timestamp - time());
    }

    /** @return string[] the A/AAAA addresses of a host, [] when unresolvable */
    private static function resolveHost(string $host): array
    {
        $addresses = [];
        $records = @dns_get_record($host, DNS_A | DNS_AAAA);
        foreach (is_array($records) ? $records : [] as $record) {
            foreach (['ip', 'ipv6'] as $key) {
                if (!empty($record[$key])) {
                    $addresses[] = (string)$record[$key];
                }
            }
        }
        if ($addresses === []) {
            $v4 = @gethostbynamel($host);
            if (is_array($v4)) {
                $addresses = $v4;
            }
        }

        return array_values(array_unique($addresses));
    }

    private static function isPublicAddress(string $address): bool
    {
        $address = trim($address, '[]');
        if (filter_var($address, FILTER_VALIDATE_IP) === false) {
            return false;
        }
        // an IPv4-mapped IPv6 address must be judged as its IPv4 target
        if (str_starts_with(strtolower($address), '::ffff:')) {
            $mapped = substr($address, 7);
            if (filter_var($mapped, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                $address = $mapped;
            }
        }
        foreach (self::BLOCKED_CIDRS as $cidr) {
            if (self::inCidr($address, $cidr)) {
                return false;
            }
        }

        return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    private static function inCidr(string $address, string $cidr): bool
    {
        [$network, $bits] = explode('/', $cidr, 2);
        $addressBytes = @inet_pton($address);
        $networkBytes = @inet_pton($network);
        if ($addressBytes === false || $networkBytes === false || strlen($addressBytes) !== strlen($networkBytes)) {
            return false;
        }
        $bits = (int)$bits;
        $whole = intdiv($bits, 8);
        $remainder = $bits % 8;
        if (substr($addressBytes, 0, $whole) !== substr($networkBytes, 0, $whole)) {
            return false;
        }
        if ($remainder === 0) {
            return true;
        }
        $mask = 0xFF << (8 - $remainder) & 0xFF;

        return (ord($addressBytes[$whole]) & $mask) === (ord($networkBytes[$whole]) & $mask);
    }

    private function log(string $message): void
    {
        $this->modx?->log(modX::LOG_LEVEL_WARN, 'ActivityPub Mastodon: ' . $message . '.');
    }
}

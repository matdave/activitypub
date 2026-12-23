<?php

namespace MatDave\ActivityPub\Utils;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use Psr\Http\Message\RequestInterface;

/**
 * Keeps every federation request on the public internet. The URLs these
 * requests go to come from remote documents (a keyId, an actor id, an
 * inbox), so without this a sender could make the server fetch or POST to
 * loopback, private-network or cloud-metadata addresses (blind SSRF).
 *
 * A request is refused unless it is http(s) and every address its host
 * resolves to is public. The vetted address is pinned for cURL
 * (CURLOPT_RESOLVE), so a DNS answer that changes between the check and
 * the connect (rebinding) cannot reach a private address either.
 */
final class PublicAddressGuard
{
    /** Ranges filter_var's NO_PRIV/NO_RES flags do not cover, or cover only partly. */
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

    /**
     * A Guzzle client whose every request passes the guard.
     *
     * @param callable(string): string[]|null $resolver DNS seam for the tests
     */
    public static function client(array $config = [], ?callable $resolver = null): Client
    {
        $stack = $config['handler'] ?? HandlerStack::create();
        $stack->push(self::middleware($resolver), 'activitypub_public_address');
        $config['handler'] = $stack;

        return new Client($config);
    }

    /**
     * The Guzzle middleware: a refused request fails with a ConnectException,
     * which every caller already treats as an unreachable remote.
     *
     * @param callable(string): string[]|null $resolver DNS seam for the tests
     */
    public static function middleware(?callable $resolver = null): callable
    {
        $resolver ??= static fn (string $host): array => self::resolveHost($host);

        return static function (callable $handler) use ($resolver): callable {
            return static function (RequestInterface $request, array $options) use ($handler, $resolver) {
                $uri = $request->getUri();
                $scheme = strtolower($uri->getScheme());
                $host = strtolower(trim($uri->getHost(), '[]'));
                if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
                    return Create::rejectionFor(new ConnectException('refused: only http(s) URLs with a host may be fetched', $request));
                }
                $addresses = filter_var($host, FILTER_VALIDATE_IP) !== false ? [$host] : $resolver($host);
                if ($addresses === []) {
                    return Create::rejectionFor(new ConnectException('refused: ' . $host . ' does not resolve', $request));
                }
                foreach ($addresses as $address) {
                    if (!self::isPublicAddress((string)$address)) {
                        return Create::rejectionFor(new ConnectException('refused: ' . $host . ' resolves to a non-public address', $request));
                    }
                }
                if (filter_var($host, FILTER_VALIDATE_IP) === false && defined('CURLOPT_RESOLVE')) {
                    $port = $uri->getPort() ?? ($scheme === 'https' ? 443 : 80);
                    $address = (string)$addresses[0];
                    $pinned = str_contains($address, ':') ? '[' . $address . ']' : $address;
                    $options['curl'][CURLOPT_RESOLVE] = [$host . ':' . $port . ':' . $pinned];
                }

                return $handler($request, $options);
            };
        };
    }

    /** @return string[] the A and AAAA addresses of $host */
    public static function resolveHost(string $host): array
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

    public static function isPublicAddress(string $address): bool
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
}

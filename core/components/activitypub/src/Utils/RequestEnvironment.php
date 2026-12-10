<?php

namespace MatDave\ActivityPub\Utils;

/**
 * Restores the CGI query string MODX's request hardening corrupts.
 *
 * modX::protect() runs htmlspecialchars() over $_SERVER['QUERY_STRING'] on
 * every modX instantiation (modX::loadConfig()) — once through the manager
 * boot and, in the front controller, again when its own modX resolves — so
 * every & becomes &amp; and a request built from the superglobal afterwards
 * parses pairs as keys like amp;page. Whether protect() ran once or twice
 * does not matter to the fix: restoreQueryString() runs first, in
 * bootstrap.php, and copies the query part of REQUEST_URI verbatim —
 * protect() never touches that value, so it carries the client's original
 * query.
 */
class RequestEnvironment
{
    /**
     * Restore $_SERVER['QUERY_STRING'] verbatim from the request URI's query part.
     *
     * A request URI without a query (or one missing entirely) leaves the
     * superglobal alone; the value is copied, the encoded copy is never decoded.
     */
    public static function restoreQueryString(): void
    {
        $requestUri = $_SERVER['REQUEST_URI'] ?? '';
        if (!is_string($requestUri) || $requestUri === '') {
            return;
        }
        $query = parse_url($requestUri, PHP_URL_QUERY);
        if (is_string($query) && $query !== '') {
            $_SERVER['QUERY_STRING'] = $query;
        }
    }

    /**
     * Drop the MODX request_param_alias pair from the URI handed to Slim.
     *
     * The FURL rewrite (RewriteRule ^(.*)$ index.php?q=$1 [L,QSA]) reaches PHP
     * as the client path plus ?q=<alias>, and slim/psr7 rebuilds the signed
     * request target from that — a sender signs the target without the
     * MODX-internal parameter, so every signed POST would fail. The pair comes
     * off both the URI and QUERY_STRING (slim/psr7 prefers a non-empty
     * QUERY_STRING over the URI's query part) by raw string surgery: every
     * other pair keeps its original order and encoding, and $_GET['q'] is left
     * untouched for the MODX shutdown.
     */
    public static function stripInternalParameter(string $alias = 'q'): void
    {
        if ($alias === '') {
            return;
        }
        $requestUri = $_SERVER['REQUEST_URI'] ?? '';
        if (is_string($requestUri) && $requestUri !== '') {
            $position = strpos($requestUri, '?');
            if ($position !== false) {
                $query = substr($requestUri, $position + 1);
                $cleaned = self::queryWithoutAlias($query, $alias);
                if ($cleaned !== $query) {
                    $_SERVER['REQUEST_URI'] = $cleaned === ''
                        ? substr($requestUri, 0, $position)
                        : substr($requestUri, 0, $position) . '?' . $cleaned;
                }
            }
        }
        $queryString = $_SERVER['QUERY_STRING'] ?? '';
        if (is_string($queryString) && $queryString !== '') {
            $cleaned = self::queryWithoutAlias($queryString, $alias);
            if ($cleaned !== $queryString) {
                $_SERVER['QUERY_STRING'] = $cleaned;
            }
        }
    }

    /** The raw query with every alias pair dropped, all other pairs verbatim. */
    private static function queryWithoutAlias(string $query, string $alias): string
    {
        $kept = [];
        foreach (explode('&', $query) as $pair) {
            $key = str_contains($pair, '=') ? substr($pair, 0, strpos($pair, '=')) : $pair;
            // decoded compare: PHP parses a percent-encoded key into $_GET
            if (rawurldecode($key) !== $alias) {
                $kept[] = $pair;
            }
        }
        return implode('&', $kept);
    }
}

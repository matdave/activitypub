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
}

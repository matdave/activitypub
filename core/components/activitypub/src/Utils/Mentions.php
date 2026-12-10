<?php

namespace MatDave\ActivityPub\Utils;

use GuzzleHttp\Client;
use MatDave\ActivityPub\Model\Actor;
use MODX\Revolution\modX;
use Throwable;
use xPDO\xPDO;

/**
 * Turns @user@domain handles and #tags in the rendered HTML of a post into
 * ActivityStreams Mention/Hashtag tags, linked text and cc addressing.
 *
 * Matching heuristics (all proven in tests/Unit/Api/MentionsTest.php):
 * - A handle is @username@domain (remote, resolved through WebFinger) or a
 *   bare @username (local, resolved from the ap_actor table). The local part
 *   follows the typical handle rules [A-Za-z0-9_]+; unicode local parts are
 *   not supported.
 * - The @ of a handle must not be preceded by a letter, digit, underscore,
 *   @ or / — that keeps emails (bob@example.com), path segments of URLs
 *   (/@user) and double handles from matching. An email's @ is always
 *   preceded by its local part, so emails never become mentions.
 * - A hashtag is # followed by at least two unicode letters/digits/
 *   underscores, not preceded by an alphanumeric or by & (which would read
 *   the # of HTML entities such as &#35;), and not inside a URL.
 * - Matches are never rewritten inside tags (attributes), inside existing
 *   <a> elements, or inside URL-looking runs of text.
 */
class Mentions
{
    /**
     * Mentions and hashtags in one pass, outside tags. The lookbehinds keep
     * emails, path segments and entity hashes from matching; the alternation
     * is ordered so @handles win over #tags at the same position.
     */
    private const PATTERN = '~(?<![\p{L}\p{N}_&/@])@([A-Za-z0-9_]+)(?:@((?:[A-Za-z0-9](?:[A-Za-z0-9\-]*[A-Za-z0-9])?\.)*[A-Za-z0-9](?:[A-Za-z0-9\-]*[A-Za-z0-9])?))?|(?<![\p{L}\p{N}_&/])#([\p{L}\p{N}_][\p{L}\p{N}_]+)~u';

    /** A URL-looking run of text; matches inside one are skipped */
    private const URL_PATTERN = '~(?:https?://|www\.)[^\s<>"\']+~u';

    /** Seconds a resolved (or failed) WebFinger lookup stays in the MODX cache */
    public const WEBFINGER_CACHE_TTL = 3600;

    /** MODX cache provider namespace shared with MessageVerifier/Delivery */
    private const CACHE_PROVIDER = 'activitypub';

    /** Per-request timeout for the lazily created Guzzle client */
    private const DEFAULT_TIMEOUT = 10;

    /**
     * The tag links point at a plain query on the site root (?tag=...); no
     * tag landing page exists, a deliberate simple default.
     * Keep in sync with base_path_manage in config/settings.php
     */
    private const DEFAULT_BASE_PATH_MANAGE = '/activitypub';

    private modX $modx;
    private ?Client $client;
    private string $basePathManage;

    public function __construct(modX $modx, ?Client $client = null, string $basePathManage = self::DEFAULT_BASE_PATH_MANAGE)
    {
        $this->modx = $modx;
        $this->client = $client;
        $this->basePathManage = $basePathManage;
    }

    /**
     * Rewrite the mentions and hashtags of a rendered post.
     *
     * @param callable|string $siteUrl the site root the tag links point at
     * @return array{content: string, tags: array, cc: list<string>}
     *         tags in order of first appearance, cc in the same order
     */
    public function process(string $html, callable|string $siteUrl): array
    {
        $siteUrl = rtrim(is_callable($siteUrl) ? (string)$siteUrl() : $siteUrl, '/');
        $tags = [];
        $cc = [];
        return [
            'content' => $this->rewrite($html, $siteUrl, $tags, $cc),
            'tags' => array_values($tags),
            'cc' => array_values($cc),
        ];
    }

    /**
     * The HTML with every mention and hashtag outside tags/links/URLs
     * rewritten. Content without matches comes back byte-identical.
     *
     * @param array $tags collected tags, deduped by mention href / tag name
     * @param array<string, string> $cc collected mention targets
     */
    private function rewrite(string $html, string $siteUrl, array &$tags, array &$cc): string
    {
        if (!str_contains($html, '@') && !str_contains($html, '#')) {
            return $html;
        }
        $segments = preg_split('~(<[^>]*>)~', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($segments === false) {
            // undecodable subject; never let matching break the content
            return $html;
        }
        $inAnchor = 0;
        $out = '';
        $changed = false;
        foreach ($segments as $i => $segment) {
            if ($i % 2 === 1) {
                $out .= $segment;
                $lower = strtolower($segment);
                if (preg_match('~^<a[\s/>]~', $lower)) {
                    $inAnchor++;
                } elseif (preg_match('~^</a[\s>]~', $lower)) {
                    $inAnchor = max(0, $inAnchor - 1);
                }
                continue;
            }
            // text inside an existing link is not re-linked
            $out .= $inAnchor > 0
                ? $segment
                : $this->rewriteText($segment, $siteUrl, $tags, $cc, $changed);
        }
        return $changed ? $out : $html;
    }

    /**
     * @param array $tags
     * @param array<string, string> $cc
     */
    private function rewriteText(string $text, string $siteUrl, array &$tags, array &$cc, bool &$changed): string
    {
        if (!str_contains($text, '@') && !str_contains($text, '#')) {
            return $text;
        }
        $urlSpans = $this->urlSpans($text);
        if (!preg_match_all(self::PATTERN, $text, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL)) {
            return $text;
        }
        $result = '';
        $last = 0;
        $rewrote = false;
        foreach ($matches as $match) {
            $start = $match[0][1];
            if ($this->insideUrl($start, $urlSpans)) {
                continue;
            }
            $replacement = $match[1][0] !== null
                ? $this->mentionReplacement($match[1][0], $match[2][0], $tags, $cc)
                : $this->hashtagReplacement($match[3][0], $siteUrl, $tags);
            if ($replacement === null) {
                continue;
            }
            $result .= substr($text, $last, $start - $last) . $replacement;
            $last = $start + strlen($match[0][0]);
            $rewrote = true;
        }
        if (!$rewrote) {
            return $text;
        }
        $changed = true;
        return $result . substr($text, $last);
    }

    /**
     * The mention link plus its Mention tag and cc entry; null leaves the
     * handle as plain text.
     *
     * @param array $tags
     * @param array<string, string> $cc
     */
    private function mentionReplacement(string $username, ?string $domain, array &$tags, array &$cc): ?string
    {
        $uri = $domain !== null
            ? $this->webfingerUri($username, $domain)
            : $this->localActorUri($username);
        if ($uri === null) {
            return null;
        }
        $name = '@' . $username . '@' . ($domain ?? $this->siteHost());
        $key = 'm:' . $uri;
        if (!isset($tags[$key])) {
            $tags[$key] = ['type' => 'Mention', 'href' => $uri, 'name' => $name];
            $cc[$uri] = $uri;
        }
        return '<a href="' . htmlspecialchars($uri, ENT_QUOTES, 'UTF-8') . '" class="u-url mention">@<span>' . $username . '</span></a>';
    }

    /**
     * The hashtag link plus its Hashtag tag; deduped by lower-cased name.
     *
     * @param array $tags
     */
    private function hashtagReplacement(string $tag, string $siteUrl, array &$tags): ?string
    {
        $key = 't:' . mb_strtolower($tag, 'UTF-8');
        $tags[$key] ??= [
            'type' => 'Hashtag',
            'name' => '#' . $tag,
            'href' => $siteUrl . '?tag=' . $tag,
        ];
        return '<a href="' . htmlspecialchars($siteUrl . '?tag=' . rawurlencode($tag), ENT_QUOTES, 'UTF-8') . '" class="hashtag" rel="tag">#<span>' . $tag . '</span></a>';
    }

    /**
     * The actor URI of a remote handle, via WebFinger, cached per handle
     * (failures included) so one post never resolves a handle twice.
     */
    private function webfingerUri(string $username, string $domain): ?string
    {
        $handle = $username . '@' . $domain;
        $cacheKey = 'webfinger/' . md5($handle);
        $cached = $this->cacheGet($cacheKey);
        if (is_array($cached)) {
            return is_string($cached['uri'] ?? null) && $cached['uri'] !== '' ? $cached['uri'] : null;
        }
        $uri = $this->fetchWebfingerUri($handle, $domain);
        $this->cacheSet($cacheKey, ['uri' => $uri]);
        return $uri;
    }

    /**
     * GET https://{domain}/.well-known/webfinger?resource=acct:{handle} and
     * take the links[] entry with rel self and an activity+json type.
     */
    private function fetchWebfingerUri(string $handle, string $domain): ?string
    {
        $url = 'https://' . $domain . '/.well-known/webfinger?resource=acct:' . $handle;
        try {
            $response = $this->getClient()->request('GET', $url, [
                'headers' => ['Accept' => 'application/jrd+json'],
            ]);
            if ($response->getStatusCode() !== 200) {
                $this->modx->log(modX::LOG_LEVEL_INFO, 'ActivityPub: webfinger lookup of ' . $handle . ' returned status ' . $response->getStatusCode() . ', mention left as plain text.');
                return null;
            }
            $doc = json_decode((string)$response->getBody(), true);
        } catch (Throwable $e) {
            $this->modx->log(modX::LOG_LEVEL_INFO, 'ActivityPub: webfinger lookup of ' . $handle . ' failed: ' . $e->getMessage());
            return null;
        }
        if (!is_array($doc)) {
            $this->modx->log(modX::LOG_LEVEL_INFO, 'ActivityPub: webfinger lookup of ' . $handle . ' returned invalid JSON, mention left as plain text.');
            return null;
        }
        foreach ((array)($doc['links'] ?? []) as $link) {
            if (!is_array($link) || ($link['rel'] ?? null) !== 'self') {
                continue;
            }
            if (!str_contains((string)($link['type'] ?? ''), 'activity+json')) {
                continue;
            }
            $href = $link['href'] ?? null;
            if (is_string($href) && $href !== '') {
                return $href;
            }
        }
        $this->modx->log(modX::LOG_LEVEL_INFO, 'ActivityPub: webfinger lookup of ' . $handle . ' exposed no activity+json self link, mention left as plain text.');
        return null;
    }

    /**
     * The actor URI of a local handle, no network. The exact lookup is
     * case-insensitive on MySQL; the scan keeps that promise on strict stores.
     */
    private function localActorUri(string $username): ?string
    {
        $actor = $this->modx->getObject(Actor::class, ['username' => $username]);
        if (!$actor instanceof Actor) {
            foreach ($this->modx->getIterator(Actor::class) as $candidate) {
                if (strcasecmp((string)$candidate->get('username'), $username) === 0) {
                    $actor = $candidate;
                    break;
                }
            }
        }
        if (!$actor instanceof Actor) {
            $this->modx->log(modX::LOG_LEVEL_INFO, 'ActivityPub: mention @' . $username . ' does not name a local actor, left as plain text.');
            return null;
        }
        return rtrim((string)$this->modx->getOption('site_url', null, ''), '/')
            . $this->basePathManage . '/users/' . $actor->get('username');
    }

    /**
     * The host of the site, for the @user@host name of local mention tags.
     */
    private function siteHost(): string
    {
        $host = parse_url(rtrim((string)$this->modx->getOption('site_url', null, ''), '/'), PHP_URL_HOST);
        return strtolower((string)($host ?? ''));
    }

    /**
     * The byte [start, end] of every URL-looking run in the text.
     *
     * @return array<int, array{0: int, 1: int}>
     */
    private function urlSpans(string $text): array
    {
        if (!preg_match_all(self::URL_PATTERN, $text, $matches, PREG_OFFSET_CAPTURE)) {
            return [];
        }
        $spans = [];
        foreach ($matches[0] as [$url, $offset]) {
            $spans[] = [$offset, $offset + strlen($url)];
        }
        return $spans;
    }

    private function insideUrl(int $offset, array $spans): bool
    {
        foreach ($spans as [$start, $end]) {
            if ($offset >= $start && $offset < $end) {
                return true;
            }
        }
        return false;
    }

    private function getClient(): Client
    {
        return $this->client ??= new Client(['timeout' => self::DEFAULT_TIMEOUT]);
    }

    private function cacheGet(string $cacheKey): mixed
    {
        if ($this->modx->cacheManager === null) {
            return null;
        }
        try {
            return $this->modx->cacheManager->get($cacheKey, [xPDO::OPT_CACHE_KEY => self::CACHE_PROVIDER]);
        } catch (Throwable) {
            // a broken cache must never break the content
            return null;
        }
    }

    private function cacheSet(string $cacheKey, array $value): void
    {
        try {
            $this->modx->cacheManager?->set($cacheKey, $value, self::WEBFINGER_CACHE_TTL, [xPDO::OPT_CACHE_KEY => self::CACHE_PROVIDER]);
        } catch (Throwable) {
            // a broken cache must never break the content
        }
    }
}

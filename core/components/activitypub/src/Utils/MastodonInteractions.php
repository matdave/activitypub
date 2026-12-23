<?php

namespace MatDave\ActivityPub\Utils;

use MatDave\ActivityPub\Service;
use MODX\Revolution\modX;
use Throwable;
use xPDO\xPDO;

/**
 * The interactions of the Mastodon copy of a local post, read through the
 * Mastodon API with the owner's linked account and cached in the MODX cache
 * (provider "activitypub") for $ttl seconds. A failed read is cached for a
 * short while too, so a slow or rate-limiting instance is not asked again on
 * every page view; the caller then falls back to the local interactions.
 *
 * Reads are anonymous unless the instance demands a token. Only public and
 * unlisted replies are returned either way: with the token the API also
 * shows the account's private mentions, which never belong on a public page.
 */
final class MastodonInteractions
{
    private const CACHE_PROVIDER = 'activitypub';
    /** The longest a failed read is remembered */
    private const MISS_TTL = 60;

    /** @var array<string, array|null> copyFor() memoized per target */
    private array $copies = [];

    public function __construct(private modX $modx, private Service $service, private int $ttl = 300)
    {
        $this->ttl = max(0, $ttl);
    }

    /**
     * The Mastodon copy of a post: its owner, a resource or a status id.
     *
     * @return array{host: string, token: string, id: string, url: string}|null
     */
    public function copyFor(int $actor, int $resource, int $status): ?array
    {
        $kind = $status > 0 ? CrosspostQueue::KIND_STATUS : CrosspostQueue::KIND_RESOURCE;
        $target = $status > 0 ? $status : $resource;
        $key = $actor . ':' . $kind . ':' . $target;
        if (!array_key_exists($key, $this->copies)) {
            try {
                $this->copies[$key] = $this->service->mastodonCopy($actor, $kind, $target);
            } catch (Throwable $e) {
                $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub: unable to resolve the Mastodon copy of a post: ' . $e->getMessage());
                $this->copies[$key] = null;
            }
        }
        return $this->copies[$key];
    }

    /**
     * The counts of the copy, null when they cannot be read.
     *
     * @param array{host: string, token: string, id: string, url: string} $copy
     * @return array{replies: int, likes: int, shares: int, url: string}|null
     */
    public function counts(array $copy): ?array
    {
        $document = $this->read('status', $copy, fn() => $this->fetch('getStatus', $copy));
        if ($document === null) {
            return null;
        }
        return [
            'replies' => max(0, (int)($document['replies_count'] ?? 0)),
            'likes' => max(0, (int)($document['favourites_count'] ?? 0)),
            'shares' => max(0, (int)($document['reblogs_count'] ?? 0)),
            'url' => is_string($document['url'] ?? null) ? $document['url'] : $copy['url'],
        ];
    }

    /**
     * The public replies of the copy (its descendants, thread order), null
     * when they cannot be read. Each is the raw Mastodon status array.
     *
     * @param array{host: string, token: string, id: string, url: string} $copy
     * @return list<array<string, mixed>>|null
     */
    public function replies(array $copy): ?array
    {
        $document = $this->read('context', $copy, fn() => $this->fetch('getContext', $copy));
        if ($document === null) {
            return null;
        }
        $replies = [];
        foreach ((array)($document['descendants'] ?? []) as $reply) {
            if (is_array($reply) && in_array($reply['visibility'] ?? '', ['public', 'unlisted'], true)
                && is_array($reply['account'] ?? null)) {
                $replies[] = $reply;
            }
        }
        return $replies;
    }

    /**
     * Read anonymously first: only public data is shown, and the linked
     * token usually lacks the read:statuses scope (cross-posting needs only
     * write:statuses), which Mastodon answers with 403. The token is used
     * only when the instance refuses anonymous API reads.
     */
    private function fetch(string $method, array $copy): array
    {
        $client = $this->service->mastodonClient();
        $result = $client->{$method}($copy['host'], '', $copy['id']);
        if (empty($result['ok']) && ($result['error'] ?? null) === MastodonClient::ERROR_UNAUTHORIZED) {
            $result = $client->{$method}($copy['host'], $copy['token'], $copy['id']);
        }
        return $result;
    }

    /**
     * One cached API read. The cache key names the instance and the status,
     * never the token.
     */
    private function read(string $kind, array $copy, callable $fetch): ?array
    {
        $key = 'mastodon/' . $kind . '/' . md5(strtolower($copy['host']) . '|' . $copy['id']);
        if ($this->ttl > 0) {
            $cached = $this->cacheGet($key);
            if (is_array($cached) && array_key_exists('document', $cached)) {
                return is_array($cached['document']) ? $cached['document'] : null;
            }
        }
        try {
            $result = $fetch();
        } catch (Throwable $e) {
            $result = ['ok' => false, 'error' => $e->getMessage()];
        }
        $document = !empty($result['ok']) && is_array($result['document'] ?? null) ? $result['document'] : null;
        if ($document === null) {
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub: unable to read the Mastodon ' . $kind . ' of a post on ' . $copy['host'] . ': ' . (string)($result['error'] ?? 'unknown error'));
        }
        if ($this->ttl > 0) {
            $this->cacheSet($key, ['document' => $document], $document === null ? min($this->ttl, self::MISS_TTL) : $this->ttl);
        }
        return $document;
    }

    private function cacheGet(string $key): mixed
    {
        try {
            return $this->modx->cacheManager?->get($key, [xPDO::OPT_CACHE_KEY => self::CACHE_PROVIDER]);
        } catch (Throwable) {
            return null;
        }
    }

    private function cacheSet(string $key, array $value, int $ttl): void
    {
        try {
            $this->modx->cacheManager?->set($key, $value, $ttl, [xPDO::OPT_CACHE_KEY => self::CACHE_PROVIDER]);
        } catch (Throwable) {
            // a broken cache only costs the next read
        }
    }
}

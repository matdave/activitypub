<?php

namespace MatDave\ActivityPub\Utils;

use GuzzleHttp\Client;
use MODX\Revolution\modX;
use Throwable;
use xPDO\xPDO;

/**
 * Unsigned GET of a remote ActivityPub object document (the post a manager
 * Like or Boost targets), served from the MODX cache once fetched.
 */
class RemoteObject
{
    /** Seconds a fetched remote object document stays in the MODX cache */
    private const CACHE_TTL = 300;

    /** Per-request timeout in seconds for the lazily created Guzzle client */
    private const DEFAULT_TIMEOUT = 10;

    /** MODX cache provider namespace shared with Delivery and MessageVerifier */
    private const CACHE_PROVIDER = 'activitypub';

    private modX $modx;
    private ?Client $client;

    public function __construct(modX $modx, ?Client $client = null)
    {
        $this->modx = $modx;
        $this->client = $client;
    }

    /**
     * Fetch a remote object document, or null for anything that is not a
     * likable ActivityPub object: a non-200 answer, invalid JSON or a
     * document without an attributedTo (or actor) claim. The document's own
     * id, when present, is the canonical object URI — callers use it over
     * the requested URL.
     */
    public function fetch(string $url): ?array
    {
        $cacheKey = 'objects/' . md5($url);
        $cached = $this->cacheGet($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }
        try {
            $response = $this->getClient()->request('GET', $url, [
                'headers' => ['Accept' => 'application/activity+json'],
            ]);
            if ($response->getStatusCode() !== 200) {
                $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub: fetch of remote object ' . $url . ' returned status ' . $response->getStatusCode() . '.');
                return null;
            }
            $doc = json_decode((string)$response->getBody(), true);
        } catch (Throwable $e) {
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub: unable to fetch remote object ' . $url . ': ' . $e->getMessage());
            return null;
        }
        if (!is_array($doc)) {
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub: remote object ' . $url . ' returned invalid JSON.');
            return null;
        }
        $attributedTo = $doc['attributedTo'] ?? $doc['actor'] ?? null;
        if (!is_string($attributedTo) || $attributedTo === '') {
            $this->modx->log(modX::LOG_LEVEL_WARN, 'ActivityPub: remote object ' . $url . ' carries no attributedTo, it cannot be liked or boosted.');
            return null;
        }
        $this->cacheSet($cacheKey, $doc, self::CACHE_TTL);
        return $doc;
    }

    /**
     * The canonical URI of a fetched object document: the document's own id
     * when it carries one, else the requested URL.
     */
    public static function canonicalUri(?array $doc, string $requested): string
    {
        $id = $doc['id'] ?? null;
        return is_string($id) && $id !== '' ? $id : $requested;
    }

    /**
     * The remote actor URI a fetched object is attributed to.
     */
    public static function attributedTo(?array $doc): ?string
    {
        $attributedTo = $doc['attributedTo'] ?? $doc['actor'] ?? null;
        return is_string($attributedTo) && $attributedTo !== '' ? $attributedTo : null;
    }

    private function getClient(): Client
    {
        return $this->client ??= PublicAddressGuard::client(['timeout' => self::DEFAULT_TIMEOUT]);
    }

    private function cacheGet(string $cacheKey): mixed
    {
        if ($this->modx->cacheManager === null) {
            return null;
        }
        try {
            return $this->modx->cacheManager->get($cacheKey, [xPDO::OPT_CACHE_KEY => self::CACHE_PROVIDER]);
        } catch (Throwable) {
            // a broken cache must never break a fetch
            return null;
        }
    }

    private function cacheSet(string $cacheKey, array $value, int $lifetime): void
    {
        try {
            $this->modx->cacheManager?->set($cacheKey, $value, $lifetime, [xPDO::OPT_CACHE_KEY => self::CACHE_PROVIDER]);
        } catch (Throwable) {
            // a broken cache must never break a fetch
        }
    }
}

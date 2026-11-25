<?php

namespace MatDave\ActivityPub\Utils;

use MODX\Revolution\modX;

/**
 * The activitypub.blocklist enforcement: the remote hosts this site neither
 * receives activities from (the inbox answers 403) nor delivers to.
 */
class Blocklist
{
    /** The MODX system setting: newline/comma separated remote domains */
    public const SETTING = 'activitypub.blocklist';

    private modX $modx;

    public function __construct(modX $modx)
    {
        $this->modx = $modx;
    }

    /**
     * Does a URI live on a blocked host? An entry matches its host exactly
     * and every subdomain of it (evil.com blocks sub.evil.com, never
     * notevil.com). A URI without a host is never blocked.
     */
    public function isBlocked(string $uri): bool
    {
        $host = $this->hostOf($uri);
        if ($host === null) {
            return false;
        }
        foreach ($this->blockedHosts() as $blocked) {
            if ($host === $blocked || str_ends_with($host, '.' . $blocked)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The hosts of the setting, lower-cased. The raw value is read on every
     * call (getOption is cheap) and the parse result is memoized per distinct
     * value for the rest of the request.
     *
     * @return string[]
     */
    private function blockedHosts(): array
    {
        static $cache = [];
        $raw = (string)$this->modx->getOption(self::SETTING, null, '');
        if (!isset($cache[$raw])) {
            $cache[$raw] = self::parse($raw);
        }
        return $cache[$raw];
    }

    /**
     * Parse the setting: newline/comma/semicolon separated entries written
     * bare (evil.com), as an @user@host handle, with a scheme or with a
     * path. Anything that does not reduce to a hostname is dropped.
     *
     * @return string[]
     */
    public static function parse(string $raw): array
    {
        $hosts = [];
        foreach (preg_split('~[\r\n,;]+~', $raw) ?: [] as $entry) {
            $entry = strtolower(trim((string)$entry));
            if ($entry === '') {
                continue;
            }
            // @user@evil.com and @evil.com keep the host part
            if (str_contains($entry, '@')) {
                $entry = substr($entry, strrpos($entry, '@') + 1);
            }
            // https://evil.com/ and evil.com/path keep the host
            $entry = preg_replace('~^[a-z][a-z0-9+.\-]*://~', '', $entry) ?? $entry;
            $entry = preg_replace('~[/?#].*~', '', $entry) ?? $entry;
            $entry = preg_replace('~:\d+$~', '', rtrim(ltrim($entry, '.'), '.')) ?? $entry;
            if ($entry === '' || !preg_match('~^[a-z0-9._\-]+$~', $entry)) {
                continue;
            }
            $hosts[$entry] = true;
        }
        return array_keys($hosts);
    }

    private function hostOf(string $uri): ?string
    {
        $host = parse_url($uri, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return null;
        }
        return strtolower($host);
    }
}

<?php

namespace MatDave\ActivityPub\Utils;

use MODX\Revolution\modX;
use Throwable;

/**
 * Where a hashtag link points. With activitypub.hashtag_page set to a
 * resource id, the link is that page with ?tag=<tag> (for example a page
 * calling the activitypubPosts snippet); otherwise the site root with
 * ?tag=<tag>. The page is never created automatically.
 */
final class HashtagUrl
{
    public const SETTING = 'activitypub.hashtag_page';

    /**
     * The link of one tag. $siteUrl is the root used without a landing page.
     * $encode percent-encodes the tag (the HTML link); the Hashtag href of
     * the JSON document keeps the tag as is.
     */
    public static function for(modX $modx, string $siteUrl, string $tag, bool $encode = false): string
    {
        $value = $encode ? rawurlencode($tag) : $tag;
        $base = self::base($modx, $siteUrl);
        return $base . (str_contains($base, '?') ? '&' : '?') . 'tag=' . $value;
    }

    /** The landing page URL without the tag query, or the site root. */
    public static function base(modX $modx, string $siteUrl): string
    {
        $siteUrl = rtrim($siteUrl, '/');
        $page = (int)$modx->getOption(self::SETTING, null, 0);
        if ($page <= 0) {
            return $siteUrl;
        }
        try {
            $url = (string)$modx->makeUrl($page, '', '', 'full');
        } catch (Throwable) {
            $url = '';
        }
        // a missing or unpublished landing page falls back to the site root
        return $url !== '' ? $url : $siteUrl;
    }
}

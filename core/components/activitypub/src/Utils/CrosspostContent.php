<?php

namespace MatDave\ActivityPub\Utils;

/**
 * Composes the Mastodon status text of one local post.
 *
 * Rules (deterministic, no HTML):
 * - a standalone status posts its raw plain-text content;
 * - a resource posts its pagetitle, the canonical permalink and the clean
 *   hashtags of the ap_resource row, separated by one blank line;
 * - the default limit is 500 characters. Mastodon's per-instance limit is
 *   configurable (activitypub.mastodon_character_limit) and may be larger or
 *   smaller than 500;
 * - truncation never clips the permalink: the title is shortened with one
 *   ellipsis character and the URL (and, when there is room, the hashtags)
 *   is appended after it. A URL longer than the limit is kept whole even
 *   though the result then exceeds the limit;
 * - the audience mapping is public => public, unlisted => unlisted,
 *   followers => private (Mastodon's followers-only visibility).
 */
final class CrosspostContent
{
    /** Mastodon's default status limit; a per-instance setting may differ */
    public const DEFAULT_LIMIT = 500;

    public const ELLIPSIS = '…';

    /** The activitypub audience => Mastodon visibility map */
    public const VISIBILITY = [
        'public' => 'public',
        'unlisted' => 'unlisted',
        'followers' => 'private',
    ];

    /** The Mastodon visibility of an ActivityPub audience level */
    public static function visibility(string $audience): string
    {
        return self::VISIBILITY[$audience] ?? 'public';
    }

    /** The text of a standalone status, truncated to $limit. */
    public static function forStatus(string $content, int $limit = self::DEFAULT_LIMIT): string
    {
        return self::truncate(trim($content), $limit);
    }

    /**
     * The text of a resource post: title, permalink, then hashtags when the
     * caller has them. The URL is never cut.
     *
     * @param string[] $tags clean hashtags, without a leading #
     */
    public static function forResource(string $title, string $url, array $tags = [], int $limit = self::DEFAULT_LIMIT): string
    {
        $title = trim($title);
        $url = trim($url);
        $tagLine = implode(' ', array_map(
            static fn(string $tag): string => '#' . ltrim(trim($tag), '#'),
            array_values(array_filter(array_map('trim', $tags), static fn(string $tag): bool => $tag !== ''))
        ));

        if ($url === '') {
            $suffix = $tagLine === '' ? '' : "\n\n" . $tagLine;
            $limit = max(1, $limit);
            $available = $limit - mb_strlen($suffix);
            if ($available < 1) {
                return $tagLine === '' ? '' : $tagLine;
            }
            return self::truncate($title, $available) . $suffix;
        }

        $urlBlock = "\n\n" . $url;
        $withTags = $tagLine === '' ? '' : "\n\n" . $tagLine;
        if (mb_strlen($title . $urlBlock . $withTags) <= $limit) {
            return $title . $urlBlock . $withTags;
        }

        $reserved = mb_strlen($urlBlock . $withTags);
        $available = $limit - $reserved;
        if ($available >= 1) {
            return self::truncate($title, $available) . $urlBlock . $withTags;
        }

        // the URL alone (or with the hashtags if they fit) is the floor
        if ($tagLine !== '' && mb_strlen($urlBlock . $withTags) <= $limit) {
            return $url . $withTags;
        }
        if (mb_strlen($url) <= $limit) {
            return $url;
        }

        return $url;
    }

    /**
     * Cut $text to at most $limit characters, ending in one ellipsis. A text
     * that already fits is returned unchanged (the boundary is inclusive).
     */
    public static function truncate(string $text, int $limit = self::DEFAULT_LIMIT): string
    {
        $limit = max(1, $limit);
        if (mb_strlen($text) <= $limit) {
            return $text;
        }
        if ($limit === 1) {
            return self::ELLIPSIS;
        }

        return rtrim(mb_substr($text, 0, $limit - 1)) . self::ELLIPSIS;
    }
}

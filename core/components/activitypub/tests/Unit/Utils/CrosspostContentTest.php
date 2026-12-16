<?php

namespace MatDave\ActivityPub\Tests\Unit\Utils;

use MatDave\ActivityPub\Utils\CrosspostContent;
use PHPUnit\Framework\TestCase;

/**
 * The deterministic composition rules of a Mastodon status: the raw status
 * text, the resource title + permalink (+ tags), the audience mapping and a
 * truncation that never cuts the permalink.
 */
final class CrosspostContentTest extends TestCase
{
    public function test_a_status_posts_its_raw_plain_text(): void
    {
        self::assertSame("Hello\nworld", CrosspostContent::forStatus("  Hello\nworld  "));
    }

    public function test_a_resource_posts_title_permalink_and_hashtags(): void
    {
        self::assertSame(
            "A title\n\nhttps://example.com/article\n\n#modx #webdev",
            CrosspostContent::forResource('A title', 'https://example.com/article', ['modx', 'webdev'])
        );
    }

    public function test_a_resource_without_a_permalink_still_posts_its_title(): void
    {
        self::assertSame('A title', CrosspostContent::forResource('A title', ''));
    }

    public function test_exactly_the_limit_is_not_truncated(): void
    {
        $text = str_repeat('a', CrosspostContent::DEFAULT_LIMIT);

        self::assertSame($text, CrosspostContent::forStatus($text));
    }

    public function test_one_over_the_limit_ends_in_an_ellipsis(): void
    {
        $text = str_repeat('a', CrosspostContent::DEFAULT_LIMIT + 1);
        $result = CrosspostContent::forStatus($text);

        self::assertSame(CrosspostContent::DEFAULT_LIMIT, mb_strlen($result));
        self::assertStringEndsWith(CrosspostContent::ELLIPSIS, $result);
    }

    public function test_truncation_never_cuts_the_permalink(): void
    {
        $title = str_repeat('Title ', 200);
        $url = 'https://example.com/an-article-with-a-long-slug';
        $result = CrosspostContent::forResource($title, $url);

        self::assertLessThanOrEqual(CrosspostContent::DEFAULT_LIMIT, mb_strlen($result));
        self::assertStringEndsWith($url, $result);
        self::assertStringContainsString(CrosspostContent::ELLIPSIS, $result);
    }

    public function test_a_permalink_longer_than_the_limit_is_kept_whole(): void
    {
        $url = 'https://example.com/' . str_repeat('x', CrosspostContent::DEFAULT_LIMIT);
        $result = CrosspostContent::forResource('A title', $url, [], 60);

        self::assertSame($url, $result);
    }

    public function test_the_audience_map_is_public_unlisted_and_private(): void
    {
        self::assertSame('public', CrosspostContent::visibility('public'));
        self::assertSame('unlisted', CrosspostContent::visibility('unlisted'));
        self::assertSame('private', CrosspostContent::visibility('followers'));
    }

    public function test_an_unknown_audience_falls_back_to_public(): void
    {
        self::assertSame('public', CrosspostContent::visibility('direct-ish'));
    }
}

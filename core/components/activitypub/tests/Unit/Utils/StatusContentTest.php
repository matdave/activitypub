<?php

namespace MatDave\ActivityPub\Tests\Unit\Utils;

use MatDave\ActivityPub\Tests\Support\FakeModx;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActor;
use MatDave\ActivityPub\Tests\Support\Keys;
use MatDave\ActivityPub\Tests\Support\Seeds;
use MatDave\ActivityPub\Utils\StatusContent;
use PHPUnit\Framework\TestCase;

/**
 * The status rendering rules: plain text only (every HTML character is
 * escaped before any markup is added), blank-line paragraphs and single
 * line breaks, hashtag/mention linkification through the shared Mentions
 * pass, the length validation and the content hash used for no-op dedupe.
 */
final class StatusContentTest extends TestCase
{
    private const OWNER = 'https://social.mysite.tld/activitypub/users/alice';
    private const SITE = 'https://social.mysite.tld';

    private static function modx(bool $withAlice = false): FakeModx
    {
        $modx = Seeds::modx();
        if ($withAlice) {
            $alice = new FakeActor(['id' => 1, 'username' => 'alice']);
            $alice->modx = $modx;
            $modx->actors[] = $alice;
        }
        return $modx;
    }

    public function test_html_is_escaped_before_any_markup_is_added(): void
    {
        $html = (new StatusContent(self::modx()))->render('<script>alert("x")</script> <b>bold</b>');

        self::assertStringNotContainsString('<script', $html);
        self::assertStringNotContainsString('<b>', $html);
        self::assertStringContainsString('&lt;script&gt;', $html);
        self::assertStringContainsString('&lt;b&gt;bold&lt;/b&gt;', $html);
        self::assertStringContainsString('&quot;x&quot;', $html);
    }

    public function test_entity_style_hash_text_is_escaped(): void
    {
        $html = (new StatusContent(self::modx()))->render('&#35; not a tag');

        self::assertStringContainsString('&amp;', $html);
        self::assertStringNotContainsString('<script', $html);
    }

    public function test_blank_lines_become_paragraphs_and_single_breaks_br(): void
    {
        $html = (new StatusContent(self::modx()))->render("one\n\ntwo\nthree");

        self::assertSame("<p>one</p>\n<p>two<br>\nthree</p>", $html);
    }

    public function test_blank_edges_are_trimmed(): void
    {
        $html = (new StatusContent(self::modx()))->render("\n\n  hello  \n\n");

        self::assertSame('<p>hello</p>', $html);
    }

    public function test_a_hashtag_becomes_a_link_and_a_tag(): void
    {
        $content = new StatusContent(self::modx());

        $html = $content->render('ship it #php today');
        self::assertStringContainsString('class="hashtag" rel="tag"', $html);
        self::assertStringContainsString('<span>php</span>', $html);
        self::assertSame(
            [['type' => 'Hashtag', 'name' => '#php', 'href' => self::SITE . '?tag=php']],
            $content->extractTags('ship it #php today'),
        );
    }

    public function test_a_local_mention_resolves_through_the_mentions_pass(): void
    {
        $content = new StatusContent(self::modx(true));

        $html = $content->render('hi @alice');
        self::assertStringContainsString('class="u-url mention"', $html);
        self::assertStringContainsString('href="' . self::OWNER . '"', $html);
        self::assertSame([self::OWNER], $content->extractMentions('hi @alice'));
        self::assertSame(
            [['type' => 'Mention', 'href' => self::OWNER, 'name' => '@alice@social.mysite.tld']],
            $content->extractTags('hi @alice'),
        );
    }

    public function test_an_unresolved_mention_stays_plain_text(): void
    {
        $content = new StatusContent(self::modx(true));

        $html = $content->render('hi @ghost');
        self::assertStringContainsString('@ghost', $html);
        self::assertStringNotContainsString('mention', $html);
        self::assertSame([], $content->extractMentions('hi @ghost'));
    }

    public function test_the_hash_is_the_md5_of_the_raw_text_and_audience(): void
    {
        self::assertSame(md5("hello\nworld|followers"), StatusContent::hash("hello\nworld", 'followers'));
        self::assertSame(32, strlen(StatusContent::hash('x', 'public')));
        self::assertNotSame(StatusContent::hash('hello', 'public'), StatusContent::hash('hello ', 'public'));
        self::assertNotSame(StatusContent::hash('hello', 'public'), StatusContent::hash('hello', 'followers'));
    }

    public function test_validation_rejects_empty_and_too_long_content(): void
    {
        self::assertSame(StatusContent::ERROR_EMPTY, StatusContent::validate(''));
        self::assertSame(StatusContent::ERROR_EMPTY, StatusContent::validate("  \n  "));
        self::assertSame(StatusContent::ERROR_TOO_LONG, StatusContent::validate(str_repeat('a', StatusContent::MAX_LENGTH + 1)));
    }

    public function test_validation_accepts_the_exact_limit_and_a_normal_post(): void
    {
        self::assertNull(StatusContent::validate(str_repeat('a', StatusContent::MAX_LENGTH)));
        self::assertNull(StatusContent::validate('hello'));
        self::assertSame(5000, StatusContent::MAX_LENGTH);
    }
}

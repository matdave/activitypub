<?php

namespace MatDave\ActivityPub\Tests\Unit\Snippets;

use GuzzleHttp\Psr7\Response;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActivity;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeCacheManager;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeCredential;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeInbound;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeMute;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeStatus;
use MatDave\ActivityPub\Tests\Support\Fakes\QueryApplyingModx;
use MatDave\ActivityPub\Tests\Support\Http;
use MatDave\ActivityPub\Tests\Support\Keys;
use MatDave\ActivityPub\Tests\Support\MemoryCrosspostStore;
use MatDave\ActivityPub\Tests\Support\RequestLog;
use MatDave\ActivityPub\Tests\Support\Seeds;
use MatDave\ActivityPub\Utils\ActivityBuilder;
use MatDave\ActivityPub\Utils\CrosspostQueue;
use MatDave\ActivityPub\Utils\HashtagUrl;
use MatDave\ActivityPub\Utils\MastodonClient;
use MatDave\ActivityPub\Utils\PostFeed;
use MatDave\ActivityPub\Utils\PostInteractions;
use MatDave\ActivityPub\Utils\SecretBox;
use MatDave\ActivityPub\Utils\SnippetOutput;
use PHPUnit\Framework\TestCase;

/**
 * The front-end snippets activitypubPosts and activitypubInteractions: the
 * getPage contract (limit, offset, totalVar), the post/article split and
 * filters, the hashtag landing page, the Mastodon source with its cache and
 * fallback, moderation, and the safety of remote content.
 */
final class FrontendSnippetsTest extends TestCase
{
    private const OWNER = 'https://social.mysite.tld/activitypub/users/alice';

    private QueryApplyingModx $modx;
    private Service $service;
    private MemoryCrosspostStore $store;
    private RequestLog $log;

    /** @param Response[] $responses the Mastodon API answers, in order */
    private function boot(array $responses = []): void
    {
        $modx = new QueryApplyingModx([
            'site_url' => Seeds::SITE_URL,
            'cultureKey' => 'en',
            'activitypub.secret_key' => base64_encode(str_repeat('k', 32)),
        ]);
        $modx->cacheManager = new FakeCacheManager();
        $modx->actors[] = Seeds::actor($modx, Keys::generate(), 'alice', 1);
        $modx->actors[] = Seeds::actor($modx, Keys::generate(), 'dave', 2);
        $this->store = new MemoryCrosspostStore();
        $this->log = new RequestLog();
        $svc = (new \ReflectionClass(Service::class))->newInstanceWithoutConstructor();
        $svc->modx = $modx;
        $svc->setCrosspostQueue(new CrosspostQueue($modx, $this->store));
        $svc->setSecretBox(new SecretBox($modx));
        $svc->setMastodonClient(new MastodonClient($modx, Http::client($responses, $this->log), static fn(): array => ['93.184.216.34']));
        $modx->services->items['activitypub'] = $svc;
        $this->modx = $modx;
        $this->service = $svc;
    }

    private function addStatus(int $id, string $content, int $createdon, int $actor = 1, string $audience = 'public'): void
    {
        $status = new FakeStatus(['id' => $id, 'actor' => $actor, 'content' => $content, 'audience' => $audience, 'createdon' => $createdon]);
        $status->modx = $this->modx;
        $this->modx->statuses[$id] = $status;
        $public = $audience !== 'followers';
        $row = new FakeActivity([
            'id' => 100 + $id, 'action' => 'Create', 'type' => 'Note', 'resource' => 0, 'status' => $id,
            'actor' => $actor, 'public' => $public ? 1 : 0, 'createdon' => $createdon,
            'to' => json_encode($public ? [ActivityBuilder::PUBLIC_AUDIENCE] : []), 'cc' => json_encode([]),
        ]);
        $row->modx = $this->modx;
        $this->modx->activities[] = $row;
    }

    private function addArticle(int $id, string $title, int $createdon): void
    {
        Seeds::addResourceRow($this->modx, $id, ['pagetitle' => $title, 'description' => 'About ' . $title, 'publishedon' => $createdon]);
        $row = new FakeActivity([
            'id' => 100 + $id, 'action' => 'Create', 'type' => 'Note', 'resource' => $id, 'actor' => 1, 'public' => 1,
            'createdon' => $createdon, 'to' => json_encode([ActivityBuilder::PUBLIC_AUDIENCE]), 'cc' => json_encode([]),
        ]);
        $row->modx = $this->modx;
        $row->pinnedContent = '<p>Body of ' . $title . '</p>';
        $this->modx->activities[] = $row;
    }

    /** Link alice to Mastodon and record the cross-post of a status. */
    private function crossposted(int $status, string $remoteId = '9001'): void
    {
        $credential = new FakeCredential([
            'actor' => 1, 'service' => 'mastodon',
            'secret' => (string)(new SecretBox($this->modx))->encrypt('token'),
            'meta' => json_encode(['instance' => 'mastodon.social', 'enabled' => true]),
        ]);
        $credential->modx = $this->modx;
        $this->modx->credentials[] = $credential;
        $this->store->insert([
            'actor' => 1, 'service' => 'mastodon', 'kind' => CrosspostQueue::KIND_STATUS, 'target' => $status,
            'action' => 'create', 'remoteid' => $remoteId, 'remoteurl' => 'https://mastodon.social/@alice/' . $remoteId,
            'state' => 'sent', 'attempts' => 1, 'nextattempt' => 0, 'createdon' => time(),
        ]);
    }

    private function reply(int $id, int $status, string $actor, string $content, int $approved = 1): void
    {
        $row = new FakeInbound([
            'id' => $id, 'type' => 'Create', 'actor' => $actor, 'status' => $status, 'approved' => $approved,
            'target' => self::OWNER . '/posts/' . (100 + $status), 'createdon' => 1000 + $id,
            'payload' => json_encode(['object' => ['id' => $actor . '/notes/' . $id, 'content' => $content, 'published' => '2026-12-01T10:00:0' . $id . 'Z']]),
        ]);
        $row->modx = $this->modx;
        $this->modx->inbounds[] = $row;
    }

    private function runSnippet(string $file, array $properties): string
    {
        $modx = $this->modx;
        $scriptProperties = $properties;
        return (string)(static function () use ($modx, $scriptProperties, $file) {
            return include dirname(__DIR__, 3) . '/elements/snippets/' . $file;
        })();
    }

    // --- activitypubPosts -----------------------------------------------------

    public function test_posts_are_newest_first_and_page_like_getpage_expects(): void
    {
        $this->boot();
        $this->addStatus(1, 'first', 1000);
        $this->addStatus(2, 'second', 2000);
        $this->addStatus(3, 'third', 3000);

        $out = $this->runSnippet('posts.php', ['limit' => 2, 'offset' => 0, 'totalVar' => 'apTotal', 'tpl' => '@INLINE [[+idx]]:[[+kind]]:[[+content]]|']);

        self::assertSame(3, $this->modx->placeholders['apTotal']);
        self::assertMatchesRegularExpression('~^1:post:.*third.*\|\n2:post:.*second.*\|$~s', $out);
        $next = $this->runSnippet('posts.php', ['limit' => 2, 'offset' => 2, 'tpl' => '@INLINE [[+idx]]:[[+content]]']);
        self::assertSame(3, $this->modx->placeholders['total'], 'totalVar defaults to total');
        self::assertStringStartsWith('3:', $next);
        self::assertStringContainsString('first', $next);
    }

    public function test_type_tpls_actor_filter_and_audience(): void
    {
        $this->boot();
        $this->addStatus(1, 'a status', 1000);
        $this->addArticle(5, 'An article', 2000);
        $this->addStatus(2, 'by dave', 3000, 2);
        $this->addStatus(3, 'followers only', 4000, 1, 'followers');
        $props = ['tplPost' => '@INLINE P([[+content]])', 'tplArticle' => '@INLINE A([[+name]])', 'outputSeparator' => ','];

        $all = $this->runSnippet('posts.php', $props + ['actor' => 'alice']);
        self::assertSame('A(An article),P(<p>a status</p>)', $all);
        self::assertSame(2, $this->modx->placeholders['total']);
        self::assertSame('P(<p>a status</p>)', $this->runSnippet('posts.php', $props + ['actor' => 'alice', 'type' => 'posts']));
        self::assertSame('A(An article)', $this->runSnippet('posts.php', $props + ['type' => 'articles']));
        self::assertSame('P(<p>by dave</p>)', $this->runSnippet('posts.php', $props + ['actor' => '2']));
        self::assertSame('', $this->runSnippet('posts.php', $props + ['actor' => 'nobody']));
        self::assertSame(0, $this->modx->placeholders['total']);
    }

    public function test_the_hashtag_filter_reads_the_get_variable(): void
    {
        $this->boot();
        $this->addStatus(1, 'about #MODX', 1000);
        $this->addStatus(2, 'about #php', 2000);
        $_GET['tag'] = 'modx';
        try {
            $out = $this->runSnippet('posts.php', ['tpl' => '@INLINE [[+tags]]']);
        } finally {
            unset($_GET['tag']);
        }
        self::assertSame('MODX', $out);
        self::assertSame(1, $this->modx->placeholders['total']);
        self::assertSame('php', $this->runSnippet('posts.php', ['tpl' => '@INLINE [[+tags]]', 'tag' => '#PHP']));
    }

    public function test_hashtag_links_point_at_the_landing_page_setting(): void
    {
        $this->boot();
        self::assertSame('https://social.mysite.tld?tag=modx', HashtagUrl::for($this->modx, Seeds::SITE_URL, 'modx'));
        $this->modx->config[HashtagUrl::SETTING] = 12;
        self::assertSame('https://social.mysite.tld/r12?tag=caf%C3%A9', HashtagUrl::for($this->modx, Seeds::SITE_URL, 'café', true));

        $this->addStatus(1, 'about #MODX', 1000);
        $out = $this->runSnippet('posts.php', ['tpl' => '@INLINE [[+tags_html]]']);
        self::assertStringContainsString('href="https://social.mysite.tld/r12?tag=MODX"', $out);
    }

    public function test_counts_come_from_the_mastodon_copy_and_are_cached(): void
    {
        $this->boot([new Response(200, [], json_encode(['id' => '9001', 'url' => 'https://mastodon.social/@alice/9001', 'replies_count' => 4, 'favourites_count' => 7, 'reblogs_count' => 2]))]);
        $this->addStatus(1, 'cross-posted', 1000);
        $this->crossposted(1);
        $tpl = '@INLINE [[+replies]]/[[+likes]]/[[+shares]] [[+interactions_source]]';

        self::assertSame('4/7/2 mastodon', $this->runSnippet('posts.php', ['tpl' => $tpl]));
        self::assertSame('4/7/2 mastodon', $this->runSnippet('posts.php', ['tpl' => $tpl]));
        self::assertCount(1, $this->log->requests, 'the second render is served from the cache');
        self::assertSame('https://mastodon.social/api/v1/statuses/9001', (string)$this->log->requests[0]->getUri());
        self::assertSame('0/0/0 local', $this->runSnippet('posts.php', ['tpl' => $tpl, 'useMastodon' => 0]));
    }

    public function test_mastodon_is_read_anonymously_and_with_the_token_only_when_refused(): void
    {
        $doc = json_encode(['id' => '9001', 'replies_count' => 1, 'favourites_count' => 0, 'reblogs_count' => 0]);
        $this->boot([new Response(200, [], $doc)]);
        $this->addStatus(1, 'cross-posted', 1000);
        $this->crossposted(1);
        $this->runSnippet('posts.php', ['tpl' => '@INLINE x']);
        self::assertSame('', $this->log->requests[0]->getHeaderLine('Authorization'));

        $this->boot([new Response(401), new Response(200, [], $doc)]);
        $this->addStatus(1, 'cross-posted', 1000);
        $this->crossposted(1);
        self::assertSame('1 mastodon', $this->runSnippet('posts.php', ['tpl' => '@INLINE [[+replies]] [[+interactions_source]]']));
        self::assertCount(2, $this->log->requests);
        self::assertSame('Bearer token', $this->log->requests[1]->getHeaderLine('Authorization'));
    }

    public function test_outbound_approval_hides_unapproved_posts(): void
    {
        $this->boot();
        $this->addStatus(1, 'not reviewed', 1000);
        $this->modx->config['activitypub.require_approval'] = true;

        self::assertSame('', $this->runSnippet('posts.php', []));
        self::assertSame(0, $this->modx->placeholders['total']);
    }

    // --- activitypubInteractions ---------------------------------------------

    public function test_local_comments_are_moderated_and_paged(): void
    {
        $this->boot();
        $this->addStatus(1, 'hello', 1000);
        $this->reply(1, 1, 'https://remote.example/users/bob', '<p>first</p>');
        $this->reply(2, 1, 'https://remote.example/users/eve', '<p>muted</p>');
        $this->reply(3, 1, 'https://remote.example/users/carol', '<p>held</p>', 0);
        $this->reply(4, 1, 'https://remote.example/users/dan', '<p>second</p>');
        $mute = new FakeMute(['actor' => 1, 'remote' => 'https://remote.example/users/eve']);
        $mute->modx = $this->modx;
        $this->modx->mutes[] = $mute;

        $out = $this->runSnippet('interactions.php', [
            'status' => 1, 'limit' => 1, 'offset' => 1, 'totalVar' => 'comments',
            'tplTotals' => '@INLINE T', 'tplComment' => '@INLINE [[+idx]] [[+author_handle]] [[+content]]',
        ]);

        self::assertSame(2, $this->modx->placeholders['comments']);
        self::assertSame('T2 @dan@remote.example <p>second</p>', $out);
    }

    public function test_mastodon_comments_replace_local_ones_and_stay_safe(): void
    {
        $this->boot([
            new Response(200, [], json_encode(['id' => '9001', 'replies_count' => 3, 'favourites_count' => 5, 'reblogs_count' => 1])),
            new Response(200, [], json_encode(['ancestors' => [], 'descendants' => [
                ['id' => '1', 'visibility' => 'public', 'content' => '<p onclick="x()">Nice [[!evil]] <script>alert(1)</script></p>',
                    'created_at' => '2026-12-01T10:00:00Z', 'url' => 'https://mastodon.social/@zoe/1',
                    'account' => ['acct' => 'zoe', 'display_name' => 'Zoe', 'url' => 'https://mastodon.social/@zoe', 'uri' => 'https://mastodon.social/users/zoe']],
                ['id' => '2', 'visibility' => 'direct', 'content' => '<p>private mention</p>', 'account' => ['acct' => 'max@other.example']],
                ['id' => '3', 'visibility' => 'public', 'content' => '<p>from a muted account</p>',
                    'account' => ['acct' => 'troll@bad.example', 'uri' => 'https://bad.example/users/troll']],
            ]])),
        ]);
        $this->addStatus(1, 'cross-posted', 1000);
        $this->crossposted(1);
        $this->reply(1, 1, 'https://remote.example/users/bob', '<p>local reply</p>');
        $mute = new FakeMute(['actor' => 1, 'remote' => 'https://bad.example/users/troll']);
        $mute->modx = $this->modx;
        $this->modx->mutes[] = $mute;

        $out = $this->runSnippet('interactions.php', [
            'status' => 1, 'tplTotals' => '@INLINE [[+replies]]/[[+likes]]/[[+shares]] [[+source]]|',
            'tplComment' => '@INLINE [[+author_name]] [[+author_handle]] [[+content]]',
        ]);

        self::assertSame('3/5/1 mastodon|Zoe @zoe@mastodon.social <p>Nice &#91;&#91;!evil&#93;&#93; </p>', $out);
        self::assertSame(1, $this->modx->placeholders['total']);
    }

    public function test_an_unreadable_mastodon_copy_falls_back_to_local(): void
    {
        $this->boot([new Response(503)]);
        $this->addStatus(1, 'cross-posted', 1000);
        $this->crossposted(1);
        $this->reply(1, 1, 'https://remote.example/users/bob', '<p>local reply</p>');

        $out = $this->runSnippet('interactions.php', ['status' => 1, 'tplTotals' => '@INLINE [[+source]]:', 'tplComment' => '@INLINE [[+content]]']);

        self::assertSame('local:<p>local reply</p>', $out);
    }

    public function test_a_followers_only_post_shows_nothing(): void
    {
        $this->boot();
        $this->addStatus(1, 'secret', 1000, 1, 'followers');
        $this->reply(1, 1, 'https://remote.example/users/bob', '<p>reply</p>');

        self::assertSame('', $this->runSnippet('interactions.php', ['status' => 1]));
        self::assertSame(0, $this->modx->placeholders['total']);
    }

    // --- output safety --------------------------------------------------------

    public function test_remote_html_is_reduced_to_the_allowlist(): void
    {
        $html = SnippetOutput::html('<p class="x" onclick="y">Hi <a href="javascript:alert(1)">bad</a> <a href="https://ok.example/">ok</a><img src="x"><style>p{}</style></p>');

        self::assertSame('<p>Hi bad <a href="https://ok.example/" rel="nofollow noopener ugc" target="_blank">ok</a></p>', $html);
        self::assertSame('', SnippetOutput::url('javascript:alert(1)'));
        self::assertSame('&#91;&#91;x&#93;&#93;', SnippetOutput::neutralize('[[x]]'));
    }

    public function test_a_missing_chunk_falls_back_to_the_default_markup(): void
    {
        $this->boot();
        $out = (new SnippetOutput($this->modx))->render('noSuchChunk', ['replies' => 2, 'likes' => 1, 'shares' => 0], PostInteractions::defaultTotalsTpl());

        self::assertStringContainsString('2 replies', $out);
        self::assertNotSame('', PostFeed::defaultTpl());
    }
}

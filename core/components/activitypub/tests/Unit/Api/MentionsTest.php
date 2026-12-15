<?php

namespace MatDave\ActivityPub\Tests\Unit\Api;

use GuzzleHttp\Psr7\Response;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActivity;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeCacheManager;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeResource;
use MatDave\ActivityPub\Tests\Support\Fakes\MagicActor;
use MatDave\ActivityPub\Tests\Support\Fakes\QueryApplyingModx;
use MatDave\ActivityPub\Tests\Support\Http;
use MatDave\ActivityPub\Tests\Support\Keys;
use MatDave\ActivityPub\Tests\Support\RequestLog;
use MatDave\ActivityPub\Utils\ActivityBuilder;
use MatDave\ActivityPub\Utils\Mentions;
use PHPUnit\Framework\TestCase;

/**
 * The mention and hashtag parsing out of outbound content: WebFinger-resolved
 * Mention tags, linked HTML, cc addressing, dedupe, the email/URL/attribute
 * safety guards, the hashtag shapes, the site-url argument, and the builder
 * output for mention-free content byte-identical to the pre-6b shape.
 *
 * Port of the mention sections of tests/ap_phase6b_test.php (2-10) — one
 * test method per old check(), the old label (2.1, 4 <label>, ...) named in
 * a comment on the matching assertion; the safe-text loop is a data
 * provider. Byte-exact JSON stays byte-exact.
 */
final class MentionsTest extends TestCase
{
    private const OWNER = 'https://social.mysite.tld/activitypub/users/alice';
    private const BOB_URI = 'https://remote.example/users/bob';
    private const SITE = 'https://social.mysite.tld/';

    /** The webfinger self link the remote serves for bob. */
    private const SELF_LINK = ['rel' => 'self', 'type' => 'application/activity+json', 'href' => self::BOB_URI];

    /** Fresh builder environment: alice publishes post 7 on resource 42. */
    private static function builderEnv(): QueryApplyingModx
    {
        $modx = new QueryApplyingModx(['site_url' => self::SITE]);
        $modx->cacheManager = new FakeCacheManager();
        $modx->actors[] = self::actor($modx, 'alice', 1);
        $modx->actors[] = self::actor($modx, 'carol', 2);
        $row = new FakeActivity(['id' => 7, 'action' => 'Create', 'type' => 'Note', 'resource' => 42, 'actor' => 1, 'public' => 1, 'createdon' => 500]);
        $row->modx = $modx;
        $modx->activities[] = $row;
        $modx->resources[42] = new FakeResource(['id' => 42, 'pagetitle' => 'P42', 'description' => 'D42', 'publishedon' => 1000, 'editedon' => 2000, 'published' => 1, 'deleted' => 0]);
        return $modx;
    }

    private static function actor(QueryApplyingModx $modx, string $username, int $id): MagicActor
    {
        $keys = Keys::generate();
        $actor = new MagicActor(['id' => $id, 'username' => $username, 'privatekey' => $keys['private'], 'publickey' => $keys['public']]);
        $actor->modx = $modx;
        return $actor;
    }

    /** A 200 jrd+json webfinger response. */
    private static function webfingerResponse(array $links = []): Response
    {
        return new Response(200, ['Content-Type' => 'application/jrd+json'], json_encode([
            'subject' => 'acct:bob@remote.example',
            'links' => $links,
        ]));
    }

    // --- 2. mentions: remote resolution through webfinger -------------------

    /** @return array{0: QueryApplyingModx, 1: Mentions, 2: RequestLog, 3: array} the env with bob's webfinger queued */
    private function webfingerEnv(): array
    {
        $log = new RequestLog();
        $modx = self::builderEnv();
        $mentions = new Mentions($modx, Http::client([self::webfingerResponse([self::SELF_LINK])], $log));
        $out = $mentions->process('<p>hello @bob@remote.example</p>', self::SITE);
        return [$modx, $mentions, $log, $out];
    }

    /** 2.1 */
    public function test_the_mention_is_linked(): void
    {
        [, , , $out] = $this->webfingerEnv();
        self::assertSame('<p>hello <a href="' . self::BOB_URI . '" class="u-url mention">@<span>bob</span></a></p>', $out['content']);
    }

    /** 2.2 */
    public function test_the_mention_tag_shape(): void
    {
        [, , , $out] = $this->webfingerEnv();
        self::assertSame([['type' => 'Mention', 'href' => self::BOB_URI, 'name' => '@bob@remote.example']], $out['tags']);
    }

    /** 2.3 */
    public function test_the_actor_joins_cc(): void
    {
        [, , , $out] = $this->webfingerEnv();
        self::assertSame([self::BOB_URI], $out['cc']);
    }

    /** 2.4 */
    public function test_exactly_one_http_call(): void
    {
        [, , $log] = $this->webfingerEnv();
        self::assertSame(1, count($log->all()));
    }

    /** 2.5 */
    public function test_it_is_the_webfinger_lookup(): void
    {
        [, , $log] = $this->webfingerEnv();
        self::assertSame('https://remote.example/.well-known/webfinger?resource=acct:bob@remote.example', (string)$log->all()[0]->getUri());
    }

    /** 2.6 */
    public function test_webfinger_accept_header(): void
    {
        [, , $log] = $this->webfingerEnv();
        self::assertSame('application/jrd+json', $log->all()[0]->getHeaderLine('Accept'));
    }

    /** 2.7 */
    public function test_no_actor_document_fetch(): void
    {
        [, , $log] = $this->webfingerEnv();
        self::assertSame('GET', (string)$log->all()[0]->getMethod());
    }

    /** 2.8 — the resolved handle is cached: a second look needs no http */
    public function test_both_handles_linked(): void
    {
        [$modx] = $this->webfingerEnv();
        $log2 = new RequestLog();
        $mentions2 = new Mentions($modx, Http::client([], $log2));
        $out2 = $mentions2->process('<p>@bob@remote.example and @bob@remote.example</p>', self::SITE);
        $linked = '<a href="' . self::BOB_URI . '" class="u-url mention">@<span>bob</span></a>';
        self::assertSame('<p>' . $linked . ' and ' . $linked . '</p>', $out2['content']);
    }

    /** 2.9 */
    public function test_one_tag_for_both_handles(): void
    {
        [$modx] = $this->webfingerEnv();
        $log2 = new RequestLog();
        $mentions2 = new Mentions($modx, Http::client([], $log2));
        $out2 = $mentions2->process('<p>@bob@remote.example and @bob@remote.example</p>', self::SITE);
        self::assertSame([['type' => 'Mention', 'href' => self::BOB_URI, 'name' => '@bob@remote.example']], $out2['tags']);
    }

    /** 2.10 */
    public function test_one_cc_entry(): void
    {
        [$modx] = $this->webfingerEnv();
        $log2 = new RequestLog();
        $mentions2 = new Mentions($modx, Http::client([], $log2));
        $out2 = $mentions2->process('<p>@bob@remote.example and @bob@remote.example</p>', self::SITE);
        self::assertSame([self::BOB_URI], $out2['cc']);
    }

    /** 2.11 */
    public function test_the_cache_served_the_second_lookup(): void
    {
        [$modx] = $this->webfingerEnv();
        $log2 = new RequestLog();
        $mentions2 = new Mentions($modx, Http::client([], $log2));
        $mentions2->process('<p>@bob@remote.example and @bob@remote.example</p>', self::SITE);
        self::assertSame(0, count($log2->all()));
    }

    /** 2.12 — a webfinger hit without an activity+json self link does not resolve */
    public function test_no_self_link_leaves_the_text(): void
    {
        [$modx, , , $out] = $this->selflessWebfingerEnv();
        self::assertSame('<p>hey @bob@remote.example</p>', $out['content']);
    }

    /** 2.13 */
    public function test_no_self_link_no_tag(): void
    {
        [, , , $out] = $this->selflessWebfingerEnv();
        self::assertSame([], $out['tags']);
    }

    /** 2.14 */
    public function test_no_self_link_no_cc(): void
    {
        [, , , $out] = $this->selflessWebfingerEnv();
        self::assertSame([], $out['cc']);
    }

    /** 2.15 */
    public function test_the_miss_is_info_logged(): void
    {
        [$modx] = $this->selflessWebfingerEnv();
        self::assertSame(1, $modx->logCount(\MODX\Revolution\modX::LOG_LEVEL_INFO, 'webfinger lookup of bob@remote.example'));
    }

    /** @return array{0: QueryApplyingModx, 1: Mentions, 2: RequestLog, 3: array} the env whose webfinger answer has no self link */
    private function selflessWebfingerEnv(): array
    {
        $log = new RequestLog();
        $modx = self::builderEnv();
        $mentions = new Mentions($modx, Http::client([self::webfingerResponse([
            ['rel' => 'http://webfinger.net/rel/profile-page', 'type' => 'text/html', 'href' => 'https://remote.example/@bob'],
        ])], $log));
        $out = $mentions->process('<p>hey @bob@remote.example</p>', self::SITE);
        return [$modx, $mentions, $log, $out];
    }

    // --- 3. mentions: local resolution ---------------------------------------

    /** @return array{0: QueryApplyingModx, 1: Mentions, 2: RequestLog} the env with an empty client */
    private function localEnv(): array
    {
        $log = new RequestLog();
        $modx = self::builderEnv();
        return [$modx, new Mentions($modx, Http::client([], $log)), $log];
    }

    /** 3.1 */
    public function test_the_local_mention_is_linked_to_the_actor_uri(): void
    {
        [$modx, $mentions] = $this->localEnv();
        $out = $mentions->process('<p>ping @Carol</p>', self::SITE);
        self::assertSame('<p>ping <a href="https://social.mysite.tld/activitypub/users/carol" class="u-url mention">@<span>Carol</span></a></p>', $out['content']);
    }

    /** 3.2 */
    public function test_the_tag_name_carries_the_site_host(): void
    {
        [$modx, $mentions] = $this->localEnv();
        $out = $mentions->process('<p>ping @Carol</p>', self::SITE);
        self::assertSame([['type' => 'Mention', 'href' => 'https://social.mysite.tld/activitypub/users/carol', 'name' => '@Carol@social.mysite.tld']], $out['tags']);
    }

    /** 3.3 */
    public function test_the_local_actor_joins_cc(): void
    {
        [$modx, $mentions] = $this->localEnv();
        $out = $mentions->process('<p>ping @Carol</p>', self::SITE);
        self::assertSame(['https://social.mysite.tld/activitypub/users/carol'], $out['cc']);
    }

    /** 3.4 */
    public function test_local_mentions_cost_no_http(): void
    {
        [$modx, $mentions, $log] = $this->localEnv();
        $mentions->process('<p>ping @Carol</p>', self::SITE);
        self::assertSame(0, count($log->all()));
    }

    /** 3.5 */
    public function test_an_unknown_local_handle_stays_plain(): void
    {
        [$modx, $mentions, $log] = $this->localEnv();
        $out = $mentions->process('<p>yo @nobody</p>', self::SITE);
        self::assertSame('<p>yo @nobody</p>', $out['content']);
    }

    /** 3.6 */
    public function test_unknown_local_no_tag_no_cc(): void
    {
        [$modx, $mentions, $log] = $this->localEnv();
        $out = $mentions->process('<p>yo @nobody</p>', self::SITE);
        self::assertSame([[], []], [$out['tags'], $out['cc']]);
    }

    /** 3.7 */
    public function test_the_local_miss_is_info_logged(): void
    {
        [$modx, $mentions, $log] = $this->localEnv();
        $mentions->process('<p>yo @nobody</p>', self::SITE);
        self::assertSame(1, $modx->logCount(\MODX\Revolution\modX::LOG_LEVEL_INFO, '@nobody does not name a local actor'));
    }

    // --- 4. mentions: text that must never match -------------------------------

    /** 4 <label> + 4 <label> (no tags) */
    #[\PHPUnit\Framework\Attributes\DataProvider('safeTextProvider')]
    public function test_safe_text_stays_plain(string $label, string $html): void
    {
        $modx = self::builderEnv();
        $mentions = new Mentions($modx, Http::client([], new RequestLog()));
        $out = $mentions->process($html, self::SITE);
        self::assertSame($html, $out['content']);
        self::assertSame([], $out['tags']);
    }

    public static function safeTextProvider(): array
    {
        return [
            'an email' => ['an email', '<p>mail bob@example.com now</p>'],
            'an email with dots' => ['an email with dots', '<p>(bob.smith@example.com)</p>'],
            'a handle inside a url' => ['a handle inside a url', '<p>see https://mastodon.social/@bob@remote.example/123 ok</p>'],
            'a handle in an attribute' => ['a handle in an attribute', '<a href="https://x.test/@bob">profile</a>'],
            'a handle inside a link text' => ['a handle inside a link text', '<a href="https://x.test/">hi @bob@remote.example</a>'],
            'a tag in an attribute' => ['a tag in an attribute', '<img alt="#tag here" src="x.png">'],
            'an entity hash' => ['an entity hash', '<p>&#35;tag</p>'],
            'a one-char tag' => ['a one-char tag', '<p>no #a match</p>'],
            'a tag after alnum' => ['a tag after alnum', '<p>foo#bar</p>'],
            'c sharp' => ['c sharp', '<p>I write C# code</p>'],
            'a tag inside a url' => ['a tag inside a url', '<p>open https://social.mysite.tld/#frag here</p>'],
            'a tag in a url query' => ['a tag in a url query', '<p>https://social.mysite.tld/?p=1#frag</p>'],
        ];
    }

    /** 4 — no http for any of them (one shared client) */
    public function test_no_http_for_any_safe_text(): void
    {
        $log = new RequestLog();
        $modx = self::builderEnv();
        $mentions = new Mentions($modx, Http::client([], $log));
        foreach (self::safeTextProvider() as [, $html]) {
            $mentions->process($html, self::SITE);
        }
        self::assertSame(0, count($log->all()));
    }

    // --- 5. mentions: hashtags ---------------------------------------------------

    /** 5.1 */
    public function test_the_hashtag_is_linked(): void
    {
        [$modx, $out] = $this->hashtagEnv('<p>great #café day</p>');
        self::assertSame('<p>great <a href="https://social.mysite.tld?tag=caf%C3%A9" class="hashtag" rel="tag">#<span>café</span></a> day</p>', $out['content']);
    }

    /** 5.2 */
    public function test_the_hashtag_tag_shape(): void
    {
        [$modx, $out] = $this->hashtagEnv('<p>great #café day</p>');
        self::assertSame([['type' => 'Hashtag', 'name' => '#café', 'href' => 'https://social.mysite.tld?tag=café']], $out['tags']);
    }

    /** 5.3 */
    public function test_hashtags_never_touch_cc(): void
    {
        [$modx, $out] = $this->hashtagEnv('<p>great #café day</p>');
        self::assertSame([], $out['cc']);
    }

    /** @return array{0: QueryApplyingModx, 1: array} the processed output of one hashtag text */
    private function hashtagEnv(string $html): array
    {
        $modx = self::builderEnv();
        $mentions = new Mentions($modx, Http::client([], new RequestLog()));
        return [$modx, $mentions->process($html, self::SITE)];
    }

    /** 5.4 */
    public function test_the_tags_of_the_boundaries(): void
    {
        [$modx, $out] = $this->hashtagEnv('#start and mid #sentence and (#paren) and #snake_case, #two#words');
        self::assertSame([
            ['type' => 'Hashtag', 'name' => '#start', 'href' => 'https://social.mysite.tld?tag=start'],
            ['type' => 'Hashtag', 'name' => '#sentence', 'href' => 'https://social.mysite.tld?tag=sentence'],
            ['type' => 'Hashtag', 'name' => '#paren', 'href' => 'https://social.mysite.tld?tag=paren'],
            ['type' => 'Hashtag', 'name' => '#snake_case', 'href' => 'https://social.mysite.tld?tag=snake_case'],
            ['type' => 'Hashtag', 'name' => '#two', 'href' => 'https://social.mysite.tld?tag=two'],
        ], $out['tags']);
    }

    /** 5.5 */
    public function test_same_tag_deduped_case_insensitively(): void
    {
        [$modx, $out] = $this->hashtagEnv('<p>#one and #One and #one</p>');
        self::assertSame([['type' => 'Hashtag', 'name' => '#one', 'href' => 'https://social.mysite.tld?tag=one']], $out['tags']);
    }

    /** 5.6 */
    public function test_tags_keep_their_order_of_appearance(): void
    {
        $log = new RequestLog();
        $modx = self::builderEnv();
        $mentions = new Mentions($modx, Http::client([self::webfingerResponse([self::SELF_LINK])], $log));
        $out = $mentions->process('<p>a #one @bob@remote.example #two b</p>', self::SITE);
        self::assertSame(['#one', '@bob@remote.example', '#two'], array_column($out['tags'], 'name'));
    }

    // --- 6. mentions: the site url argument ----------------------------------------

    /** 6.1 */
    public function test_a_callable_site_url_is_used(): void
    {
        $modx = self::builderEnv();
        $mentions = new Mentions($modx, Http::client([], new RequestLog()));
        $out = $mentions->process('<p>#tag</p>', fn() => 'https://sub.test/dir/');
        self::assertSame([['type' => 'Hashtag', 'name' => '#tag', 'href' => 'https://sub.test/dir?tag=tag']], $out['tags']);
    }

    /** 6.2 */
    public function test_the_link_keeps_the_subdirectory(): void
    {
        $modx = self::builderEnv();
        $mentions = new Mentions($modx, Http::client([], new RequestLog()));
        $out = $mentions->process('<p>#tag</p>', fn() => 'https://sub.test/dir/');
        self::assertSame('<p><a href="https://sub.test/dir?tag=tag" class="hashtag" rel="tag">#<span>tag</span></a></p>', $out['content']);
    }

    /** 6.3 */
    public function test_mention_free_html_is_byte_identical(): void
    {
        $modx = self::builderEnv();
        $mentions = new Mentions($modx, Http::client([], new RequestLog()));
        $out = $mentions->process('<p>plain</p>', self::SITE);
        self::assertSame(['content' => '<p>plain</p>', 'tags' => [], 'cc' => []], $out);
    }

    // --- 7. builder: mention-free output is byte-identical ---------------------------

    /** The builder output for a plain row exactly as it looked before Phase 6b. */
    private static function referenceBuild(FakeActivity $activity, string $owner, QueryApplyingModx $modx): array
    {
        $status = [
            'id' => $owner . '/posts/' . $activity->get('id') . '/activity',
            'type' => $activity->get('action'),
            'actor' => $owner,
            'published' => $activity->formatTime($activity->get('createdon')),
            'to' => ['https://www.w3.org/ns/activitystreams#Public'],
            'cc' => [$owner . '/followers'],
        ];
        if ($activity->get('resource')) {
            $resource = $activity->getOne('Resource');
            if (!empty($resource) && $resource->get('published') && !$resource->get('deleted')) {
                $noteDate = ($activity->get('action') == 'Create') ?
                    $resource->get('publishedon') :
                    $resource->get('editedon');
                $lang = $modx->getOption('cultureKey', [], '');
                $content = $activity->parseContent();
                $object = [
                    'id' => $owner . '/posts/' . $activity->get('id'),
                    'type' => $activity->get('type'),
                    'url' => $modx->makeUrl($activity->get('resource'), $resource->context_key, '', 'full'),
                    'name' => $resource->get('pagetitle'),
                    'summary' => $resource->get('description'),
                    'content' => $content,
                    'published' => $activity->formatTime($noteDate),
                    'sensitive' => $activity->get('sensitive'),
                    // 0.12.1: the object carries the live audience
                    'to' => ['https://www.w3.org/ns/activitystreams#Public'],
                    'cc' => [$owner . '/followers'],
                ];
                if ($lang) {
                    $object['contentMap'] = [$lang => $content];
                }
                if (in_array($activity->get('action'), ['Create', 'Update'], true)) {
                    foreach (['replies', 'likes', 'shares'] as $collection) {
                        $object[$collection] = [
                            'type' => 'Collection',
                            'totalItems' => 0,
                            'first' => $owner . '/posts/' . $activity->get('id') . '/' . $collection,
                        ];
                    }
                }
            } else {
                $object = [
                    'id' => $owner . '/posts/' . $activity->get('id'),
                    'type' => $activity->get('type'),
                    'published' => $activity->formatTime($activity->get('createdon')),
                ];
            }
            $status['object'] = $object;
        }
        return $status;
    }

    /** 7 create */
    public function test_create_activity_identical_to_the_pre_6b_build(): void
    {
        [, $newNoCtx, $row, $modx] = $this->pre6bBuild(['action' => 'Create']);
        self::assertSame(self::referenceBuild($row, self::OWNER, $modx), $newNoCtx);
    }

    /** 7 create */
    public function test_create_context_is_the_builder_constant(): void
    {
        [$new] = $this->pre6bBuild(['action' => 'Create']);
        self::assertSame(ActivityBuilder::CONTEXT, $new['@context']);
    }

    /** 7 create */
    public function test_create_no_tag_key_on_a_plain_object(): void
    {
        [$modx, $row] = $this->plainRowEnv(['action' => 'Create']);
        self::assertFalse(array_key_exists('tag', (new ActivityBuilder($modx))->buildObject($row, self::OWNER)));
    }

    /** 7 update */
    public function test_update_activity_identical_to_the_pre_6b_build(): void
    {
        [, $newNoCtx, $row, $modx] = $this->pre6bBuild(['action' => 'Update']);
        self::assertSame(self::referenceBuild($row, self::OWNER, $modx), $newNoCtx);
    }

    /** 7 update */
    public function test_update_context_is_the_builder_constant(): void
    {
        [$new] = $this->pre6bBuild(['action' => 'Update']);
        self::assertSame(ActivityBuilder::CONTEXT, $new['@context']);
    }

    /** 7 update */
    public function test_update_no_tag_key_on_a_plain_object(): void
    {
        [$modx, $row] = $this->plainRowEnv(['action' => 'Update']);
        self::assertFalse(array_key_exists('tag', (new ActivityBuilder($modx))->buildObject($row, self::OWNER)));
    }

    /** 7 tombstone — the published build of the plain row (reference uses the resource as it is) */
    public function test_tombstone_identical_to_the_pre_6b_build(): void
    {
        $modx = self::builderEnv();
        $row = $modx->activities[0];
        $builder = new ActivityBuilder($modx);
        $new = $builder->buildActivity($row, self::OWNER);
        $newNoCtx = $new;
        unset($newNoCtx['@context']);
        self::assertSame(self::referenceBuild($row, self::OWNER, $modx), $newNoCtx);
    }

    /** 7 tombstone object */
    public function test_tombstone_object_identical_to_the_pre_6b_build(): void
    {
        $modx = self::builderEnv();
        $row = $modx->activities[0];
        $row->data = ['action' => 'Delete', 'type' => 'Tombstone'] + $row->data;
        $modx->resources[42]->data['published'] = 0;
        $builder = new ActivityBuilder($modx);
        $new = $builder->buildActivity($row, self::OWNER);
        $newNoCtx = $new;
        unset($newNoCtx['@context']);
        self::assertSame(self::referenceBuild($row, self::OWNER, $modx), $newNoCtx);
    }

    /** 7 — the live audience replaces the stored to */
    public function test_stored_to_is_not_served(): void
    {
        [$modx, $row] = $this->addressedRowEnv();
        self::assertSame([self::OWNER . '/followers'], (new ActivityBuilder($modx))->buildActivity($row, self::OWNER)['to']);
    }

    /** 7 — the live audience replaces the stored cc */
    public function test_stored_cc_is_not_served(): void
    {
        [$modx, $row] = $this->addressedRowEnv();
        self::assertSame(
            ['https://www.w3.org/ns/activitystreams#Public'],
            (new ActivityBuilder($modx))->buildActivity($row, self::OWNER)['cc'],
        );
    }

    /** @return array{0: array, 1: array, 2: FakeActivity, 3: QueryApplyingModx} the built activity with and without @context of a cultureKey'd row */
    private function pre6bBuild(array $data): array
    {
        [$modx, $row] = $this->plainRowEnv($data);
        $modx->config['cultureKey'] = 'en';
        $new = (new ActivityBuilder($modx))->buildActivity($row, self::OWNER);
        $newNoCtx = $new;
        unset($newNoCtx['@context']);
        return [$new, $newNoCtx, $row, $modx];
    }

    /** @return array{0: QueryApplyingModx, 1: FakeActivity} the plain builder row */
    private function plainRowEnv(array $data): array
    {
        $modx = self::builderEnv();
        $row = $modx->activities[0];
        $row->data = $data + $row->data;
        return [$modx, $row];
    }

    /** @return array{0: QueryApplyingModx, 1: FakeActivity} the row with stored to/cc values */
    private function addressedRowEnv(): array
    {
        $modx = self::builderEnv();
        $row = $modx->activities[0];
        $row->set('to', json_encode(['https://remote.example/bob']));
        $row->set('cc', json_encode(['https://remote.example/bob/followers', 'https://www.w3.org/ns/activitystreams#Public']));
        return [$modx, $row];
    }

    // --- 8. builder: a mention row ----------------------------------------------------

    /** @return array{0: QueryApplyingModx, 1: FakeActivity, 2: ActivityBuilder, 3: RequestLog, 4: array} the mention row with its builder */
    private function mentionRowEnv(): array
    {
        $log = new RequestLog();
        $modx = self::builderEnv();
        $row = $modx->activities[0];
        $row->pinnedContent = '<p>hello @bob@remote.example</p>';
        $builder = new ActivityBuilder($modx, null, new Mentions($modx, Http::client([self::webfingerResponse([self::SELF_LINK])], $log)));
        $doc = $builder->buildActivity($row, self::OWNER);
        return [$modx, $row, $builder, $log, $doc];
    }

    /** 8.1 */
    public function test_the_object_content_is_linked(): void
    {
        [, , , , $doc] = $this->mentionRowEnv();
        self::assertSame('<p>hello <a href="' . self::BOB_URI . '" class="u-url mention">@<span>bob</span></a></p>', $doc['object']['content']);
    }

    /** 8.2 */
    public function test_the_object_carries_the_tag(): void
    {
        [, , , , $doc] = $this->mentionRowEnv();
        self::assertSame([['type' => 'Mention', 'href' => self::BOB_URI, 'name' => '@bob@remote.example']], $doc['object']['tag']);
    }

    /** 8.3 */
    public function test_the_mention_target_joins_the_stored_cc(): void
    {
        [, , , , $doc] = $this->mentionRowEnv();
        self::assertSame([self::OWNER . '/followers', self::BOB_URI], $doc['cc']);
    }

    /** 8.4 */
    public function test_the_stored_to_is_untouched(): void
    {
        [, , , , $doc] = $this->mentionRowEnv();
        self::assertSame(['https://www.w3.org/ns/activitystreams#Public'], $doc['to']);
    }

    /** 8.5 */
    public function test_one_webfinger_call_per_build(): void
    {
        [, , , $log] = $this->mentionRowEnv();
        self::assertSame(1, count($log->all()));
    }

    /** 8.6 */
    public function test_the_object_keeps_its_field_order(): void
    {
        [, , , , $doc] = $this->mentionRowEnv();
        self::assertSame(['id', 'type', 'url', 'name', 'summary', 'content', 'published', 'sensitive'], array_slice(array_keys($doc['object']), 0, 8));
    }

    /** 8.7 */
    public function test_the_tag_is_the_last_object_key(): void
    {
        [, , , , $doc] = $this->mentionRowEnv();
        self::assertSame(['tag'], array_slice(array_keys($doc['object']), -1));
    }

    /** 8.8 — a second build of the same row is stable (outbox item == posts/activity) */
    public function test_a_repeated_build_is_stable(): void
    {
        [$modx, $row, $builder, , $doc] = $this->mentionRowEnv();
        self::assertSame($doc, $builder->buildActivity($row, self::OWNER));
    }

    // --- 9. builder: cc merge with stored values ----------------------------------------

    /** 9.1 the mention joins the live cc without duplication */
    public function test_a_mention_target_is_not_duplicated(): void
    {
        [$doc] = $this->ccMergeEnv([self::BOB_URI]);
        self::assertSame([self::OWNER . '/followers', self::BOB_URI], $doc['cc']);
    }

    /** 9.2 the mention is appended after the live audience cc */
    public function test_the_mention_is_appended_after_the_live_cc(): void
    {
        [$doc] = $this->ccMergeEnv(['https://direct.example/carol', self::OWNER . '/followers']);
        self::assertSame([self::OWNER . '/followers', self::BOB_URI], $doc['cc']);
    }

    /** @return array{0: array} the built activity with the stored cc and a mention row */
    private function ccMergeEnv(array $storedCc): array
    {
        $log = new RequestLog();
        $modx = self::builderEnv();
        $row = $modx->activities[0];
        $row->pinnedContent = '<p>hello @bob@remote.example</p>';
        $row->set('cc', json_encode($storedCc));
        $builder = new ActivityBuilder($modx, null, new Mentions($modx, Http::client([self::webfingerResponse([self::SELF_LINK])], $log)));
        return [$builder->buildActivity($row, self::OWNER)];
    }

    // --- 10. builder: contentMap, hashtags and a mixed row -------------------------------

    /** 10.1 */
    public function test_content_map_carries_the_linked_content(): void
    {
        [$doc] = $this->hashtagRowEnv();
        self::assertSame(
            ['en' => '<p>great <a href="https://social.mysite.tld?tag=caf%C3%A9" class="hashtag" rel="tag">#<span>café</span></a> day</p>'],
            $doc['object']['contentMap'],
        );
    }

    /** 10.2 */
    public function test_the_hashtag_tag_on_the_object(): void
    {
        [$doc] = $this->hashtagRowEnv();
        self::assertSame([['type' => 'Hashtag', 'name' => '#café', 'href' => 'https://social.mysite.tld?tag=café']], $doc['object']['tag']);
    }

    /** 10.3 */
    public function test_hashtags_do_not_change_cc(): void
    {
        [$doc] = $this->hashtagRowEnv();
        self::assertSame([self::OWNER . '/followers'], $doc['cc']);
    }

    /** @return array{0: array} the built activity of a cultureKey'd hashtag row */
    private function hashtagRowEnv(): array
    {
        $modx = self::builderEnv();
        $modx->config['cultureKey'] = 'en';
        $row = $modx->activities[0];
        $row->pinnedContent = '<p>great #café day</p>';
        $builder = new ActivityBuilder($modx, null, new Mentions($modx, Http::client([], new RequestLog())));
        return [$builder->buildActivity($row, self::OWNER)];
    }

    /** 10.4 */
    public function test_tags_in_order_of_appearance(): void
    {
        [$doc] = $this->mixedRowEnv();
        self::assertSame([
            ['type' => 'Mention', 'href' => self::BOB_URI, 'name' => '@bob@remote.example'],
            ['type' => 'Hashtag', 'name' => '#tag', 'href' => 'https://social.mysite.tld?tag=tag'],
        ], $doc['object']['tag']);
    }

    /** 10.5 */
    public function test_the_mixed_cc(): void
    {
        [$doc] = $this->mixedRowEnv();
        self::assertSame([self::OWNER . '/followers', self::BOB_URI], $doc['cc']);
    }

    /** @return array{0: array} the built activity of a mixed mention+hashtag row */
    private function mixedRowEnv(): array
    {
        $log = new RequestLog();
        $modx = self::builderEnv();
        $row = $modx->activities[0];
        $row->pinnedContent = '<p>hi @bob@remote.example #tag</p>';
        $builder = new ActivityBuilder($modx, null, new Mentions($modx, Http::client([self::webfingerResponse([self::SELF_LINK])], $log)));
        return [$builder->buildActivity($row, self::OWNER)];
    }
}

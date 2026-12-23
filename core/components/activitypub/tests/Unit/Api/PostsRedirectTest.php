<?php

namespace MatDave\ActivityPub\Tests\Unit\Api;

use MatDave\ActivityPub\Api\Controllers\Restful;
use GuzzleHttp\Psr7\ServerRequest;
use MatDave\ActivityPub\Api\Configuration;
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Posts\Post;
use MatDave\ActivityPub\Api\Exceptions\RestfulException;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActivity;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeFactory;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeResource;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeResourceData;
use MatDave\ActivityPub\Tests\Support\Fakes\MagicActor;
use MatDave\ActivityPub\Tests\Support\Fakes\QueryApplyingModx;
use MatDave\ActivityPub\Utils\ActivityBuilder;
use MODX\Revolution\modX;
use PHPUnit\Framework\TestCase;

/**
 * The object-endpoint redirect: /users/{alias}/posts/{id} must send a
 * browser a real HTTP 302 to the resource permalink, a remote fetcher the
 * full Note JSON, and nothing anywhere a silent empty 200. The redirect
 * must not route through modx->sendRedirect: the fake modX throws if it
 * does, so reaching the assertions proves the 302 is the response itself.
 *
 * Port of tests/ap_posts_redirect_test.php — one test method per old
 * check(), the old label (1, 2, 3, ...) named in a comment on the matching
 * assertion. Byte-exact JSON stays byte-exact.
 */
final class PostsRedirectTest extends TestCase
{
    private const SITE = 'https://social.mysite.tld';
    private const OWNER = 'https://social.mysite.tld/activitypub/users/alice';
    private const POST_ID = '7';
    private const POST_URI = self::OWNER . '/posts/' . self::POST_ID;
    private const RESOURCE_ID = 42;
    /** A non-default context, so a context mix-up cannot pass as 'web' */
    private const CONTEXT = 'de';
    private const TARGET = self::SITE . '/r' . self::RESOURCE_ID;

    /**
     * A fresh environment: alice and her published resource 42.
     */
    private static function freshModx(): RedirectGuardModx
    {
        $modx = new RedirectGuardModx(['site_url' => self::SITE . '/', 'cultureKey' => 'en']);
        $actor = new MagicActor(['id' => 1, 'username' => 'alice']);
        $actor->modx = $modx;
        $modx->actors[] = $actor;
        $modx->resources[self::RESOURCE_ID] = new FakeResource([
            'id' => self::RESOURCE_ID, 'pagetitle' => 'Hello', 'description' => 'A hello',
            'context_key' => self::CONTEXT,
            'publishedon' => 1700000000, 'editedon' => 1700000100, 'published' => 1, 'deleted' => 0,
        ]);
        return $modx;
    }

    private static function addActivity(QueryApplyingModx $modx): FakeActivity
    {
        $row = new FakeActivity([
            'id' => (int)self::POST_ID, 'action' => 'Create', 'type' => 'Note',
            'resource' => self::RESOURCE_ID, 'actor' => 1, 'public' => 1, 'createdon' => 1700000000,
        ]);
        $row->modx = $modx;
        $modx->activities[] = $row;
        return $row;
    }

    private static function controller(QueryApplyingModx $modx): Post
    {
        return new Post($modx, new FakeFactory(), new Configuration(['base_path_manage' => '/activitypub']));
    }

    private static function postsRequest(string $accept): ServerRequest
    {
        $request = (new ServerRequest('GET', self::POST_URI))
            ->withAttribute('alias', 'alice')
            ->withAttribute('id', self::POST_ID);
        return $accept === '' ? $request : $request->withHeader('Accept', $accept);
    }

    /** The document the controller must send a fetcher, built the same way from the same store */
    private static function expectedJson(QueryApplyingModx $modx, FakeActivity $row, string $owner): string
    {
        $builder = new ActivityBuilder($modx);
        $builder->primeCanonicalIds([$row]);
        $builder->primeResourceTags([$row]);
        $object = $builder->buildObject($row, $owner);
        return json_encode(array_merge(['@context' => ['https://www.w3.org/ns/activitystreams']], $object));
    }

    private static function warnCount(QueryApplyingModx $modx): int
    {
        return count($modx->logsAt(modX::LOG_LEVEL_WARN));
    }

    // --- 1. a browser gets a real 302 to the permalink ------------------------

    public function test_approval_mode_does_not_redirect_a_browser_to_a_live_resource_edit(): void
    {
        $modx = self::freshModx();
        self::addActivity($modx)->set('approved', 1);
        $modx->resources[self::RESOURCE_ID]->set('pagetitle', 'Unreviewed edit');
        $modx->config['activitypub.require_approval'] = true;

        try {
            self::controller($modx)->get(self::postsRequest('text/html'));
            self::fail('A browser must not be redirected to the live edit');
        } catch (RestfulException $e) {
            self::assertSame(404, $e->getStatusCode());
            self::assertSame('private, no-store, must-revalidate', $e->getHeaders()['Cache-Control']);
        }
    }

    /** @return array{0: RedirectGuardModx, 1: \Psr\Http\Message\ResponseInterface} the redirect of a browser request */
    private function redirectEnv(): array
    {
        $modx = self::freshModx();
        self::addActivity($modx);
        $response = self::controller($modx)->get(
            self::postsRequest('text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8'),
        );
        return [$modx, $response];
    }

    /** 1 */
    public function test_the_status_is_302(): void
    {
        [, $response] = $this->redirectEnv();
        self::assertSame(302, $response->getStatusCode());
    }

    /** 1 */
    public function test_the_location_is_the_make_url_target(): void
    {
        [$modx, $response] = $this->redirectEnv();
        self::assertSame(
            $modx->makeUrl(self::RESOURCE_ID, self::CONTEXT, '', 'full'),
            $response->getHeaderLine('Location'),
        );
    }

    /** 1 — makeUrl receives the resource's context_key, not the request context */
    public function test_make_url_receives_the_resource_context_key(): void
    {
        [$modx] = $this->redirectEnv();
        self::assertSame([[self::RESOURCE_ID, self::CONTEXT, '', 'full']], $modx->makeUrlCalls);
    }

    /** 1 — a resource in another context keeps its own context (multi-context permalink) */
    public function test_make_url_follows_the_resource_context(): void
    {
        $modx = self::freshModx();
        $modx->resources[self::RESOURCE_ID]->set('context_key', 'fr');
        self::addActivity($modx);
        self::controller($modx)->get(self::postsRequest('text/html'));
        self::assertSame('fr', $modx->makeUrlCalls[0][1]);
    }

    /** 1 */
    public function test_the_location_is_the_site_permalink(): void
    {
        [, $response] = $this->redirectEnv();
        self::assertSame(self::TARGET, $response->getHeaderLine('Location'));
    }

    /** 1 */
    public function test_the_redirect_is_not_edge_cacheable(): void
    {
        [, $response] = $this->redirectEnv();
        self::assertSame('no-cache, no-store, must-revalidate', $response->getHeaderLine('Cache-Control'));
    }

    /** 1 */
    public function test_the_redirect_carries_vary(): void
    {
        [, $response] = $this->redirectEnv();
        self::assertSame('Accept', $response->getHeaderLine('Vary'));
    }

    /** 1 */
    public function test_the_redirect_body_is_empty(): void
    {
        [, $response] = $this->redirectEnv();
        self::assertSame('', (string)$response->getBody());
    }

    /** 1 */
    public function test_exactly_one_warn_names_the_target(): void
    {
        [$modx] = $this->redirectEnv();
        $warns = array_filter(
            array_map(fn($l) => $l[1], $modx->logsAt(modX::LOG_LEVEL_WARN)),
            fn($msg) => str_contains($msg, self::TARGET),
        );
        self::assertSame(1, count($warns));
    }

    /** 1 — nothing else is logged */
    public function test_nothing_else_is_logged(): void
    {
        [$modx] = $this->redirectEnv();
        self::assertSame(1, count($modx->logs));
    }

    // --- 2. a remote fetcher gets the full Note JSON ---------------------------

    /** @return array{0: RedirectGuardModx, 1: \Psr\Http\Message\ResponseInterface} the JSON of a fetcher request over the hashtag row */
    private function jsonEnv(): array
    {
        $modx = self::freshModx();
        self::addActivity($modx);
        // an ap_resource hashtag row joins the note
        $modx->resourceData[self::RESOURCE_ID] = new FakeResourceData(['resource' => self::RESOURCE_ID, 'hashtags' => '["webdev","php"]']);
        $response = self::controller($modx)->get(self::postsRequest('application/activity+json'));
        return [$modx, $response];
    }

    /** 2 */
    public function test_the_status_is_200(): void
    {
        [, $response] = $this->jsonEnv();
        self::assertSame(200, $response->getStatusCode());
    }

    /** 2 — the body is the builder output, byte-exact */
    public function test_the_body_is_the_builder_output_byte_exact(): void
    {
        [$modx, $response] = $this->jsonEnv();
        self::assertSame(
            self::expectedJson($modx, $modx->activities[0], self::OWNER),
            (string)$response->getBody(),
        );
    }

    /** 2 */
    public function test_the_body_is_one_json_object(): void
    {
        [, $response] = $this->jsonEnv();
        self::assertTrue(is_array(json_decode((string)$response->getBody(), true)));
    }

    /** 2 */
    public function test_the_object_id_is_the_post_uri(): void
    {
        [, $response] = $this->jsonEnv();
        $note = json_decode((string)$response->getBody(), true);
        self::assertSame(self::POST_URI, $note['id']);
    }

    /** 2 */
    public function test_the_object_url_is_the_permalink(): void
    {
        [, $response] = $this->jsonEnv();
        $note = json_decode((string)$response->getBody(), true);
        self::assertSame(self::TARGET, $note['url']);
    }

    /** 2 */
    public function test_the_type_is_the_stored_type(): void
    {
        [, $response] = $this->jsonEnv();
        $note = json_decode((string)$response->getBody(), true);
        self::assertSame('Note', $note['type']);
    }

    /** 2 */
    public function test_the_json_branch_keeps_its_cache_headers(): void
    {
        [, $response] = $this->jsonEnv();
        self::assertSame(Restful::MODERATED_CACHE, $response->getHeaderLine('Cache-Control'));
    }

    /** 2 */
    public function test_the_json_branch_carries_vary(): void
    {
        [, $response] = $this->jsonEnv();
        self::assertSame('Accept', $response->getHeaderLine('Vary'));
    }

    /** 2 */
    public function test_the_content_type_is_activity_json(): void
    {
        [, $response] = $this->jsonEnv();
        self::assertTrue(str_starts_with($response->getHeaderLine('Content-Type'), 'application/activity+json'));
    }

    // --- 3. the Accept gate is PSR-7 and case-insensitive -------------------------

    /** @return array{0: RedirectGuardModx, 1: Post} the section-3 environment */
    private function gateEnv(): array
    {
        $modx = self::freshModx();
        self::addActivity($modx);
        return [$modx, self::controller($modx)];
    }

    /** 3 */
    public function test_uppercase_accept_still_gets_json(): void
    {
        [, $controller] = $this->gateEnv();
        self::assertSame(200, $controller->get(self::postsRequest('APPLICATION/ACTIVITY+JSON'))->getStatusCode());
    }

    /** 3 */
    public function test_ld_json_gets_json(): void
    {
        [, $controller] = $this->gateEnv();
        self::assertSame(200, $controller->get(self::postsRequest('application/ld+json'))->getStatusCode());
    }

    /** 3 */
    public function test_plain_json_gets_json(): void
    {
        [, $controller] = $this->gateEnv();
        self::assertSame(200, $controller->get(self::postsRequest('application/json'))->getStatusCode());
    }

    /** 3 */
    public function test_a_second_accept_line_gets_json(): void
    {
        [, $controller] = $this->gateEnv();
        $multiLine = self::postsRequest('text/html')->withAddedHeader('Accept', 'application/ld+json');
        self::assertSame(200, $controller->get($multiLine)->getStatusCode());
    }

    /** 3 */
    public function test_no_accept_header_redirects(): void
    {
        [, $controller] = $this->gateEnv();
        self::assertSame(302, $controller->get(self::postsRequest(''))->getStatusCode());
    }

    /** 3 */
    public function test_a_wildcard_only_accept_redirects(): void
    {
        [, $controller] = $this->gateEnv();
        self::assertSame(302, $controller->get(self::postsRequest('*/*'))->getStatusCode());
    }

    // --- 4. unknown ids still 404 as JSON errors --------------------------------------

    /** 4 */
    public function test_unknown_id_throws_404(): void
    {
        [$modx] = $this->gateEnv();
        $caught = null;
        try {
            self::controller($modx)->get(
                (new ServerRequest('GET', self::OWNER . '/posts/999'))->withAttribute('alias', 'alice')->withAttribute('id', '999'),
            );
        } catch (RestfulException $e) {
            $caught = $e;
        }
        self::assertSame(404, $caught?->getStatusCode());
    }

    /** 4 */
    public function test_the_404_body_keeps_its_shape(): void
    {
        [$modx] = $this->gateEnv();
        $caught = $this->notFoundOf(
            (new ServerRequest('GET', self::OWNER . '/posts/999'))->withAttribute('alias', 'alice')->withAttribute('id', '999'),
        );
        self::assertSame('404|Not Found', $caught?->getBody()['status'] . '|' . $caught?->getBody()['title']);
    }

    /** 4 */
    public function test_the_404_type_url_is_unchanged(): void
    {
        [$modx] = $this->gateEnv();
        $caught = $this->notFoundOf(
            (new ServerRequest('GET', self::OWNER . '/posts/999'))->withAttribute('alias', 'alice')->withAttribute('id', '999'),
        );
        self::assertSame('https://tools.ietf.org/html/rfc2616#section-10.4.5', $caught?->getBody()['type']);
    }

    /** 4 */
    public function test_unknown_actor_throws_404(): void
    {
        [$modx] = $this->gateEnv();
        $caught = $this->notFoundOf(
            (new ServerRequest('GET', 'https://social.mysite.tld/activitypub/users/bob/posts/7'))->withAttribute('alias', 'bob')->withAttribute('id', self::POST_ID),
        );
        self::assertSame(404, $caught?->getStatusCode());
    }

    /** 4 */
    public function test_unknown_post_throws_404(): void
    {
        [$modx] = $this->gateEnv();
        $caught = $this->notFoundOf(
            (new ServerRequest('GET', self::OWNER . '/posts/8'))->withAttribute('alias', 'alice')->withAttribute('id', '8'),
        );
        self::assertSame(404, $caught?->getStatusCode());
    }

    /** The RestfulException a request throws, null when it does not. */
    private function notFoundOf(ServerRequest $request): ?RestfulException
    {
        [$modx] = $this->gateEnv();
        $caught = null;
        try {
            self::controller($modx)->get($request);
        } catch (RestfulException $e) {
            $caught = $e;
        }
        return $caught;
    }

    // --- 5. no friendly URL is a JSON error, never a blank 200 ---------------------------

    /** 5 */
    public function test_an_empty_make_url_throws_404(): void
    {
        [$modx, $caught] = $this->noFriendlyUrlEnv();
        self::assertSame(404, $caught?->getStatusCode());
    }

    /** 5 */
    public function test_the_error_keeps_the_json_shape(): void
    {
        [$modx, $caught] = $this->noFriendlyUrlEnv();
        self::assertSame('Not Found', $caught?->getBody()['title']);
    }

    /** 5 — no redirect was attempted */
    public function test_no_redirect_was_attempted(): void
    {
        [$modx, $caught] = $this->noFriendlyUrlEnv();
        self::assertSame(0, self::warnCount($modx));
    }

    /** @return array{0: RedirectGuardModx, 1: ?RestfulException} the request over a resource with no friendly URL */
    private function noFriendlyUrlEnv(): array
    {
        $modx = self::freshModx();
        self::addActivity($modx);
        $modx->urls[self::RESOURCE_ID] = '';
        $caught = null;
        try {
            self::controller($modx)->get(self::postsRequest('text/html'));
        } catch (RestfulException $e) {
            $caught = $e;
        }
        return [$modx, $caught];
    }
}

/**
 * The fake modX of the redirect harness: per-id makeUrl overrides and the
 * sendRedirect no-op the FederationResponse pair is behind — sendRedirect
 * THROWS, so reaching the assertions proves the 302 is the response itself
 * and never routes through the neutral response.
 */
final class RedirectGuardModx extends QueryApplyingModx
{
    /** per-id makeUrl overrides, for a resource with no friendly URL */
    public array $urls = [];

    /** every makeUrl call as [id, context, args, scheme] */
    public array $makeUrlCalls = [];

    public function sendRedirect($url, $options = false, $type = '', $responseCode = '')
    {
        throw new \RuntimeException('sendRedirect is a no-op behind FederationResponse: the redirect must be the response itself');
    }

    public function makeUrl($id, $context = '', $args = '', $scheme = -1, array $options = [])
    {
        $id = (int)$id;
        $this->makeUrlCalls[] = [$id, $context, $args, $scheme];
        if (array_key_exists($id, $this->urls)) {
            return $this->urls[$id];
        }
        return "https://social.mysite.tld/r" . $id;
    }
}

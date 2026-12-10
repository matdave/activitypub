<?php

namespace MatDave\ActivityPub\Tests\Unit\Api;

use GuzzleHttp\Psr7\ServerRequest;
use MatDave\ActivityPub\Api\Configuration;
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Outbox;
use MatDave\ActivityPub\Api\Controllers\Restful;
use MatDave\ActivityPub\Api\Controllers\WebFinger\Resource;
use MatDave\ActivityPub\Api\Exceptions\RestfulException;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActivity;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeFactory;
use MatDave\ActivityPub\Tests\Support\Fakes\MagicActor;
use MatDave\ActivityPub\Tests\Support\Fakes\QueryApplyingModx;
use MatDave\ActivityPub\Tests\Support\Keys;
use MatDave\ActivityPub\Utils\ActivityBuilder;
use MatDave\ActivityPub\Utils\FederationRequest;
use MatDave\ActivityPub\Utils\FederationResponse;
use MatDave\ActivityPub\Utils\RequestEnvironment;
use MODX\Revolution\modRequest;
use MODX\Revolution\modResponse;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\Factory\UriFactory;
use Slim\Psr7\Headers;
use Slim\Psr7\Request as SlimRequest;

/**
 * The parameter resolution of Restful::getParams(): query parameters are
 * also parsed out of the raw request URI, so a host that drops the query
 * string before PHP cannot hide ?page or ?resource from the API — with the
 * merge order, the limits and casts, the outbox page branch and the
 * WebFinger resource; the CGI query restore of the front controller over
 * the real slim/psr7 stack; the structural guards on the DI modX factory
 * and the neutral front-end request/response pair; and the
 * stored-hashtag shape rule.
 *
 * Port of tests/ap_params_test.php — one test method per old check(), the
 * old label (1.1, 5.4, ...) named in a comment on the matching assertion.
 */
final class ParamsTest extends TestCase
{
    private const SITE = 'https://social.mysite.tld';
    private const BASE = 'https://social.mysite.tld/activitypub';
    private const OWNER = 'https://social.mysite.tld/activitypub/users/alice';

    /** The PHP superglobals the CGI restore tests mutate. */
    private array $serverBackup = [];

    protected function setUp(): void
    {
        $this->serverBackup = $_SERVER;
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->serverBackup;
    }

    /** A concrete Restful that exposes getParams for direct assertion. */
    private static function paramsController(): Restful
    {
        return new class(self::modx(), new FakeFactory(), self::config()) extends Restful {
            public function params(ServerRequestInterface $request, array $defaultParams = [], array $paramsCast = [], array $paramLimits = []): array
            {
                return $this->getParams($request, $defaultParams, $paramsCast, $paramLimits);
            }
        };
    }

    private static function config(): Configuration
    {
        return new Configuration(['base_path_manage' => '/activitypub']);
    }

    private static function modx(): QueryApplyingModx
    {
        $modx = new QueryApplyingModx(['site_url' => self::SITE . '/']);
        $keys = Keys::generate();
        $actor = new MagicActor(['id' => 1, 'username' => 'alice', 'privatekey' => $keys['private'], 'publickey' => $keys['public']]);
        $actor->modx = $modx;
        $modx->actors[] = $actor;
        return $modx;
    }

    /** A Create row of a resourceless activity renders without any resource,
        the least machinery the page branch needs to carry an item. */
    private static function withActivityRow(QueryApplyingModx $modx): FakeActivity
    {
        $row = new FakeActivity(['id' => 7, 'action' => 'Create', 'type' => 'Note', 'resource' => 0, 'actor' => 1, 'public' => 1, 'createdon' => 500]);
        $row->modx = $modx;
        $modx->activities[] = $row;
        return $row;
    }

    /** The proxied-host shape: the URI still carries the query, PHP's array does not. */
    private static function strippedRequest(string $url): ServerRequest
    {
        return (new ServerRequest('GET', $url))->withQueryParams([]);
    }

    private static function bodyOf($response): array
    {
        return json_decode((string)$response->getBody(), true);
    }

    /** The body between the braces of one method, for the string-level guards. */
    private static function methodBody(string $php, string $method): string
    {
        if (!preg_match("~function {$method}\(.*?\)\s*\{~s", $php, $m)) {
            return '';
        }
        $start = (int)strpos($php, $m[0]) + strlen($m[0]);
        for ($i = $start, $depth = 1; $depth > 0 && $i < strlen($php); $i++) {
            if ($php[$i] === '{') {
                $depth++;
            } elseif ($php[$i] === '}') {
                $depth--;
            }
        }
        return substr($php, $start, $i - $start - 1);
    }

    /** The PSR-7 request slim/psr7 builds from the superglobals. */
    private static function globalsRequest(): SlimRequest
    {
        return new SlimRequest(
            'GET',
            (new UriFactory())->createFromGlobals($_SERVER),
            Headers::createFromGlobals(),
            [],
            $_SERVER,
            (new StreamFactory())->createStream(),
        );
    }

    /** parse_str over the built URI's query — the keys the controllers see. */
    private static function uriQueryKeys(SlimRequest $request): array
    {
        parse_str($request->getUri()->getQuery(), $params);
        return array_keys($params);
    }

    // --- 1. the merge order: defaults < URI query < $_GET < path segment ---

    /** 1.1 */
    public function test_defaults_stand_without_any_query(): void
    {
        self::assertSame(
            ['page' => 1],
            self::paramsController()->params(self::strippedRequest(self::OWNER . '/outbox'), ['page' => 1], ['page' => 'int']),
        );
    }

    /** 1.2 */
    public function test_page_from_the_uri_query_alone(): void
    {
        self::assertSame(
            ['page' => 1],
            self::paramsController()->params(self::strippedRequest(self::OWNER . '/outbox?page=1'), ['page' => 1], ['page' => 'int']),
        );
    }

    /** 1.3 */
    public function test_both_sources_agree_one_value(): void
    {
        $both = (new ServerRequest('GET', self::OWNER . '/outbox?page=1'))->withQueryParams(['page' => '1']);
        self::assertSame(['page' => 1], self::paramsController()->params($both, ['page' => 1], ['page' => 'int']));
    }

    /** 1.4 */
    public function test_get_still_wins_over_the_uri_fallback(): void
    {
        $disagree = (new ServerRequest('GET', self::OWNER . '/outbox?page=1'))->withQueryParams(['page' => '2']);
        self::assertSame(['page' => 2], self::paramsController()->params($disagree, ['page' => 1], ['page' => 'int']));
    }

    /** 1.5 */
    public function test_a_path_segment_overrides_both(): void
    {
        $disagree = (new ServerRequest('GET', self::OWNER . '/outbox?page=1'))->withQueryParams(['page' => '2']);
        self::assertSame(['page' => 3], self::paramsController()->params($disagree->withAttribute('params', 'page:3'), ['page' => 1], ['page' => 'int']));
    }

    /** 1.6 */
    public function test_the_uri_query_only_fills_what_it_carries(): void
    {
        $mixed = self::strippedRequest(self::OWNER . '/posts?limit=5');
        self::assertSame(
            ['page' => 1, 'limit' => 5],
            self::paramsController()->params($mixed, ['page' => 1, 'limit' => 0], ['page' => 'int', 'limit' => 'int']),
        );
    }

    // --- 2. limits and casts behave the same on the URI source --------------

    /** 2.1 */
    public function test_a_min_limit_still_rejects_the_uri_page(): void
    {
        $uriOnly = self::strippedRequest(self::OWNER . '/outbox?page=1');
        try {
            self::paramsController()->params($uriOnly, ['page' => 1], ['page' => 'int'], ['page' => ['min' => 2]]);
            self::fail('RestfulException not thrown');
        } catch (RestfulException $e) {
            self::assertSame(400, $e->getStatusCode());
        }
    }

    /** 2.2 */
    public function test_a_max_limit_still_rejects_the_uri_page(): void
    {
        $uriOnly = self::strippedRequest(self::OWNER . '/outbox?page=1');
        try {
            self::paramsController()->params($uriOnly, ['page' => 1], ['page' => 'int'], ['page' => ['max' => 0]]);
            self::fail('RestfulException not thrown');
        } catch (RestfulException $e) {
            self::assertSame(400, $e->getStatusCode());
        }
    }

    /** 2.3 */
    public function test_a_broken_cast_is_still_a_500(): void
    {
        $uriOnly = self::strippedRequest(self::OWNER . '/outbox?page=1');
        try {
            self::paramsController()->params($uriOnly, [], ['page' => 'nonsense']);
            self::fail('RestfulException not thrown');
        } catch (RestfulException $e) {
            self::assertSame(500, $e->getStatusCode());
        }
    }

    // --- 3. the outbox pages from the URI query alone ------------------------

    /** @return array{0: QueryApplyingModx, 1: Outbox} the outbox over a resourceless Create row */
    private static function outboxEnv(): array
    {
        $modx = self::modx();
        self::withActivityRow($modx);
        return [$modx, new Outbox($modx, new FakeFactory(), self::config())];
    }

    /** 3.1 */
    public function test_the_base_collection_without_any_query(): void
    {
        [, $outbox] = self::outboxEnv();
        $base = self::bodyOf($outbox->get(self::strippedRequest(self::OWNER . '/outbox')->withAttribute('alias', 'alice')));
        self::assertSame(['OrderedCollection', self::OWNER . '/outbox', self::OWNER . '/outbox?page=1'], [$base['type'], $base['id'], $base['first']]);
    }

    /** 3.2 */
    public function test_the_uri_page_takes_the_page_branch(): void
    {
        [, $outbox] = self::outboxEnv();
        $pageBody = self::bodyOf($outbox->get(self::strippedRequest(self::OWNER . '/outbox?page=1')->withAttribute('alias', 'alice')));
        self::assertSame('OrderedCollectionPage', $pageBody['type']);
    }

    /** 3.2 */
    public function test_the_page_id_carries_the_page(): void
    {
        [, $outbox] = self::outboxEnv();
        $pageBody = self::bodyOf($outbox->get(self::strippedRequest(self::OWNER . '/outbox?page=1')->withAttribute('alias', 'alice')));
        self::assertSame(self::OWNER . '/outbox?page=1', $pageBody['id']);
    }

    /** 3.2 */
    public function test_the_page_belongs_to_the_collection(): void
    {
        [, $outbox] = self::outboxEnv();
        $pageBody = self::bodyOf($outbox->get(self::strippedRequest(self::OWNER . '/outbox?page=1')->withAttribute('alias', 'alice')));
        self::assertSame(self::OWNER . '/outbox', $pageBody['partOf']);
    }

    /** 3.2 — the page item shape (byte-exact) */
    public function test_the_page_item_shape(): void
    {
        [, $outbox] = self::outboxEnv();
        $pageBody = self::bodyOf($outbox->get(self::strippedRequest(self::OWNER . '/outbox?page=1')->withAttribute('alias', 'alice')));
        self::assertSame([
            '@context' => ActivityBuilder::CONTEXT,
            'id' => self::OWNER . '/posts/7/activity',
            'type' => 'Create',
            'actor' => self::OWNER,
            'published' => 'ISO(500)',
            'to' => ['https://www.w3.org/ns/activitystreams#Public'],
            'cc' => [self::OWNER . '/followers'],
        ], $pageBody['orderedItems'][0]);
    }

    /** 3.3 */
    public function test_the_same_page_when_get_is_populated_too(): void
    {
        [, $outbox] = self::outboxEnv();
        $pageBody = self::bodyOf($outbox->get(self::strippedRequest(self::OWNER . '/outbox?page=1')->withAttribute('alias', 'alice')));
        $bothBody = self::bodyOf($outbox->get((new ServerRequest('GET', self::OWNER . '/outbox?page=1'))->withQueryParams(['page' => '1'])->withAttribute('alias', 'alice')));
        self::assertSame($bothBody, $pageBody);
    }

    /** 3.4 */
    public function test_the_path_segment_still_pages_to_2(): void
    {
        [, $outbox] = self::outboxEnv();
        $segmentBody = self::bodyOf($outbox->get(
            (new ServerRequest('GET', self::OWNER . '/outbox?page=1'))
                ->withQueryParams(['page' => '1'])
                ->withAttribute('alias', 'alice')
                ->withAttribute('params', 'page:2'),
        ));
        self::assertSame(['OrderedCollectionPage', self::OWNER . '/outbox?page=2'], [$segmentBody['type'], $segmentBody['id']]);
    }

    /** 3.4 */
    public function test_the_page_2_prev_link(): void
    {
        [, $outbox] = self::outboxEnv();
        $segmentBody = self::bodyOf($outbox->get(
            (new ServerRequest('GET', self::OWNER . '/outbox?page=1'))
                ->withQueryParams(['page' => '1'])
                ->withAttribute('alias', 'alice')
                ->withAttribute('params', 'page:2'),
        ));
        self::assertSame(self::OWNER . '/outbox?page=1', $segmentBody['prev']);
    }

    // --- 4. WebFinger resolves the resource from the URI query ------------------

    /** 4.1 */
    public function test_the_resource_resolves_without_a_400(): void
    {
        $wf = new Resource(self::modx(), new FakeFactory(), self::config());
        $acct = 'acct:alice@social.mysite.tld';
        try {
            $body = self::bodyOf($wf->get(self::strippedRequest(self::BASE . '/webfinger?resource=' . $acct)));
            self::assertSame($acct, $body['subject']);
        } catch (RestfulException $e) {
            self::fail('the resource did not resolve: ' . $e->getStatusCode());
        }
    }

    /** 4.1 */
    public function test_the_alias_points_at_the_actor(): void
    {
        $wf = new Resource(self::modx(), new FakeFactory(), self::config());
        $acct = 'acct:alice@social.mysite.tld';
        $body = self::bodyOf($wf->get(self::strippedRequest(self::BASE . '/webfinger?resource=' . $acct)));
        self::assertSame([self::BASE . '/users/alice'], $body['aliases']);
    }

    /** 4.1 */
    public function test_the_self_link(): void
    {
        $wf = new Resource(self::modx(), new FakeFactory(), self::config());
        $acct = 'acct:alice@social.mysite.tld';
        $body = self::bodyOf($wf->get(self::strippedRequest(self::BASE . '/webfinger?resource=' . $acct)));
        self::assertSame(['rel' => 'self', 'type' => 'application/activity+json', 'href' => self::BASE . '/users/alice'], $body['links'][0]);
    }

    /** 4.1 */
    public function test_the_subscribe_template(): void
    {
        $wf = new Resource(self::modx(), new FakeFactory(), self::config());
        $acct = 'acct:alice@social.mysite.tld';
        $body = self::bodyOf($wf->get(self::strippedRequest(self::BASE . '/webfinger?resource=' . $acct)));
        self::assertSame(self::BASE . '/authorize_interactions?uri={uri}', $body['links'][1]['template']);
    }

    /** 4.2 */
    public function test_the_same_jrd_when_get_is_populated_too(): void
    {
        $wf = new Resource(self::modx(), new FakeFactory(), self::config());
        $acct = 'acct:alice@social.mysite.tld';
        $body = self::bodyOf($wf->get(self::strippedRequest(self::BASE . '/webfinger?resource=' . $acct)));
        $bothWf = self::bodyOf($wf->get((new ServerRequest('GET', self::BASE . '/webfinger?resource=' . $acct))->withQueryParams(['resource' => $acct])));
        self::assertSame($bothWf, $body);
    }

    /** 4.3 */
    public function test_an_empty_resource_still_400s(): void
    {
        $wf = new Resource(self::modx(), new FakeFactory(), self::config());
        try {
            $wf->get(self::strippedRequest(self::BASE . '/webfinger?resource='));
            self::fail('RestfulException not thrown');
        } catch (RestfulException $e) {
            self::assertSame([400, 'Resource is required'], [$e->getStatusCode(), $e->getBody()['error']]);
        }
    }

    /** 4.4 */
    public function test_an_unknown_actor_still_404s(): void
    {
        $wf = new Resource(self::modx(), new FakeFactory(), self::config());
        try {
            $wf->get(self::strippedRequest(self::BASE . '/webfinger?resource=acct:ghost@social.mysite.tld'));
            self::fail('RestfulException not thrown');
        } catch (RestfulException $e) {
            self::assertSame([404, 'Actor not found'], [$e->getStatusCode(), $e->getBody()['error']]);
        }
    }

    // --- 5. the front controller restores QUERY_STRING from REQUEST_URI ------------

    private const CLEAN_URI = self::OWNER . '/outbox?page=1&activitypub_debug=1';
    private const CLEAN_QUERY = 'page=1&activitypub_debug=1';
    /** what protect() sees on a live install: the FURL query rebuilt with q= first */
    private const MANGLED_SINGLE = 'q=/activitypub/users/alice/outbox&amp;page=1&amp;activitypub_debug=1';
    private const MANGLED_DOUBLE = 'q=/activitypub/users/alice/outbox&amp;amp;page=1&amp;amp;activitypub_debug=1';

    /** 5.1 */
    public function test_the_single_encoded_query_is_restored_verbatim(): void
    {
        $_SERVER['REQUEST_URI'] = self::CLEAN_URI;
        $_SERVER['QUERY_STRING'] = self::MANGLED_SINGLE;
        RequestEnvironment::restoreQueryString();
        self::assertSame(self::CLEAN_QUERY, $_SERVER['QUERY_STRING']);
    }

    /** 5.2 */
    public function test_the_double_encoded_query_is_restored_verbatim_too(): void
    {
        $_SERVER['REQUEST_URI'] = self::CLEAN_URI;
        $_SERVER['QUERY_STRING'] = self::MANGLED_DOUBLE;
        RequestEnvironment::restoreQueryString();
        self::assertSame(self::CLEAN_QUERY, $_SERVER['QUERY_STRING']);
    }

    /** 5.3 */
    public function test_a_request_uri_without_a_query_leaves_query_string_alone(): void
    {
        $_SERVER['QUERY_STRING'] = self::MANGLED_SINGLE;
        $_SERVER['REQUEST_URI'] = self::OWNER . '/outbox';
        RequestEnvironment::restoreQueryString();
        self::assertSame(self::MANGLED_SINGLE, $_SERVER['QUERY_STRING']);
    }

    /** 5.4 — end to end: the request Slim builds from the mutated superglobals */
    public function test_without_the_restore_page_arrives_as_amp_page(): void
    {
        $_SERVER['REQUEST_URI'] = self::CLEAN_URI;
        $_SERVER['QUERY_STRING'] = self::MANGLED_SINGLE;
        self::assertSame(['q', 'amp;page', 'amp;activitypub_debug'], self::uriQueryKeys(self::globalsRequest()));
    }

    /** 5.5 */
    public function test_the_restored_request_parses_clean_keys(): void
    {
        $_SERVER['REQUEST_URI'] = self::CLEAN_URI;
        $_SERVER['QUERY_STRING'] = self::MANGLED_SINGLE;
        RequestEnvironment::restoreQueryString();
        self::assertSame(['page', 'activitypub_debug'], self::uriQueryKeys(self::globalsRequest()));
    }

    /** 5.6 */
    public function test_the_double_encoded_variant_ends_clean_the_same_way(): void
    {
        $_SERVER['REQUEST_URI'] = self::CLEAN_URI;
        $_SERVER['QUERY_STRING'] = self::MANGLED_DOUBLE;
        RequestEnvironment::restoreQueryString();
        self::assertSame(['page', 'activitypub_debug'], self::uriQueryKeys(self::globalsRequest()));
    }

    /** 5.7 */
    public function test_get_query_params_reads_the_restored_values(): void
    {
        $_SERVER['REQUEST_URI'] = self::CLEAN_URI;
        $_SERVER['QUERY_STRING'] = self::MANGLED_DOUBLE;
        RequestEnvironment::restoreQueryString();
        self::assertSame(['page' => '1', 'activitypub_debug' => '1'], self::globalsRequest()->getQueryParams());
    }

    /** 5.8 */
    public function test_get_params_pages_from_the_restored_query(): void
    {
        $_SERVER['REQUEST_URI'] = self::CLEAN_URI;
        $_SERVER['QUERY_STRING'] = self::MANGLED_DOUBLE;
        RequestEnvironment::restoreQueryString();
        self::assertSame(
            ['page' => 1, 'activitypub_debug' => '1'],
            self::paramsController()->params(self::globalsRequest(), ['page' => 1], ['page' => 'int']),
        );
    }

    // --- 6. the DI modX carries a request service -----------------------------------

    /** 6.1 — a fake modX cannot execute the factory, so the guard is structural */
    public function test_the_di_modx_factory_builds_the_request_service_after_initialize(): void
    {
        $dependencies = (string)file_get_contents(dirname(__DIR__, 3) . '/config/dependencies.php');
        preg_match("~modX::class => function \(ContainerInterface \\\$c\) \{(.*?)\},~s", $dependencies, $mFactory);
        $factoryBody = $mFactory[1] ?? '';
        self::assertSame([1, 1, 1], [
            preg_match("~\\\$modx->initialize\('web'\);~", $factoryBody),
            preg_match("~\\\$modx->getRequest\(\);~", $factoryBody),
            preg_match("~\\\$modx->initialize\('web'\);.*\\\$modx->getRequest\(\);~s", $factoryBody),
        ]);
    }

    // --- 7. the neutral front-end request/response of the API -------------------------

    /** 7.1 — parsed site content renders through the full MODX parser in the API
        context; the DI modX carries a modRequest/modResponse pair with the
        redirect and cache behaviors neutralized (structural checks, the fake
        modX cannot run the real parser) */
    public function test_the_neutral_pair_exists_and_extends_the_modx_front_end_pair(): void
    {
        self::assertSame([true, true], [
            is_a(FederationRequest::class, modRequest::class, true),
            is_a(FederationResponse::class, modResponse::class, true),
        ]);
    }

    /** 7.2 — the neutral behaviors answer without touching the API request */
    public function test_the_neutral_behaviors_answer_without_touching_the_api_request(): void
    {
        $neutral = fn(string $class) => (new \ReflectionClass($class))->newInstanceWithoutConstructor();
        $request = $neutral(FederationRequest::class);
        $response = $neutral(FederationResponse::class);
        self::assertSame([[], [], null, null, true], [
            $request->getHeaders(),
            $request->getHeaders(true),
            $response->outputContent(),
            $response->sendRedirect('https://social.mysite.tld/other'),
            $response->checkPreview(),
        ]);
    }

    /** 7.3 */
    public function test_the_neutral_response_carries_no_http_layer_and_no_terminal_call(): void
    {
        $responsePhp = (string)file_get_contents(dirname(__DIR__, 3) . '/src/Utils/FederationResponse.php');
        self::assertSame([false, false, false, false], [
            str_contains(self::methodBody($responsePhp, 'outputContent'), 'header('),
            str_contains(self::methodBody($responsePhp, 'outputContent'), 'exit'),
            str_contains(self::methodBody($responsePhp, 'sendRedirect'), 'header('),
            str_contains(self::methodBody($responsePhp, 'sendRedirect'), 'exit'),
        ]);
    }

    /** 7.4 */
    public function test_the_di_modx_is_wired_with_the_neutral_pair_after_get_request(): void
    {
        $dependencies = (string)file_get_contents(dirname(__DIR__, 3) . '/config/dependencies.php');
        self::assertSame([true, true, true, true], [
            strpos($dependencies, 'FederationRequest', (int)strpos($dependencies, '$modx->getRequest();')) !== false,
            strpos($dependencies, 'FederationResponse', (int)strpos($dependencies, '$modx->getRequest();')) !== false,
            str_contains($dependencies, '$modx->request = new FederationRequest($modx);'),
            str_contains($dependencies, '$modx->response = new FederationResponse($modx);'),
        ]);
    }

    // --- 8. the stored-hashtag shape rule ------------------------------------------------

    /** 8.1 */
    public function test_a_stray_punctuation_tail_is_trimmed_off(): void
    {
        self::assertSame(['webdev'], ActivityBuilder::parseHashtags('webdev.'));
    }

    /** 8.2 */
    public function test_the_forgiveness_trims_both_ends_quotes_included(): void
    {
        self::assertSame(['webdev'], ActivityBuilder::parseHashtags('"webdev?"'));
    }

    /** 8.3 */
    public function test_hyphens_pass_inside_never_at_the_ends_or_doubled(): void
    {
        self::assertSame(['web-dev'], ActivityBuilder::parseHashtags('web-dev, -nope, nope-, no--pe'));
    }

    /** 8.4 */
    public function test_space_input_still_rejects_the_whole_entry(): void
    {
        self::assertSame([], ActivityBuilder::parseHashtags('#AI #WebDev'));
    }

    /** 8.5 */
    public function test_symbols_and_internal_punctuation_are_dropped_not_repaired(): void
    {
        self::assertSame([], ActivityBuilder::parseHashtags('foo.bar, $money'));
    }

    /** 8.6 */
    public function test_unicode_letters_pass_the_shape(): void
    {
        self::assertSame(['Ärger', '日本'], ActivityBuilder::parseHashtags('Ärger, 日本'));
    }

    /** 8.7 */
    public function test_a_single_character_is_a_stored_tag_too(): void
    {
        self::assertSame(['a'], ActivityBuilder::parseHashtags('a'));
    }

    /** 8.8 */
    public function test_the_dedupe_stays_case_insensitive_and_case_preserving(): void
    {
        self::assertSame(['WebDev'], ActivityBuilder::parseHashtags('WebDev,webdev,WEBDEV'));
    }

    /** 8.9 */
    public function test_the_length_cut_never_leaves_a_trailing_hyphen(): void
    {
        self::assertSame([str_repeat('w', 99)], ActivityBuilder::parseHashtags(str_repeat('w', 99) . '-x'));
    }

    /** 8.10 — the carried-over "webdev." row is inert at read time */
    public function test_the_carried_over_webdev_row_is_inert_at_read_time(): void
    {
        self::assertSame([], ActivityBuilder::decodeTags('["webdev."]'));
    }

    /** 8.11 */
    public function test_valid_shapes_survive_the_read_filter_verbatim(): void
    {
        self::assertSame(['web-dev', '日本', 'a'], ActivityBuilder::decodeTags('["web-dev", "日本", "a"]'));
    }

    /** 8.12 */
    public function test_non_string_and_malformed_entries_filter_out_with_the_invalid_shapes(): void
    {
        self::assertSame(['web'], ActivityBuilder::decodeTags('["web", "web.dev", 3, null]'));
    }

    /** 8.13 */
    public function test_a_broken_store_still_reads_empty(): void
    {
        self::assertSame([], ActivityBuilder::decodeTags('not-json[['));
    }
}

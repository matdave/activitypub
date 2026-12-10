<?php

namespace MatDave\ActivityPub\Tests\Unit\Api;

use MatDave\ActivityPub\Tests\Support\FakeModx;
use MatDave\ActivityPub\Tests\Support\Keys;
use MatDave\ActivityPub\Tests\Support\PluginEvent;
use MatDave\ActivityPub\Utils\RequestEnvironment;
use MatDave\ActivityPub\Utils\Signatures\MessageVerifier;
use MODX\Revolution\modX;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\Request as SlimRequest;

/**
 * The FURL q pollution of the signed request target: the live
 * construction (REQUEST_URI = path + ?q=<alias>) rebuilt over the real
 * slim/psr7 stack fails MessageVerifier::verify() for a Mastodon-style POST
 * signed over (request-target) host date digest content-type WITHOUT the
 * query, and RequestEnvironment::stripInternalParameter() repairs it while
 * leaving $_GET['q'] and every legitimate parameter intact.
 *
 * Port of tests/ap_signature_uri_test.php — one test method per old
 * check(), the old label (1.1, 1.2, ...) named in a comment on the matching
 * assertion. The superglobals are per-test snapshots, since the request
 * construction reads them.
 */
final class SignatureUriTest extends TestCase
{
    private const SITE = 'https://social.mysite.tld';
    private const INBOX = '/activitypub/users/matdave/inbox';
    private const BOB = 'https://mastodon.social/users/bob';
    private const BOB_KEY_ID = self::BOB . '#main-key';
    private const POLLUTED_INBOX_URI = self::INBOX . '?q=activitypub/users/matdave/inbox';

    private array $serverBackup;
    private array $getBackup;
    private array $requestBackup;

    protected function setUp(): void
    {
        $this->serverBackup = $_SERVER;
        $this->getBackup = $_GET;
        $this->requestBackup = $_REQUEST;
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->serverBackup;
        $_GET = $this->getBackup;
        $_REQUEST = $this->requestBackup;
    }

    private static function verifier(): MessageVerifier
    {
        return new MessageVerifier(new FakeModx());
    }

    private static function followBody(): string
    {
        return (string)json_encode([
            '@context' => 'https://www.w3.org/ns/activitystreams',
            'id' => self::BOB . '#follows/1',
            'type' => 'Follow',
            'actor' => self::BOB,
            'object' => self::SITE . '/activitypub/users/matdave',
        ]);
    }

    /** The superglobals of the live inbox POST, as the WARN logs showed them. */
    private static function pollutedInboxGlobals(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['HTTP_HOST'] = 'social.mysite.tld';
        $_SERVER['HTTP_CONTENT_TYPE'] = 'application/activity+json';
        $_SERVER['REQUEST_URI'] = self::POLLUTED_INBOX_URI;
        $_SERVER['QUERY_STRING'] = 'q=activitypub/users/matdave/inbox';
        $_GET = ['q' => 'activitypub/users/matdave/inbox'];
        $_REQUEST = ['q' => 'activitypub/users/matdave/inbox'];
    }

    /** The request Slim builds: ServerRequestFactory::createFromGlobals. */
    private static function requestFromGlobals(string $body): SlimRequest
    {
        return ServerRequestFactory::createFromGlobals()
            ->withBody((new StreamFactory())->createStream($body));
    }

    /** The signature a remote server puts on the wire: target without a query. */
    private static function signLikeMastodon(SlimRequest $request, array $keys): SlimRequest
    {
        $digest = 'sha-256=' . base64_encode(hash('sha256', (string)$request->getBody(), true));
        // RFC 7231 date, spelled out: DATE_RFC7231 is deprecated since PHP 8.5
        $date = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('D, d M Y H:i:s') . ' GMT';
        $request = $request
            ->withHeader('Digest', $digest)
            ->withHeader('Date', $date);
        $lines = [
            // the request target the sender sent — the path, never a query
            '(request-target): post ' . $request->getUri()->getPath(),
            'host: ' . $request->getHeaderLine('host'),
            'date: ' . $request->getHeaderLine('date'),
            'digest: ' . $digest,
            'content-type: ' . $request->getHeaderLine('content-type'),
        ];
        openssl_sign(implode("\n", $lines), $signature, $keys['private'], OPENSSL_ALGO_SHA256);
        return $request->withHeader('Signature',
            'keyId="' . self::BOB_KEY_ID . '",algorithm="rsa-sha256",'
            . 'headers="(request-target) host date digest content-type",'
            . 'signature="' . base64_encode($signature) . '"');
    }

    // --- 1. the live construction: the FURL q pollutes the signed target ---

    /** 1.1 */
    public function test_the_rebuilt_uri_query_is_the_furl_q(): void
    {
        self::pollutedInboxGlobals();
        $request = self::requestFromGlobals(self::followBody());
        self::assertSame('q=activitypub/users/matdave/inbox', $request->getUri()->getQuery());
    }

    /** 1.2 */
    public function test_the_rebuilt_request_target(): void
    {
        self::pollutedInboxGlobals();
        $request = self::requestFromGlobals(self::followBody());
        self::assertSame(self::INBOX . '?q=activitypub/users/matdave/inbox', $request->getRequestTarget());
    }

    /** 1.3 — verification fails on the polluted URI (the live bug) */
    public function test_verification_fails_on_the_polluted_uri(): void
    {
        $bobKeys = Keys::generate();
        self::pollutedInboxGlobals();
        $signed = self::signLikeMastodon(self::requestFromGlobals(self::followBody()), $bobKeys);
        self::assertFalse(self::verifier()->verify($signed, $bobKeys['public']));
    }

    /** 1.4 — the WARN names the polluted signing string the site logged */
    public function test_the_warn_names_the_polluted_signing_string(): void
    {
        $bobKeys = Keys::generate();
        $modx = new FakeModx();
        self::pollutedInboxGlobals();
        $signed = self::signLikeMastodon(self::requestFromGlobals(self::followBody()), $bobKeys);
        (new MessageVerifier($modx))->verify($signed, $bobKeys['public']);
        $warn = end($modx->logs);
        self::assertTrue(str_contains((string)($warn[1] ?? ''), 'post ' . self::POLLUTED_INBOX_URI));
    }

    /** 1.5 — after the strip (plugin then front controller restore) */
    public function test_request_uri_is_the_clean_inbox_path(): void
    {
        self::pollutedInboxGlobals();
        RequestEnvironment::stripInternalParameter('q');
        RequestEnvironment::restoreQueryString();
        self::assertSame(self::INBOX, $_SERVER['REQUEST_URI']);
    }

    /** 1.6 — QUERY_STRING carries no q either (slim/psr7 prefers it) */
    public function test_query_string_carries_no_q(): void
    {
        self::pollutedInboxGlobals();
        RequestEnvironment::stripInternalParameter('q');
        RequestEnvironment::restoreQueryString();
        self::assertSame('', $_SERVER['QUERY_STRING']);
    }

    /** 1.7 — $_GET['q'] survives for the MODX shutdown */
    public function test_get_q_survives_for_the_modx_shutdown(): void
    {
        self::pollutedInboxGlobals();
        RequestEnvironment::stripInternalParameter('q');
        RequestEnvironment::restoreQueryString();
        self::assertSame('activitypub/users/matdave/inbox', $_GET['q']);
    }

    /** 1.8 */
    public function test_the_rebuilt_target_is_the_one_mastodon_signed(): void
    {
        self::pollutedInboxGlobals();
        RequestEnvironment::stripInternalParameter('q');
        RequestEnvironment::restoreQueryString();
        $request = self::requestFromGlobals(self::followBody());
        self::assertSame(self::INBOX, $request->getRequestTarget());
    }

    /** 1.9 — MessageVerifier accepts the signed POST */
    public function test_message_verifier_accepts_the_signed_post(): void
    {
        $bobKeys = Keys::generate();
        self::pollutedInboxGlobals();
        RequestEnvironment::stripInternalParameter('q');
        RequestEnvironment::restoreQueryString();
        $signed = self::signLikeMastodon(self::requestFromGlobals(self::followBody()), $bobKeys);
        self::assertTrue(self::verifier()->verify($signed, $bobKeys['public']));
    }

    /** 1.10 — no new WARN after the fix */
    public function test_no_new_warn_after_the_fix(): void
    {
        $bobKeys = Keys::generate();
        $modx = new FakeModx();
        self::pollutedInboxGlobals();
        $signed = self::signLikeMastodon(self::requestFromGlobals(self::followBody()), $bobKeys);
        (new MessageVerifier($modx))->verify($signed, $bobKeys['public']);
        RequestEnvironment::stripInternalParameter('q');
        RequestEnvironment::restoreQueryString();
        $signed = self::signLikeMastodon(self::requestFromGlobals(self::followBody()), $bobKeys);
        (new MessageVerifier($modx))->verify($signed, $bobKeys['public']);
        self::assertSame(1, $modx->logCount(modX::LOG_LEVEL_WARN, 'signature check failed'));
    }

    /** 1.11 — a foreign key still fails */
    public function test_a_foreign_key_still_fails(): void
    {
        $bobKeys = Keys::generate();
        $trudyKeys = Keys::generate();
        self::pollutedInboxGlobals();
        RequestEnvironment::stripInternalParameter('q');
        RequestEnvironment::restoreQueryString();
        $signed = self::signLikeMastodon(self::requestFromGlobals(self::followBody()), $bobKeys);
        self::assertFalse(self::verifier()->verify($signed, $trudyKeys['public']));
    }

    // --- 2. a legitimate parameter survives the strip byte for byte -------

    /** The webfinger GET through the same rewrite: q first, resource after. */
    private static function webfingerGlobals(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/.well-known/webfinger?q=.well-known/webfinger&resource=acct:alice%40social.mysite.tld';
        $_SERVER['QUERY_STRING'] = 'q=.well-known/webfinger&resource=acct:alice%40social.mysite.tld';
    }

    /** 2.1 — the resource param keeps its place and encoding */
    public function test_the_resource_param_keeps_its_place_and_encoding(): void
    {
        self::webfingerGlobals();
        RequestEnvironment::stripInternalParameter('q');
        RequestEnvironment::restoreQueryString();
        self::assertSame('/.well-known/webfinger?resource=acct:alice%40social.mysite.tld', $_SERVER['REQUEST_URI']);
    }

    /** 2.2 — the CGI mirror is cleaned the same way */
    public function test_the_cgi_mirror_is_cleaned_the_same_way(): void
    {
        self::webfingerGlobals();
        RequestEnvironment::stripInternalParameter('q');
        RequestEnvironment::restoreQueryString();
        self::assertSame('resource=acct:alice%40social.mysite.tld', $_SERVER['QUERY_STRING']);
    }

    /** 2.3 — the rebuilt request parses resource for the controller */
    public function test_the_rebuilt_request_parses_resource_for_the_controller(): void
    {
        self::webfingerGlobals();
        RequestEnvironment::stripInternalParameter('q');
        RequestEnvironment::restoreQueryString();
        $request = self::requestFromGlobals('');
        self::assertSame('acct:alice@social.mysite.tld', $request->getQueryParams()['resource'] ?? null);
    }

    /** 2.4 — the raw query keeps the original encoding */
    public function test_the_raw_query_keeps_the_original_encoding(): void
    {
        self::webfingerGlobals();
        RequestEnvironment::stripInternalParameter('q');
        RequestEnvironment::restoreQueryString();
        $request = self::requestFromGlobals('');
        self::assertSame('resource=acct:alice%40social.mysite.tld', $request->getUri()->getQuery());
    }

    /** 2.5 — a trailing q is dropped, resource untouched */
    public function test_a_trailing_q_is_dropped_resource_untouched(): void
    {
        $_SERVER['REQUEST_URI'] = '/.well-known/webfinger?resource=acct:alice%40social.mysite.tld&q=.well-known/webfinger';
        RequestEnvironment::stripInternalParameter('q');
        self::assertSame('/.well-known/webfinger?resource=acct:alice%40social.mysite.tld', $_SERVER['REQUEST_URI']);
    }

    /** 2.6 — q alone: the query goes away entirely */
    public function test_q_alone_leaves_no_query(): void
    {
        $_SERVER['REQUEST_URI'] = self::POLLUTED_INBOX_URI;
        $_SERVER['QUERY_STRING'] = 'q=activitypub/users/matdave/inbox';
        RequestEnvironment::stripInternalParameter('q');
        self::assertSame(self::INBOX, $_SERVER['REQUEST_URI']);
    }

    /** 2.7 — QUERY_STRING emptied too */
    public function test_query_string_emptied_too(): void
    {
        $_SERVER['REQUEST_URI'] = self::POLLUTED_INBOX_URI;
        $_SERVER['QUERY_STRING'] = 'q=activitypub/users/matdave/inbox';
        RequestEnvironment::stripInternalParameter('q');
        self::assertSame('', $_SERVER['QUERY_STRING']);
    }

    /** 2.8 — a URI without a query is left alone */
    public function test_a_clean_uri_passes_through_untouched(): void
    {
        $_SERVER['REQUEST_URI'] = self::INBOX;
        RequestEnvironment::stripInternalParameter('q');
        self::assertSame(self::INBOX, $_SERVER['REQUEST_URI']);
    }

    /** 2.9 — the alias setting may move: the pair follows the configured name */
    public function test_a_configured_request_param_alias_is_stripped_too(): void
    {
        $_SERVER['REQUEST_URI'] = self::INBOX . '?r=' . self::INBOX;
        RequestEnvironment::stripInternalParameter('r');
        self::assertSame(self::INBOX, $_SERVER['REQUEST_URI']);
    }

    /** 2.10 — %71 is q the way PHP parsed it into $_GET */
    public function test_a_percent_encoded_q_key_is_stripped_page_survives(): void
    {
        $_SERVER['REQUEST_URI'] = self::INBOX . '?%71=' . self::INBOX . '&page=2';
        RequestEnvironment::stripInternalParameter('q');
        self::assertSame(self::INBOX . '?page=2', $_SERVER['REQUEST_URI']);
    }

    // --- 3. the plugin strips only what it routes into the API -------------

    /** 3.1 — the strip sits after the ordinary-404 gate and before the require */
    public function test_the_strip_sits_after_the_404_gate_and_before_the_require(): void
    {
        $plugin = (string)file_get_contents(PluginEvent::PLUGIN_PATH);
        $gate = strpos($plugin, '// not a discovery or API request, let MODX handle the 404');
        $strip = strpos($plugin, 'RequestEnvironment::stripInternalParameter(');
        $require = strpos($plugin, 'require $frontController;');
        self::assertTrue($gate !== false && $strip !== false && $require !== false && $gate < $strip && $strip < $require);
    }

    /** 3.2 — the alias comes from request_param_alias */
    public function test_the_alias_comes_from_request_param_alias(): void
    {
        $plugin = (string)file_get_contents(PluginEvent::PLUGIN_PATH);
        self::assertTrue(str_contains($plugin, "getOption('request_param_alias'"));
    }
}

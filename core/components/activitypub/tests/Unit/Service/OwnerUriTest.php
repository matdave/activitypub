<?php

namespace MatDave\ActivityPub\Tests\Unit\Service;

use GuzzleHttp\Psr7\HttpFactory;
use MatDave\ActivityPub\Api\Configuration;
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Inbox;
use MatDave\ActivityPub\Model\Activity;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Tests\Support\FakeModx;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActivity;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActor;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeResource;
use MatDave\ActivityPub\Tests\Support\Http;
use MatDave\ActivityPub\Tests\Support\Keys;
use MatDave\ActivityPub\Tests\Support\RequestLog;
use MatDave\ActivityPub\Utils\Delivery;
use MatDave\ActivityPub\Utils\TargetResolver;
use PHPUnit\Framework\TestCase;

/**
 * The single owner-URI formula: Service::ownerUriFor() builds
 * site_url + activitypub.base_path + /users/{username} and
 * Service::usernameFromOwnerUri() parses such a URI back, strictly — the
 * Delivery keyIds, the inbox owner derivation and TargetResolver all route
 * through these two methods, so a changed activitypub.base_path moves the
 * actor URIs, the keyIds and the inbox-owner derivation together. The
 * ACTIVITYPUB_BASE_PATH env mirror stays the Slim route boot only.
 *
 * Port of tests/ap_basesource_test.php — one test method per old check(),
 * the old label (1, 2, 3, ...) named in a comment on the matching
 * assertion; the round-trip loop is a data provider.
 */
final class OwnerUriTest extends TestCase
{
    private const SITE = 'https://social.mysite.tld';
    private const PUBLIC_AUDIENCE = 'https://www.w3.org/ns/activitystreams#Public';

    private static function makeEnv(array $config = []): FakeModx
    {
        $modx = new FakeModx(array_merge([
            'site_url' => self::SITE . '/',
            'activitypub.base_path' => '/activitypub',
            'activitypub.attribution' => 'site',
            'activitypub.site_user' => 1,
        ], $config));
        $svc = (new \ReflectionClass(Service::class))->newInstanceWithoutConstructor();
        $svc->modx = $modx;
        $modx->services->items['activitypub'] = $svc;
        return $modx;
    }

    private static function service(FakeModx $modx): Service
    {
        return $modx->services->get('activitypub');
    }

    /** A stored actor with a real RSA keypair. */
    private static function keyedActor(FakeModx $modx, string $username, int $id): FakeActor
    {
        $keys = Keys::generate();
        $actor = new FakeActor([
            'id' => $id,
            'username' => $username,
            'user' => 1,
            'privatekey' => $keys['private'],
            'publickey' => $keys['public'],
        ]);
        $actor->modx = $modx;
        return $actor;
    }

    // --- 1. the build direction: ownerUriFor ---------------------------------

    /** 1 */
    public function test_the_default_base_builds_the_default_owner(): void
    {
        self::assertSame(self::SITE . '/activitypub/users/alice', Service::ownerUriFor(self::makeEnv(), 'alice'));
    }

    /** 1 */
    public function test_a_missing_setting_falls_back_to_the_default(): void
    {
        self::assertSame(self::SITE . '/activitypub/users/alice', Service::ownerUriFor(self::makeEnv(['activitypub.base_path' => null]), 'alice'));
    }

    /** 1 */
    public function test_a_setting_without_slashes_normalizes(): void
    {
        self::assertSame(self::SITE . '/fed/users/alice', Service::ownerUriFor(self::makeEnv(['activitypub.base_path' => 'fed']), 'alice'));
    }

    /** 1 */
    public function test_a_subdirectory_site_keeps_its_path(): void
    {
        self::assertSame(self::SITE . '/blog/activitypub/users/alice', Service::ownerUriFor(self::makeEnv(['site_url' => self::SITE . '/blog/']), 'alice'));
    }

    /** 1 — the instance method is the same formula through the actor */
    public function test_service_owner_uri_matches_the_static(): void
    {
        $m = self::makeEnv();
        $actor = new FakeActor(['id' => 1, 'username' => 'alice', 'user' => 1]);
        $actor->modx = $m;
        self::assertSame(self::SITE . '/activitypub/users/alice', self::service($m)->ownerUri($actor));
    }

    /** 1 */
    public function test_the_changed_setting_moves_the_owner(): void
    {
        $m = self::makeEnv();
        $actor = new FakeActor(['id' => 1, 'username' => 'alice', 'user' => 1]);
        $actor->modx = $m;
        $m->config['activitypub.base_path'] = 'fed';
        self::assertSame(self::SITE . '/fed/users/alice', self::service($m)->ownerUri($actor));
    }

    // --- 2. the parse direction: usernameFromOwnerUri -------------------------

    /** 2 */
    public function test_the_exact_owner_parses_back(): void
    {
        self::assertSame('alice', Service::usernameFromOwnerUri(self::makeEnv(), self::SITE . '/activitypub/users/alice'));
    }

    /** 2 */
    public function test_an_owner_under_the_changed_setting_parses_back(): void
    {
        self::assertSame('alice', Service::usernameFromOwnerUri(self::makeEnv(['activitypub.base_path' => 'fed']), self::SITE . '/fed/users/alice'));
    }

    /** 2 */
    public function test_an_owner_of_a_subdirectory_site_parses_back(): void
    {
        self::assertSame('alice', Service::usernameFromOwnerUri(self::makeEnv(['site_url' => self::SITE . '/blog/']), self::SITE . '/blog/activitypub/users/alice'));
    }

    /** 2 */
    public function test_the_instance_method_matches_the_static(): void
    {
        self::assertSame('alice', self::service(self::makeEnv())->ownerFromUri(self::SITE . '/activitypub/users/alice'));
    }

    /** 2 — anything not built by ownerUriFor is null */
    public function test_a_different_base_path_is_null(): void
    {
        self::assertNull(Service::usernameFromOwnerUri(self::makeEnv(), self::SITE . '/other/users/alice'));
    }

    /** 2 */
    public function test_a_different_host_is_null(): void
    {
        self::assertNull(Service::usernameFromOwnerUri(self::makeEnv(), 'https://remote.example/activitypub/users/alice'));
    }

    /** 2 */
    public function test_a_different_scheme_is_null(): void
    {
        self::assertNull(Service::usernameFromOwnerUri(self::makeEnv(), 'http://social.mysite.tld/activitypub/users/alice'));
    }

    /** 2 */
    public function test_a_port_mismatch_is_null(): void
    {
        self::assertNull(Service::usernameFromOwnerUri(self::makeEnv(), 'https://social.mysite.tld:8443/activitypub/users/alice'));
    }

    /** 2 */
    public function test_a_trailing_path_is_null(): void
    {
        self::assertNull(Service::usernameFromOwnerUri(self::makeEnv(), self::SITE . '/activitypub/users/alice/followers'));
    }

    /** 2 — a bare alias is null (the inbox keeps its own fallback) */
    public function test_a_bare_alias_is_null(): void
    {
        self::assertNull(Service::usernameFromOwnerUri(self::makeEnv(), 'alice'));
    }

    /** 2 */
    public function test_an_empty_value_is_null(): void
    {
        self::assertNull(Service::usernameFromOwnerUri(self::makeEnv(), ''));
    }

    /** 2 */
    public function test_a_garbage_value_is_null(): void
    {
        self::assertNull(Service::usernameFromOwnerUri(self::makeEnv(), 'not a uri'));
    }

    /** 2 — the round trip: both directions against each other, on both bases */
    #[\PHPUnit\Framework\Attributes\DataProvider('roundTripProvider')]
    public function test_the_round_trip_holds(string $base, string $site): void
    {
        $env = self::makeEnv(['activitypub.base_path' => $base, 'site_url' => $site . '/']);
        $built = Service::ownerUriFor($env, 'alice');
        self::assertSame('alice', Service::usernameFromOwnerUri($env, $built));
    }

    public static function roundTripProvider(): array
    {
        return [
            '/activitypub on the site root' => ['/activitypub', self::SITE],
            '/fed on the site root' => ['/fed', self::SITE],
            '/activitypub on a subdirectory' => ['/activitypub', self::SITE . '/blog'],
        ];
    }

    // --- 3. the delivery context: the keyIds follow the setting -----------------

    /** @return array{0: FakeModx, 1: RequestLog} the default-base delivery of one Accept */
    private function deliveredAccept(array $config = []): array
    {
        $log = new RequestLog();
        $m = self::makeEnv($config);
        $actor = self::keyedActor($m, 'alice', $config === [] ? 1 : 2);
        $m->actors[] = $actor;
        $delivery = new Delivery($m, Http::client([], $log));
        $delivery->deliverToInbox('https://remote.example/bob/inbox', ['@context' => 'https://www.w3.org/ns/activitystreams', 'type' => 'Accept'], $actor);
        return [$m, $log];
    }

    /** 3 */
    public function test_one_signed_post_was_sent(): void
    {
        [, $log] = $this->deliveredAccept();
        self::assertSame(1, count($log->all()));
    }

    /** 3 */
    public function test_the_key_id_carries_the_default_base(): void
    {
        [, $log] = $this->deliveredAccept();
        self::assertSame(self::SITE . '/activitypub/users/alice#main-key', $log->keyIdOf($log->all()[0]));
    }

    /** 3 — the changed setting moves the keyId, with the SAME delivery code */
    public function test_the_key_id_carries_the_changed_base(): void
    {
        [, $log] = $this->deliveredAccept(['activitypub.base_path' => 'fed']);
        self::assertSame(self::SITE . '/fed/users/alice#main-key', $log->keyIdOf($log->all()[0]));
    }

    /** 3 — and the new keyId parses back through the shared parser */
    public function test_the_key_id_owner_parses_back(): void
    {
        [$m, $log] = $this->deliveredAccept(['activitypub.base_path' => 'fed']);
        $keyId = $log->keyIdOf($log->all()[0]);
        $owner = substr((string)$keyId, 0, -strlen('#main-key'));
        self::assertSame('alice', Service::usernameFromOwnerUri($m, $owner));
    }

    // --- 4. the inbox context: the owner derivation follows the setting ----------

    private static function inboxFor(FakeModx $modx): Inbox
    {
        return new Inbox(
            $modx,
            new \MatDave\ActivityPub\Tests\Support\Fakes\FakeFactory(),
            new Configuration(['base_path_manage' => '/activitypub']),
            Http::client([], new RequestLog()),
            new HttpFactory(),
        );
    }

    /** The inbox's private ownerUri, invoked for the formula check. */
    private static function inboxOwnerUri(Inbox $inbox, FakeActor $actor): string
    {
        $ref = new \ReflectionClass($inbox);
        return $ref->getMethod('ownerUri')->invoke($inbox, $actor);
    }

    /** The inbox's private localUsernameFromUri. */
    private static function inboxParse(Inbox $inbox, string $uri): ?string
    {
        $ref = new \ReflectionClass($inbox);
        return $ref->getMethod('localUsernameFromUri')->invoke($inbox, $uri);
    }

    /** 4 */
    public function test_the_inbox_owner_uses_the_default_base(): void
    {
        $localActor = new FakeActor(['id' => 3, 'username' => 'site-admin', 'user' => 1]);
        $localActor->modx = self::makeEnv();
        self::assertSame(self::SITE . '/activitypub/users/site-admin', self::inboxOwnerUri(self::inboxFor(self::makeEnv()), $localActor));
    }

    /** 4 */
    public function test_the_inbox_parses_the_owner_back(): void
    {
        self::assertSame('site-admin', self::inboxParse(self::inboxFor(self::makeEnv()), self::SITE . '/activitypub/users/site-admin'));
    }

    /** 4 — the changed setting moves the inbox owner and the parse together */
    public function test_the_inbox_owner_uses_the_changed_base(): void
    {
        $localActor2 = new FakeActor(['id' => 4, 'username' => 'site-admin', 'user' => 1]);
        $localActor2->modx = self::makeEnv(['activitypub.base_path' => 'fed']);
        self::assertSame(self::SITE . '/fed/users/site-admin', self::inboxOwnerUri(self::inboxFor(self::makeEnv(['activitypub.base_path' => 'fed'])), $localActor2));
    }

    /** 4 */
    public function test_the_inbox_parses_the_changed_owner_back(): void
    {
        self::assertSame('site-admin', self::inboxParse(self::inboxFor(self::makeEnv(['activitypub.base_path' => 'fed'])), self::SITE . '/fed/users/site-admin'));
    }

    /** 4 */
    public function test_the_inbox_rejects_a_stale_base_owner(): void
    {
        self::assertNull(self::inboxParse(self::inboxFor(self::makeEnv(['activitypub.base_path' => 'fed'])), self::SITE . '/activitypub/users/site-admin'));
    }

    /** 4 */
    public function test_the_inbox_keeps_the_bare_alias_fallback(): void
    {
        self::assertSame('site-admin', self::inboxParse(self::inboxFor(self::makeEnv(['activitypub.base_path' => 'fed'])), 'site-admin'));
    }

    /** 4 — the Accept the inbox builds would address the same owner both sides */
    public function test_the_inbox_owner_and_the_delivery_owner_agree(): void
    {
        $localActor2 = new FakeActor(['id' => 4, 'username' => 'site-admin', 'user' => 1]);
        $localActor2->modx = self::makeEnv(['activitypub.base_path' => 'fed']);
        self::assertSame(
            Service::ownerUriFor($localActor2->modx, 'site-admin'),
            self::inboxOwnerUri(self::inboxFor(self::makeEnv(['activitypub.base_path' => 'fed'])), $localActor2),
        );
    }

    // --- 5. TargetResolver routes through the setting ----------------------------

    /** @return array{0: FakeModx, 1: Service, 2: FakeActor} the resolver env on the changed base */
    private function resolverEnv(): array
    {
        $env = self::makeEnv(['activitypub.base_path' => 'fed']);
        $service = self::service($env);
        $actor = new FakeActor(['id' => 5, 'username' => 'alice', 'user' => 1]);
        $actor->modx = $env;
        $env->actors[] = $actor;
        $row = new FakeActivity(['id' => 9, 'action' => 'Create', 'type' => 'Note', 'resource' => 42, 'actor' => 5, 'createdon' => 500]);
        $row->modx = $env;
        $env->activities[] = $row;
        return [$env, $service, $actor];
    }

    /** 5 */
    public function test_the_resolver_owner_uses_the_setting(): void
    {
        [$env, , $actor] = $this->resolverEnv();
        self::assertSame(self::SITE . '/fed/users/alice', (new TargetResolver($env))->ownerUri($actor));
    }

    /** 5 — resolving the canonical post URI of the row, built with the same formula */
    public function test_the_resolver_parses_the_built_uri_back(): void
    {
        [$env, $service, $actor] = $this->resolverEnv();
        $built = $service->ownerUri($actor) . '/posts/9';
        $resolved = (new TargetResolver($env))->resolve($built);
        self::assertSame(9, $resolved === null ? null : (int)$resolved['activity']->get('id'));
    }

    /** 5 — a URI built for the default base does not resolve under the changed one */
    public function test_the_resolver_rejects_a_stale_base_uri(): void
    {
        [$env] = $this->resolverEnv();
        self::assertNull((new TargetResolver($env))->resolve(self::SITE . '/activitypub/users/alice/posts/9'));
    }

    // --- 6. the env mirror stays the Slim boot only ---------------------------------

    /** 6 */
    public function test_the_mirror_reads_the_env_in_settings_php_only(): void
    {
        $settings = (string)file_get_contents(dirname(__DIR__, 3) . '/config/settings.php');
        self::assertSame([true, true], [
            str_contains($settings, 'ACTIVITYPUB_BASE_PATH'),
            str_contains($settings, 'base_path_manage'),
        ]);
    }

    /** 6 — nothing else consumes the env: grep the source for the mirror. Only
        settings.php READS it (the other files only mention it in docblocks). */
    public function test_the_mirror_is_read_in_config_settings_php_alone(): void
    {
        $hits = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 3), \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->isFile() && str_ends_with($file->getFilename(), '.php') && !str_contains($file->getPathname(), '/vendor/') && !str_contains($file->getPathname(), '/tests/')) {
                $content = (string)file_get_contents($file->getPathname());
                if (str_contains($content, "\$_ENV['ACTIVITYPUB_BASE_PATH']")
                    || str_contains($content, "\$_SERVER['ACTIVITYPUB_BASE_PATH']")
                ) {
                    $hits[] = $file->getPathname();
                }
            }
        }
        self::assertSame([dirname(__DIR__, 3) . '/config/settings.php'], $hits);
    }

    /** 6 — the formula reads the setting, not the mirror */
    public function test_owner_uri_for_reads_the_setting(): void
    {
        $servicePhp = (string)file_get_contents(dirname(__DIR__, 3) . '/src/Service.php');
        self::assertTrue(str_contains($servicePhp, "getOption('activitypub.base_path'"));
    }
}

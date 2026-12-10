<?php

namespace MatDave\ActivityPub\Tests\Unit\Api;

use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Tests\Support\FakeModx;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActor;
use MatDave\ActivityPub\Tests\Support\Seeds;
use MODX\Revolution\modX;
use PHPUnit\Framework\TestCase;

/**
 * The actor provisioning of Service over the fake modX: the site actor and
 * the user actors (slug, raw fullname, idempotency, collision suffixes),
 * the attribution mode resolution, and the save-failure path.
 *
 * Port of tests/ap_phase2_test.php — one test method per old check(), the
 * old label (1a, 1b, ...) named in a comment on the matching assertion.
 */
final class ProfileTest extends TestCase
{
    private static function service(FakeModx $modx): Service
    {
        $svc = (new \ReflectionClass(Service::class))->newInstanceWithoutConstructor();
        $svc->modx = $modx;
        return $svc;
    }

    /** A manually seeded actor, as the collision tests store their claims. */
    private static function seedActor(FakeModx $modx, int $user, string $username): FakeActor
    {
        $actor = new FakeActor();
        $actor->modx = $modx;
        $actor->set('user', $user)->set('username', $username);
        return $actor;
    }

    private static function siteEnv(array $config = [], array $users = [['id' => 1]]): array
    {
        $modx = new FakeModx($config);
        $modx->users = $users;
        $svc = self::service($modx);
        return [$modx, $svc];
    }

    // --- section 1: site actor creation + idempotency -------------------

    /** 1a */
    public function test_site_actor_slugifies_node_name(): void
    {
        [$modx, $svc] = self::siteEnv(['activitypub.nodeName' => 'My Cool Site!', 'activitypub.attribution' => 'author'], [['id' => 1], ['id' => 2]]);
        $a1 = $svc->ensureSiteActor();
        self::assertSame('my-cool-site', $a1->get('username'));
    }

    /** 1b */
    public function test_site_actor_keeps_fullname_verbatim(): void
    {
        [$modx, $svc] = self::siteEnv(['activitypub.nodeName' => 'My Cool Site!', 'activitypub.attribution' => 'author'], [['id' => 1], ['id' => 2]]);
        $a1 = $svc->ensureSiteActor();
        self::assertSame('My Cool Site!', $a1->get('fullname'));
    }

    /** 1c */
    public function test_site_actor_types_person(): void
    {
        [$modx, $svc] = self::siteEnv(['activitypub.nodeName' => 'My Cool Site!', 'activitypub.attribution' => 'author'], [['id' => 1], ['id' => 2]]);
        $a1 = $svc->ensureSiteActor();
        self::assertSame('Person', $a1->get('type'));
    }

    /** 1d */
    public function test_site_actor_does_not_approve_followers(): void
    {
        [$modx, $svc] = self::siteEnv(['activitypub.nodeName' => 'My Cool Site!', 'activitypub.attribution' => 'author'], [['id' => 1], ['id' => 2]]);
        $a1 = $svc->ensureSiteActor();
        self::assertSame(0, $a1->get('manuallyApprovesFollowers'));
    }

    /** 1e */
    public function test_site_actor_owned_by_site_user(): void
    {
        [$modx, $svc] = self::siteEnv(['activitypub.nodeName' => 'My Cool Site!', 'activitypub.attribution' => 'author'], [['id' => 1], ['id' => 2]]);
        $a1 = $svc->ensureSiteActor();
        self::assertSame(1, $a1->get('user'));
    }

    /** 1f */
    public function test_site_actor_starts_with_empty_profile(): void
    {
        [$modx, $svc] = self::siteEnv(['activitypub.nodeName' => 'My Cool Site!', 'activitypub.attribution' => 'author'], [['id' => 1], ['id' => 2]]);
        $a1 = $svc->ensureSiteActor();
        self::assertSame('', $a1->get('profile'));
    }

    /** 1g */
    public function test_site_actor_generates_no_keys(): void
    {
        [$modx, $svc] = self::siteEnv(['activitypub.nodeName' => 'My Cool Site!', 'activitypub.attribution' => 'author'], [['id' => 1], ['id' => 2]]);
        $a1 = $svc->ensureSiteActor();
        self::assertTrue($a1->get('privatekey') === '' && $a1->get('publickey') === '');
    }

    /** 1h */
    public function test_site_actor_is_idempotent_same_instance(): void
    {
        [$modx, $svc] = self::siteEnv(['activitypub.nodeName' => 'My Cool Site!', 'activitypub.attribution' => 'author'], [['id' => 1], ['id' => 2]]);
        $a1 = $svc->ensureSiteActor();
        $a2 = $svc->ensureSiteActor();
        self::assertSame($a1, $a2);
    }

    /** 1i */
    public function test_site_actor_saves_exactly_once(): void
    {
        [$modx, $svc] = self::siteEnv(['activitypub.nodeName' => 'My Cool Site!', 'activitypub.attribution' => 'author'], [['id' => 1], ['id' => 2]]);
        $a1 = $svc->ensureSiteActor();
        $svc->ensureSiteActor();
        self::assertSame(1, $a1->saved);
    }

    // --- section 2: nodeName missing / unusable -> main fallback ---------

    /** 2a */
    public function test_site_actor_falls_back_to_main_without_node_name(): void
    {
        [$modx, $svc] = self::siteEnv();
        self::assertSame('main', $svc->ensureSiteActor()->get('username'));
    }

    /** 2b */
    public function test_site_actor_falls_back_to_main_when_slug_is_empty(): void
    {
        [$modx, $svc] = self::siteEnv(['activitypub.nodeName' => '!!! ###']);
        self::assertSame('main', $svc->ensureSiteActor()->get('username'));
    }

    /** 2c */
    public function test_site_actor_keeps_raw_fullname_of_unusable_name(): void
    {
        [$modx, $svc] = self::siteEnv(['activitypub.nodeName' => '!!! ###']);
        self::assertSame('!!! ###', $svc->ensureSiteActor()->get('fullname'));
    }

    // --- section 3: username collision suffix + INFO ---------------------

    /** 3a */
    public function test_site_actor_suffixes_taken_username(): void
    {
        [$modx, $svc] = self::siteEnv(['activitypub.nodeName' => 'main']);
        $modx->actors = [self::seedActor($modx, 9, 'main')];
        self::assertSame('main-2', $svc->ensureSiteActor()->get('username'));
    }

    /** 3b — identity is stable afterwards, even though main-2 is now also claimed by another user */
    public function test_site_actor_stays_stable_after_creation(): void
    {
        [$modx, $svc] = self::siteEnv(['activitypub.nodeName' => 'main']);
        $modx->actors = [self::seedActor($modx, 9, 'main')];
        self::assertSame('main-2', $svc->ensureSiteActor()->get('username'));
        $modx->actors[] = self::seedActor($modx, 10, 'main-2');
        self::assertSame('main-2', $svc->ensureSiteActor()->get('username'));
    }

    /** 3c */
    public function test_site_actor_logs_taken_username_once(): void
    {
        [$modx, $svc] = self::siteEnv(['activitypub.nodeName' => 'main']);
        $modx->actors = [self::seedActor($modx, 9, 'main')];
        $svc->ensureSiteActor();
        self::assertSame(1, $modx->logCount(modX::LOG_LEVEL_INFO, 'is taken'));
    }

    /** 3d — fresh store with main + main-2 both claimed before first create */
    public function test_site_actor_double_suffixes_when_both_taken(): void
    {
        [$modx, $svc] = self::siteEnv(['activitypub.nodeName' => 'main']);
        $modx->actors = [self::seedActor($modx, 9, 'main'), self::seedActor($modx, 10, 'main-2')];
        self::assertSame('main-3', $svc->ensureSiteActor()->get('username'));
    }

    // --- section 4: site user missing -> WARN + null ---------------------

    /** 4a */
    public function test_site_actor_returns_null_when_site_user_missing(): void
    {
        [$modx, $svc] = self::siteEnv(['activitypub.nodeName' => 'x', 'activitypub.site_user' => '77'], [['id' => 1]]);
        self::assertNull($svc->ensureSiteActor());
    }

    /** 4b */
    public function test_site_actor_warns_when_site_user_missing(): void
    {
        [$modx, $svc] = self::siteEnv(['activitypub.nodeName' => 'x', 'activitypub.site_user' => '77'], [['id' => 1]]);
        $svc->ensureSiteActor();
        self::assertSame(1, $modx->logCount(modX::LOG_LEVEL_WARN, 'site user 77'));
    }

    // --- section 5: user actor creation + idempotency + collision --------

    private static function userEnv(): array
    {
        [$modx, $svc] = self::siteEnv(['activitypub.nodeName' => 'main'], [['id' => 1], ['id' => 2]]);
        return [$modx, $svc];
    }

    /** 5a */
    public function test_user_actor_slugifies_username(): void
    {
        [$modx, $svc] = self::userEnv();
        $u = $svc->ensureUserActor(Seeds::user(2, 'Jane.Doe!!'));
        self::assertSame('jane-doe', $u->get('username'));
    }

    /** 5b */
    public function test_user_actor_stores_user_id(): void
    {
        [$modx, $svc] = self::userEnv();
        $u = $svc->ensureUserActor(Seeds::user(2, 'Jane.Doe!!'));
        self::assertSame(2, $u->get('user'));
    }

    /** 5c */
    public function test_user_actor_types_person(): void
    {
        [$modx, $svc] = self::userEnv();
        $u = $svc->ensureUserActor(Seeds::user(2, 'Jane.Doe!!'));
        self::assertSame('Person', $u->get('type'));
    }

    /** 5d */
    public function test_user_actor_keeps_fullname_empty(): void
    {
        [$modx, $svc] = self::userEnv();
        $u = $svc->ensureUserActor(Seeds::user(2, 'Jane.Doe!!'));
        self::assertSame('', $u->get('fullname'));
    }

    /** 5e */
    public function test_user_actor_is_idempotent_same_instance(): void
    {
        [$modx, $svc] = self::userEnv();
        $u = $svc->ensureUserActor(Seeds::user(2, 'Jane.Doe!!'));
        $u2 = $svc->ensureUserActor(Seeds::user(2, 'ignored'));
        self::assertSame($u, $u2);
    }

    /** 5f */
    public function test_user_actor_does_not_resave(): void
    {
        [$modx, $svc] = self::userEnv();
        $u = $svc->ensureUserActor(Seeds::user(2, 'Jane.Doe!!'));
        $svc->ensureUserActor(Seeds::user(2, 'ignored'));
        self::assertSame(1, $u->saved);
    }

    /** 5g — collision: another user whose slug collides with jane-doe */
    public function test_user_actor_suffixes_on_collision(): void
    {
        [$modx, $svc] = self::userEnv();
        $svc->ensureUserActor(Seeds::user(2, 'Jane.Doe!!'));
        $u3 = $svc->ensureUserActor(Seeds::user(3, 'jane doe'));
        self::assertSame('jane-doe-2', $u3->get('username'));
    }

    /** 5h — user slug colliding with the site actor username */
    public function test_user_actor_suffixes_against_site_actor(): void
    {
        [$modx, $svc] = self::userEnv();
        $svc->ensureSiteActor(); // main
        $u4 = $svc->ensureUserActor(Seeds::user(4, 'MAIN'));
        self::assertSame('main-2', $u4->get('username'));
    }

    // --- section 6: getAttribution ---------------------------------------

    /** 6a */
    public function test_attribution_defaults_to_site(): void
    {
        [$modx, $svc] = self::siteEnv();
        self::assertSame('site', $svc->getAttribution());
    }

    /** 6b */
    public function test_attribution_accepts_author_with_fallback(): void
    {
        [$modx, $svc] = self::siteEnv(['activitypub.attribution' => 'author_with_fallback']);
        self::assertSame('author_with_fallback', $svc->getAttribution());
    }

    /** 6c */
    public function test_attribution_falls_back_to_site_on_invalid(): void
    {
        [$modx, $svc] = self::siteEnv(['activitypub.attribution' => 'bogus']);
        self::assertSame('site', $svc->getAttribution());
    }

    /** 6d */
    public function test_attribution_warns_on_invalid_value(): void
    {
        [$modx, $svc] = self::siteEnv(['activitypub.attribution' => 'bogus']);
        $svc->getAttribution();
        self::assertSame(1, $modx->logCount(modX::LOG_LEVEL_WARN, 'invalid activitypub.attribution'));
    }

    // --- section 7: save failure -> ERROR + null --------------------------

    /** 7a */
    public function test_save_failure_returns_null(): void
    {
        $modx = new FakeModx(['activitypub.nodeName' => 'failme']);
        $modx->users = [['id' => 1]];
        $modx->decorateRow = function ($row) {
            $row->saveFailsWhen = fn(FakeActor $a) => $a->get('username') === 'failme';
        };
        $svc = self::service($modx);
        self::assertNull($svc->ensureSiteActor());
    }

    /** 7b */
    public function test_save_failure_logs_error(): void
    {
        $modx = new FakeModx(['activitypub.nodeName' => 'failme']);
        $modx->users = [['id' => 1]];
        $modx->decorateRow = function ($row) {
            $row->saveFailsWhen = fn(FakeActor $a) => $a->get('username') === 'failme';
        };
        $svc = self::service($modx);
        $svc->ensureSiteActor();
        self::assertGreaterThanOrEqual(1, $modx->logCount(modX::LOG_LEVEL_ERROR));
    }

    // --- section 8: all DB writes go through save() -----------------------

    /** 8 */
    public function test_all_db_writes_go_through_save(): void
    {
        [$modx, $svc] = self::siteEnv(['activitypub.nodeName' => 'My Cool Site!', 'activitypub.attribution' => 'author'], [['id' => 1], ['id' => 2]]);
        $a1 = $svc->ensureSiteActor();
        [$modx2, $svc2] = self::siteEnv(['activitypub.nodeName' => 'main'], [['id' => 1], ['id' => 2]]);
        $u = $svc2->ensureUserActor(Seeds::user(2, 'Jane.Doe!!'));
        self::assertSame(2, $a1->saved + $u->saved);
    }
}

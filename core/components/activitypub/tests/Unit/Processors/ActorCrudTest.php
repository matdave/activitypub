<?php

namespace MatDave\ActivityPub\Tests\Unit\Processors;

use MatDave\ActivityPub\Processors\Actor\Create as ActorCreate;
use MatDave\ActivityPub\Processors\Actor\GetList as ActorGetList;
use MatDave\ActivityPub\Processors\Actor\Remove as ActorRemove;
use MatDave\ActivityPub\Processors\Actor\RemoveMultiple as ActorRemoveMultiple;
use MatDave\ActivityPub\Processors\Actor\UpdateFromGrid as ActorUpdateFromGrid;
use MatDave\ActivityPub\Processors\Combo\ActorType as ComboActorType;
use MatDave\ActivityPub\Processors\User\GetList as UserGetList;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Tests\Support\ConditionModx;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActivity;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActor;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeFollower;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeUser;
use MatDave\ActivityPub\Tests\Support\SeamDelivery;
use MatDave\ActivityPub\Model\Activity;
use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Model\Inbound;
use MatDave\ActivityPub\Model\User;
use MODX\Revolution\modUserProfile;
use PHPUnit\Framework\TestCase;

/**
 * The manager CRUD processors on top of the real MODX 3 base classes: the
 * actor list (joined user identity, credential columns stripped), the user
 * combo (only actors-less users, profile fullname, search), actor create
 * (slugified username, idempotent per user, keys never accepted or
 * returned), update from grid (identity and keys protected with a warning),
 * actor remove cascading followers and activities, the login check and the
 * lexicon strings the manager UI needs.
 *
 * Port of tests/ap_phase5a_test.php sections 1-5, 12-13 — one test method
 * per old check(), the old label named in a comment on the matching
 * assertion. Sections 7-8b (the follower approval/remove federation) are
 * pruned as sanctioned: subsumed by the FollowerLifecycleTest and
 * ManualApprovalTest ports. Section 6 (the follower grid) lives in
 * FollowerLifecycleTest, which owns the follower processors.
 */
final class ActorCrudTest extends TestCase
{
    private static ConditionModx $modx;

    private static function env(): ConditionModx
    {
        $m = new ConditionModx();
        $svc = (new \ReflectionClass(Service::class))->newInstanceWithoutConstructor();
        $svc->modx = $m;
        // no network: the remove tests must not fetch the seeded followers
        $svc->setDelivery(new SeamDelivery($m));
        $m->services->items['activitypub'] = $svc;

        $byId = static function (array $rows) {
            $map = [];
            foreach ($rows as $row) {
                $map[(int)$row->get('id')] = $row;
            }
            return $map;
        };

        $m->joinResolvers[Actor::class . '|User'] = static fn ($row) => $byId($m->users)[(int)$row->get('user')] ?? null;
        $m->joinResolvers[Activity::class . '|Actor'] = static fn ($row) => $byId($m->actors)[(int)$row->get('actor')] ?? null;
        $m->joinResolvers[Activity::class . '|Resource'] = static fn ($row) => $byId($m->resources)[(int)$row->get('resource')] ?? null;
        $m->joinResolvers[Inbound::class . '|Resource'] = static fn ($row) => $byId($m->resources)[(int)$row->get('resource')] ?? null;
        $m->joinResolvers[User::class . '|Profile'] = static fn ($row) => $row->profile;
        $m->joinResolvers[User::class . '|Actor'] = static fn ($row) => $row->actor;

        return self::$modx = $m;
    }

    private static function runP(string $class, ConditionModx $m, array $props = []): array|string
    {
        // a connector request runs one processor with a fresh error queue
        $m->error->reset();
        return $class::getInstance($m, $class, $props)->run()->response;
    }

    private static function runList(string $class, ConditionModx $m, array $props = []): array
    {
        $response = self::runP($class, $m, $props);
        if (is_string($response)) {
            return json_decode($response, true) ?? [];
        }
        return is_array($response) ? $response : [];
    }

    private static function login(ConditionModx $m, int $id = 1): GridFakeUser
    {
        $user = new GridFakeUser(['id' => $id, 'username' => 'manager' . $id]);
        $m->user = $user;
        return $user;
    }

    private static function addActor(ConditionModx $m, array $data): FakeActor
    {
        $actor = new FakeActor($data);
        $actor->modx = $m;
        if ($actor->get('id') === null) {
            $actor->set('id', count($m->actors) + 1);
        }
        $m->actors[] = $actor;
        return $actor;
    }

    private static function addFollower(ConditionModx $m, array $data): FakeFollower
    {
        $follower = new FakeFollower($data);
        $follower->modx = $m;
        if ($follower->get('id') === null) {
            $follower->set('id', count($m->followers) + 1);
        }
        $m->followers[] = $follower;
        return $follower;
    }

    private static function addActivity(ConditionModx $m, array $data): FakeActivity
    {
        $activity = new FakeActivity($data);
        $activity->modx = $m;
        if ($activity->get('id') === null) {
            $activity->set('id', count($m->activities) + 1);
        }
        $m->activities[] = $activity;
        return $activity;
    }

    private static function addUser(ConditionModx $m, int $id, string $username, string $fullname = '', string $password = 'HASH'): GridFakeUser
    {
        $user = new GridFakeUser(['id' => $id, 'username' => $username, 'password' => $password]);
        $profile = new FakeProfile(['id' => $id, 'internalKey' => $id, 'fullname' => $fullname, 'email' => $username . '@social.mysite.tld']);
        $profile->modx = $m;
        $user->profile = $profile;
        $m->profiles[] = $profile;
        $m->users[] = $user;
        return $user;
    }

    private static function warnsContaining(ConditionModx $m, string $needle): int
    {
        return count(array_filter($m->logs, fn ($log) => $log[0] === \MODX\Revolution\modX::LOG_LEVEL_WARN && str_contains($log[1], $needle)));
    }

    // --- 1. the actor list -------------------------------------------------

    /** 1a total */
    public function test_actor_list_total(): void
    {
        $m = self::env();
        self::login($m);
        self::addUser($m, 1, 'site-admin', 'Site Admin');
        self::addActor($m, ['user' => 1, 'username' => 'site-admin', 'fullname' => 'Site Admin', 'privatekey' => 'PRIVKEY-1', 'publickey' => 'PUBKEY-1']);
        self::addActor($m, ['user' => 0, 'username' => 'other', 'fullname' => 'Other']);
        $body = self::runList(ActorGetList::class, $m, ['start' => 0, 'limit' => 10]);
        self::assertSame(2, $body['total']);
    }

    /** 1b first row is the sorted actor */
    public function test_actor_list_first_row_is_the_sorted_actor(): void
    {
        $m = self::env();
        self::login($m);
        self::addUser($m, 1, 'site-admin', 'Site Admin');
        self::addActor($m, ['user' => 1, 'username' => 'site-admin', 'fullname' => 'Site Admin', 'privatekey' => 'PRIVKEY-1', 'publickey' => 'PUBKEY-1']);
        self::addActor($m, ['user' => 0, 'username' => 'other', 'fullname' => 'Other']);
        $body = self::runList(ActorGetList::class, $m, ['start' => 0, 'limit' => 10]);
        self::assertSame('other', $body['results'][0]['username']);
    }

    /** 1c actor rows keep the public key */
    public function test_actor_rows_keep_the_public_key(): void
    {
        $m = self::env();
        self::login($m);
        self::addUser($m, 1, 'site-admin', 'Site Admin');
        self::addActor($m, ['user' => 1, 'username' => 'site-admin', 'fullname' => 'Site Admin', 'privatekey' => 'PRIVKEY-1', 'publickey' => 'PUBKEY-1']);
        self::addActor($m, ['user' => 0, 'username' => 'other', 'fullname' => 'Other']);
        $body = self::runList(ActorGetList::class, $m, ['start' => 0, 'limit' => 10]);
        self::assertSame('PUBKEY-1', $body['results'][1]['publickey']);
    }

    /** 1d the joined user row is merged */
    public function test_actor_list_joined_user_row_merged(): void
    {
        $m = self::env();
        self::login($m);
        self::addUser($m, 1, 'site-admin', 'Site Admin');
        self::addActor($m, ['user' => 1, 'username' => 'site-admin', 'fullname' => 'Site Admin', 'privatekey' => 'PRIVKEY-1', 'publickey' => 'PUBKEY-1']);
        self::addActor($m, ['user' => 0, 'username' => 'other', 'fullname' => 'Other']);
        $body = self::runList(ActorGetList::class, $m, ['start' => 0, 'limit' => 10]);
        self::assertSame('site-admin', $body['results'][1]['user_username']);
    }

    /** 1e credential columns are stripped */
    public function test_actor_list_credential_columns_stripped(): void
    {
        $m = self::env();
        self::login($m);
        self::addUser($m, 1, 'site-admin', 'Site Admin');
        self::addActor($m, ['user' => 1, 'username' => 'site-admin', 'fullname' => 'Site Admin', 'privatekey' => 'PRIVKEY-1', 'publickey' => 'PUBKEY-1']);
        self::addActor($m, ['user' => 0, 'username' => 'other', 'fullname' => 'Other']);
        $body = self::runList(ActorGetList::class, $m, ['start' => 0, 'limit' => 10]);
        $keys = array_keys($body['results'][1]);
        self::assertSame([false, false, false, false], array_map(fn ($k) => in_array($k, $keys, true), ['user_password', 'user_cachepwd', 'user_remote_key', 'user_remote_data']));
    }

    /** 1f actor list carries no secrets */
    public function test_actor_list_carries_no_secrets(): void
    {
        $m = self::env();
        self::login($m);
        self::addUser($m, 1, 'site-admin', 'Site Admin');
        self::addActor($m, ['user' => 1, 'username' => 'site-admin', 'fullname' => 'Site Admin', 'privatekey' => 'PRIVKEY-1', 'publickey' => 'PUBKEY-1']);
        self::addActor($m, ['user' => 0, 'username' => 'other', 'fullname' => 'Other']);
        $body = self::runList(ActorGetList::class, $m, ['start' => 0, 'limit' => 10]);
        self::assertNoSecrets($body['results']);
    }

    /** 1g remote sort */
    public function test_actor_list_remote_sort(): void
    {
        $m = self::env();
        self::login($m);
        self::addUser($m, 1, 'site-admin', 'Site Admin');
        self::addActor($m, ['user' => 1, 'username' => 'site-admin', 'fullname' => 'Site Admin', 'privatekey' => 'PRIVKEY-1', 'publickey' => 'PUBKEY-1']);
        $other = self::addActor($m, ['user' => 0, 'username' => 'other', 'fullname' => 'Other']);
        $other->set('username', 'zzz');
        $body = self::runList(ActorGetList::class, $m, ['start' => 0, 'limit' => 10, 'sort' => 'username', 'dir' => 'desc']);
        self::assertSame('site-admin', $body['results'][0]['username']);
    }

    private static function assertNoSecrets(array $rows): void
    {
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            foreach (['privatekey', 'user_password', 'user_cachepwd', 'user_remote_key', 'user_remote_data'] as $sensitive) {
                self::assertArrayNotHasKey($sensitive, $row);
            }
        }
    }

    // --- 2. the user combo --------------------------------------------------

    /** 2a users with actors are excluded */
    public function test_users_with_actors_are_excluded(): void
    {
        $m = self::env();
        self::login($m);
        $admin = self::addUser($m, 1, 'site-admin', 'Site Admin');
        self::addUser($m, 5, 'dave', 'Dave Smith');
        self::addUser($m, 6, 'jane-doe', 'Jane Doe');
        $adminActor = self::addActor($m, ['user' => 1, 'username' => 'site-admin']);
        $admin->actor = $adminActor;
        $body = self::runList(UserGetList::class, $m, ['start' => 0, 'limit' => 10]);
        self::assertSame(['dave', 'jane-doe'], array_map(fn ($r) => $r['username'], $body['results']));
    }

    /** 2b rows carry id, username and fullname only */
    public function test_user_combo_rows_carry_identity_only(): void
    {
        $m = self::env();
        self::login($m);
        self::addUser($m, 1, 'site-admin', 'Site Admin');
        self::addUser($m, 5, 'dave', 'Dave Smith');
        self::addUser($m, 6, 'jane-doe', 'Jane Doe');
        $adminActor = self::addActor($m, ['user' => 1, 'username' => 'site-admin']);
        self::$modx->users[0]->actor = $adminActor;
        $body = self::runList(UserGetList::class, $m, ['start' => 0, 'limit' => 10]);
        self::assertSame(['id', 'username', 'fullname'], array_keys($body['results'][0]));
    }

    /** 2c fullname comes from the profile */
    public function test_user_combo_fullname_from_the_profile(): void
    {
        $m = self::env();
        self::login($m);
        $admin = self::addUser($m, 1, 'site-admin', 'Site Admin');
        self::addUser($m, 5, 'dave', 'Dave Smith');
        self::addUser($m, 6, 'jane-doe', 'Jane Doe');
        $adminActor = self::addActor($m, ['user' => 1, 'username' => 'site-admin']);
        $admin->actor = $adminActor;
        $body = self::runList(UserGetList::class, $m, ['start' => 0, 'limit' => 10]);
        self::assertSame('Dave Smith', $body['results'][0]['fullname']);
    }

    /** 2d search matches username */
    public function test_user_combo_search_matches_username(): void
    {
        $m = self::env();
        self::login($m);
        $admin = self::addUser($m, 1, 'site-admin', 'Site Admin');
        self::addUser($m, 5, 'dave', 'Dave Smith');
        self::addUser($m, 6, 'jane-doe', 'Jane Doe');
        $adminActor = self::addActor($m, ['user' => 1, 'username' => 'site-admin']);
        $admin->actor = $adminActor;
        $body = self::runList(UserGetList::class, $m, ['start' => 0, 'limit' => 10, 'query' => 'jane']);
        self::assertSame(['jane-doe'], array_map(fn ($r) => $r['username'], $body['results']));
    }

    /** 2e search matches the profile fullname */
    public function test_user_combo_search_matches_the_profile_fullname(): void
    {
        $m = self::env();
        self::login($m);
        $admin = self::addUser($m, 1, 'site-admin', 'Site Admin');
        self::addUser($m, 5, 'dave', 'Dave Smith');
        self::addUser($m, 6, 'jane-doe', 'Jane Doe');
        $adminActor = self::addActor($m, ['user' => 1, 'username' => 'site-admin']);
        $admin->actor = $adminActor;
        $body = self::runList(UserGetList::class, $m, ['start' => 0, 'limit' => 10, 'query' => 'smith']);
        self::assertSame(['dave'], array_map(fn ($r) => $r['username'], $body['results']));
    }

    /** 2f the lexicon topic is loaded for the combo */
    public function test_the_lexicon_topic_is_loaded_for_the_combo(): void
    {
        $m = self::env();
        self::login($m);
        $admin = self::addUser($m, 1, 'site-admin', 'Site Admin');
        self::addUser($m, 5, 'dave', 'Dave Smith');
        self::addUser($m, 6, 'jane-doe', 'Jane Doe');
        $adminActor = self::addActor($m, ['user' => 1, 'username' => 'site-admin']);
        $admin->actor = $adminActor;
        self::runList(UserGetList::class, $m, ['start' => 0, 'limit' => 10]);
        self::assertArrayContainsString('activitypub', $m->lexicon->loaded);
    }

    private static function assertArrayContainsString(string $needle, array $haystack): void
    {
        $flat = [];
        array_walk_recursive($haystack, function ($v) use (&$flat) {
            $flat[] = $v;
        });
        self::assertTrue(in_array($needle, $flat, true));
    }

    // --- 3. actor create ----------------------------------------------------

    /** @return array{0: ConditionModx, 1: FakeActor} the dave env of section 3 */
    private static function createEnv(): array
    {
        $m = self::env();
        self::login($m);
        self::addUser($m, 5, 'Dave van der Berg', 'Dave Smith');
        return [$m, self::runP(ActorCreate::class, $m, ['user' => '5', 'type' => 'Service', 'fullname' => 'Dave', 'profile' => 'https://social.mysite.tld/~dave', 'icon' => 'icons/dave.png', 'manuallyApprovesFollowers' => 'on'])];
    }

    /** 3a create succeeds */
    public function test_actor_create_succeeds(): void
    {
        [, $response] = self::createEnv();
        self::assertTrue($response['success']);
    }

    /** 3b username is slugified */
    public function test_actor_create_username_is_slugified(): void
    {
        [, $response] = self::createEnv();
        self::assertSame('dave-van-der-berg', $response['object']['username']);
    }

    /** 3c fullname is stored */
    public function test_actor_create_fullname_is_stored(): void
    {
        [, $response] = self::createEnv();
        self::assertSame('Dave', $response['object']['fullname']);
    }

    /** 3d type is stored */
    public function test_actor_create_type_is_stored(): void
    {
        [, $response] = self::createEnv();
        self::assertSame('Service', $response['object']['type']);
    }

    /** 3e checkbox on normalizes to 1 */
    public function test_actor_create_checkbox_on_normalizes_to_1(): void
    {
        [, $response] = self::createEnv();
        self::assertSame(1, $response['object']['manuallyApprovesFollowers']);
    }

    /** 3f icon is stored */
    public function test_actor_create_icon_is_stored(): void
    {
        [, $response] = self::createEnv();
        self::assertSame('icons/dave.png', $response['object']['icon']);
    }

    /** 3g the response row has no privatekey */
    public function test_actor_create_response_has_no_privatekey(): void
    {
        [, $response] = self::createEnv();
        self::assertFalse(isset($response['object']['privatekey']));
    }

    /** 3h stored username */
    public function test_actor_create_stored_username(): void
    {
        [$m] = self::createEnv();
        self::assertSame('dave-van-der-berg', $m->actors[0]->get('username'));
    }

    /** 3i stored user id is the int */
    public function test_actor_create_stored_user_id_is_the_int(): void
    {
        [$m] = self::createEnv();
        self::assertSame(5, $m->actors[0]->get('user'));
    }

    /** 3j keys stay empty, generated on first use */
    public function test_actor_create_keys_stay_empty(): void
    {
        [$m] = self::createEnv();
        self::assertSame(['', ''], [$m->actors[0]->get('privatekey'), $m->actors[0]->get('publickey')]);
    }

    /** 3k createdon is set */
    public function test_actor_create_createdon_is_set(): void
    {
        [$m] = self::createEnv();
        self::assertTrue($m->actors[0]->get('createdon') > 0);
    }

    /** 3l idempotent create returns the existing actor */
    public function test_actor_create_idempotent_returns_the_existing_actor(): void
    {
        [$m] = self::createEnv();
        $actor = $m->actors[0];
        self::runP(ActorCreate::class, $m, ['user' => 5, 'type' => 'Group', 'fullname' => 'Ignored']);
        self::assertSame([1, true], [count($m->actors), $m->actors[0] === $actor]);
    }

    /** 3m idempotent create succeeds */
    public function test_actor_create_idempotent_succeeds(): void
    {
        [$m] = self::createEnv();
        $idempotent = self::runP(ActorCreate::class, $m, ['user' => 5, 'type' => 'Group', 'fullname' => 'Ignored']);
        self::assertTrue($idempotent['success']);
    }

    /** 3n idempotent create keeps the stored type */
    public function test_actor_create_idempotent_keeps_the_stored_type(): void
    {
        [$m] = self::createEnv();
        $idempotent = self::runP(ActorCreate::class, $m, ['user' => 5, 'type' => 'Group', 'fullname' => 'Ignored']);
        self::assertSame('Service', $idempotent['object']['type']);
    }

    /** 3o idempotent create does not add rows */
    public function test_actor_create_idempotent_does_not_add_rows(): void
    {
        [$m] = self::createEnv();
        self::runP(ActorCreate::class, $m, ['user' => 5, 'type' => 'Group', 'fullname' => 'Ignored']);
        self::assertSame(1, count($m->actors));
    }

    /** @return ConditionModx the default-type env of section 3 (3p-3x) */
    private static function createDefaultEnv(): ConditionModx
    {
        $m = self::env();
        self::login($m);
        self::addUser($m, 1, 'site-admin', 'Site Admin');
        self::addActor($m, ['user' => 1, 'username' => 'site-admin', 'fullname' => 'Site Admin', 'privatekey' => 'PRIVKEY-1']);
        self::addUser($m, 5, 'dave', 'Dave Smith');
        return $m;
    }

    /** 3p default type is Person */
    public function test_actor_create_default_type_is_person(): void
    {
        $m = self::createDefaultEnv();
        $response = self::runP(ActorCreate::class, $m, ['user' => 5, 'fullname' => 'Dave']);
        self::assertSame('Person', $response['object']['type']);
    }

    /** 3q default checkbox is 0 */
    public function test_actor_create_default_checkbox_is_0(): void
    {
        $m = self::createDefaultEnv();
        $response = self::runP(ActorCreate::class, $m, ['user' => 5, 'fullname' => 'Dave']);
        self::assertSame(0, $response['object']['manuallyApprovesFollowers']);
    }

    /** 3r a second unique user gets its own username */
    public function test_actor_create_second_unique_user_gets_its_own_username(): void
    {
        $m = self::createDefaultEnv();
        $response = self::runP(ActorCreate::class, $m, ['user' => 5, 'fullname' => 'Dave']);
        self::assertSame('dave', $response['object']['username']);
    }

    /** 3s a taken username gets a suffix */
    public function test_actor_create_taken_username_gets_a_suffix(): void
    {
        $m = self::createDefaultEnv();
        self::runP(ActorCreate::class, $m, ['user' => 5, 'fullname' => 'Dave']);
        self::addUser($m, 6, 'dave', 'Dave Too');
        $response = self::runP(ActorCreate::class, $m, ['user' => 6]);
        self::assertSame('dave-2', $response['object']['username']);
    }

    /** 3t unknown user is rejected */
    public function test_actor_create_unknown_user_is_rejected(): void
    {
        $m = self::createDefaultEnv();
        $response = self::runP(ActorCreate::class, $m, ['user' => 999, 'fullname' => 'Ghost']);
        self::assertFalse($response['success']);
    }

    /** 3u unknown user error field */
    public function test_actor_create_unknown_user_error_field(): void
    {
        $m = self::createDefaultEnv();
        $response = self::runP(ActorCreate::class, $m, ['user' => 999, 'fullname' => 'Ghost']);
        self::assertSame('user', $response['errors'][0]['id']);
    }

    /** 3v invalid type is rejected */
    public function test_actor_create_invalid_type_is_rejected(): void
    {
        $m = self::createDefaultEnv();
        self::addUser($m, 7, 'banana-user');
        $response = self::runP(ActorCreate::class, $m, ['user' => 7, 'type' => 'Banana']);
        self::assertFalse($response['success']);
    }

    /** 3w invalid type error field */
    public function test_actor_create_invalid_type_error_field(): void
    {
        $m = self::createDefaultEnv();
        self::addUser($m, 7, 'banana-user');
        $response = self::runP(ActorCreate::class, $m, ['user' => 7, 'type' => 'Banana']);
        self::assertSame('type', $response['errors'][0]['id']);
    }

    /** 3w2 the rejected create added no actor */
    public function test_actor_create_rejected_added_no_actor(): void
    {
        $m = self::createDefaultEnv();
        self::runP(ActorCreate::class, $m, ['user' => 5, 'fullname' => 'Dave']);
        self::addUser($m, 6, 'dave', 'Dave Too');
        self::runP(ActorCreate::class, $m, ['user' => 6]);
        self::addUser($m, 7, 'banana-user');
        self::runP(ActorCreate::class, $m, ['user' => 7, 'type' => 'Banana']);
        self::assertSame(3, count($m->actors));
    }

    /** 3x missing user is rejected */
    public function test_actor_create_missing_user_is_rejected(): void
    {
        $m = self::createDefaultEnv();
        $response = self::runP(ActorCreate::class, $m, ['fullname' => 'Nobody']);
        self::assertFalse($response['success']);
    }

    // --- 4. actor update from grid ------------------------------------------

    /** @return array{0: ConditionModx, 1: FakeActor} the update env of section 4 */
    private static function updateEnv(): array
    {
        $m = self::env();
        self::login($m);
        self::addUser($m, 5, 'dave', 'Dave Smith');
        $actor = self::addActor($m, ['user' => 5, 'username' => 'dave', 'fullname' => 'Dave', 'profile' => '', 'icon' => '', 'type' => 'Person', 'manuallyApprovesFollowers' => 0, 'privatekey' => 'PRIVKEY-1', 'publickey' => 'PUBKEY-1']);
        $row = ['id' => $actor->get('id'), 'user' => 99, 'username' => 'hacked', 'privatekey' => 'EVIL', 'publickey' => 'EVILPUB', 'type' => 'Service', 'fullname' => 'Dave Smith', 'profile' => 'https://social.mysite.tld/~dave', 'icon' => 'dave.png', 'manuallyApprovesFollowers' => true, 'createdon' => 12345];
        $response = self::runP(ActorUpdateFromGrid::class, $m, ['data' => json_encode($row)]);
        return [$m, $response, $actor];
    }

    /** 4a update succeeds */
    public function test_actor_update_succeeds(): void
    {
        [, $response] = self::updateEnv();
        self::assertTrue($response['success']);
    }

    /** 4b fullname updated */
    public function test_actor_update_fullname_updated(): void
    {
        [, $response] = self::updateEnv();
        self::assertSame('Dave Smith', $response['object']['fullname']);
    }

    /** 4c type updated */
    public function test_actor_update_type_updated(): void
    {
        [, $response] = self::updateEnv();
        self::assertSame('Service', $response['object']['type']);
    }

    /** 4d checkbox true normalizes to 1 */
    public function test_actor_update_checkbox_true_normalizes_to_1(): void
    {
        [, $response] = self::updateEnv();
        self::assertSame(1, $response['object']['manuallyApprovesFollowers']);
    }

    /** 4e profile updated */
    public function test_actor_update_profile_updated(): void
    {
        [, $response] = self::updateEnv();
        self::assertSame('https://social.mysite.tld/~dave', $response['object']['profile']);
    }

    /** 4f the response row has no privatekey */
    public function test_actor_update_response_has_no_privatekey(): void
    {
        [, $response] = self::updateEnv();
        self::assertFalse(isset($response['object']['privatekey']));
    }

    /** 4g username change ignored */
    public function test_actor_update_username_change_ignored(): void
    {
        [, , $actor] = self::updateEnv();
        self::assertSame('dave', $actor->get('username'));
    }

    /** 4h the owner may be reassigned */
    public function test_actor_update_applies_the_owner_change(): void
    {
        [, , $actor] = self::updateEnv();
        self::assertSame(99, $actor->get('user'));
    }

    /** 4i injected privatekey ignored */
    public function test_actor_update_injected_privatekey_ignored(): void
    {
        [, , $actor] = self::updateEnv();
        self::assertSame('PRIVKEY-1', $actor->get('privatekey'));
    }

    /** 4j injected publickey ignored */
    public function test_actor_update_injected_publickey_ignored(): void
    {
        [, , $actor] = self::updateEnv();
        self::assertSame('PUBKEY-1', $actor->get('publickey'));
    }

    /** 4k createdon untouched */
    public function test_actor_update_createdon_untouched(): void
    {
        [, , $actor] = self::updateEnv();
        self::assertSame(0, $actor->get('createdon'));
    }

    /** 4l username tampering is logged as a warning */
    public function test_actor_update_username_tampering_warned(): void
    {
        [$m] = self::updateEnv();
        self::assertTrue(self::warnsContaining($m, 'username') >= 1);
    }

    /** @return array{0: ConditionModx, 1: FakeActor} the second-update env */
    private static function updateSecondEnv(): array
    {
        $m = self::env();
        self::login($m);
        self::addUser($m, 5, 'dave', 'Dave Smith');
        $actor = self::addActor($m, ['user' => 5, 'username' => 'dave', 'fullname' => 'Dave', 'profile' => '', 'icon' => '', 'type' => 'Person', 'manuallyApprovesFollowers' => 0, 'privatekey' => 'PRIVKEY-1', 'publickey' => 'PUBKEY-1']);
        self::runP(ActorUpdateFromGrid::class, $m, ['data' => json_encode(['id' => $actor->get('id'), 'user' => 99, 'username' => 'hacked', 'type' => 'Service', 'fullname' => 'Dave Smith', 'manuallyApprovesFollowers' => true])]);
        return [$m, $actor];
    }

    /** 4m a row that only changes the owner applies it */
    public function test_actor_update_user_only_change_applies(): void
    {
        [, $actor] = self::updateSecondEnv();
        self::runP(\MatDave\ActivityPub\Processors\Actor\UpdateFromGrid::class, self::$modx, ['data' => json_encode(['id' => $actor->get('id'), 'user' => 12345])]);
        self::assertSame(12345, $actor->get('user'));
    }

    /** 4n a row without type keeps the stored type */
    public function test_actor_update_without_type_keeps_the_stored_type(): void
    {
        [, $actor] = self::updateSecondEnv();
        self::runP(\MatDave\ActivityPub\Processors\Actor\UpdateFromGrid::class, self::$modx, ['data' => json_encode(['id' => $actor->get('id'), 'user' => 12345])]);
        self::assertSame('Service', $actor->get('type'));
    }

    /** 4o a row without the checkbox keeps its value */
    public function test_actor_update_without_checkbox_keeps_its_value(): void
    {
        [, $actor] = self::updateSecondEnv();
        self::runP(\MatDave\ActivityPub\Processors\Actor\UpdateFromGrid::class, self::$modx, ['data' => json_encode(['id' => $actor->get('id'), 'user' => 12345])]);
        self::assertSame(1, $actor->get('manuallyApprovesFollowers'));
    }

    /** 4p missing data fails */
    public function test_actor_update_missing_data_fails(): void
    {
        $m = self::env();
        self::login($m);
        $response = self::runP(ActorUpdateFromGrid::class, $m, []);
        self::assertFalse($response['success']);
    }

    /** 4q broken data fails */
    public function test_actor_update_broken_data_fails(): void
    {
        $m = self::env();
        self::login($m);
        $response = self::runP(ActorUpdateFromGrid::class, $m, ['data' => 'not-json']);
        self::assertFalse($response['success']);
    }

    /** 4r unknown actor fails */
    public function test_actor_update_unknown_actor_fails(): void
    {
        $m = self::env();
        self::login($m);
        $response = self::runP(ActorUpdateFromGrid::class, $m, ['data' => json_encode(['id' => 404])]);
        self::assertFalse($response['success']);
    }

    // --- 5. actor remove ----------------------------------------------------

    /** @return ConditionModx the removal env of section 5 */
    private static function removeEnv(): ConditionModx
    {
        $m = self::env();
        self::login($m);
        self::addUser($m, 1, 'site-admin', 'Site Admin');
        self::addActor($m, ['user' => 1, 'username' => 'site-admin']);
        self::addActor($m, ['user' => 0, 'username' => 'gone', 'id' => 2]);
        self::addFollower($m, ['actor' => 2, 'user' => 'https://remote.example/bob', 'approved' => 0]);
        self::addFollower($m, ['actor' => 2, 'user' => 'https://remote.example/carol', 'approved' => 1]);
        self::addFollower($m, ['actor' => 1, 'user' => 'https://remote.example/erin', 'approved' => 1]);
        self::addActivity($m, ['actor' => 2, 'resource' => 42, 'createdon' => 10]);
        self::addActivity($m, ['actor' => 2, 'resource' => 43, 'createdon' => 20]);
        self::addActivity($m, ['actor' => 1, 'resource' => 42, 'createdon' => 30]);
        return $m;
    }

    /** 5a remove succeeds */
    public function test_actor_remove_succeeds(): void
    {
        $m = self::removeEnv();
        self::assertTrue(self::runP(ActorRemove::class, $m, ['id' => 2])['success']);
    }

    /** 5b the actor survives as a soft-deleted row */
    public function test_actor_remove_actor_is_gone(): void
    {
        $m = self::removeEnv();
        self::runP(ActorRemove::class, $m, ['id' => 2]);
        self::assertSame(2, count($m->actors));
        self::assertGreaterThan(0, (int)$m->actors[1]->get('deletedon'));
    }

    /** 5c its followers are kept until the purge */
    public function test_actor_remove_followers_cascaded(): void
    {
        $m = self::removeEnv();
        self::runP(ActorRemove::class, $m, ['id' => 2]);
        self::assertSame(3, count($m->followers));
    }

    /** 5d its activities are kept until the purge */
    public function test_actor_remove_activities_cascaded(): void
    {
        $m = self::removeEnv();
        self::runP(ActorRemove::class, $m, ['id' => 2]);
        self::assertSame(3, count($m->activities));
    }

    /** 5e the other actor keeps its follower */
    public function test_actor_remove_the_other_actor_keeps_its_follower(): void
    {
        $m = self::removeEnv();
        self::runP(ActorRemove::class, $m, ['id' => 2]);
        $uris = array_map(static fn ($row): string => (string)$row->get('user'), $m->followers);
        self::assertContains('https://remote.example/erin', $uris);
    }

    /** 5f the other actor keeps its activity */
    public function test_actor_remove_the_other_actor_keeps_its_activity(): void
    {
        $m = self::removeEnv();
        self::runP(ActorRemove::class, $m, ['id' => 2]);
        $actors = array_map(static fn ($row): int => (int)$row->get('actor'), $m->activities);
        self::assertSame([2, 2, 1], $actors);
    }

    /** 5g the removal is logged as a manager action */
    public function test_actor_remove_logged_as_a_manager_action(): void
    {
        $m = self::removeEnv();
        self::runP(ActorRemove::class, $m, ['id' => 2]);
        self::assertSame(['activitypub.actor_delete', true], [
            $m->managerLogs[0]->get('action'),
            str_contains((string)$m->managerLogs[0]->get('classKey'), 'Actor'),
        ]);
    }

    /** 5h unknown actor fails */
    public function test_actor_remove_unknown_actor_fails(): void
    {
        $m = self::removeEnv();
        self::runP(ActorRemove::class, $m, ['id' => 2]);
        self::assertFalse(self::runP(ActorRemove::class, $m, ['id' => 999])['success']);
    }

    /** 5i remove multiple stops on a missing id (fails) */
    public function test_actor_remove_multiple_stops_on_a_missing_id(): void
    {
        $m = self::removeEnv();
        self::runP(ActorRemove::class, $m, ['id' => 2]);
        self::assertFalse(self::runP(ActorRemoveMultiple::class, $m, ['actors' => '1,99'])['success']);
    }

    /** 5i2 remove multiple message */
    public function test_actor_remove_multiple_message(): void
    {
        $m = self::removeEnv();
        self::runP(ActorRemove::class, $m, ['id' => 2]);
        self::assertSame('activitypub.actor_err_nfs', self::runP(ActorRemoveMultiple::class, $m, ['actors' => '1,99'])['message']);
    }

    /** 5j the valid id before the missing one was soft-deleted */
    public function test_actor_remove_multiple_removed_the_valid_id(): void
    {
        $m = self::removeEnv();
        self::runP(ActorRemove::class, $m, ['id' => 2]);
        self::runP(ActorRemoveMultiple::class, $m, ['actors' => '1,99']);
        self::assertSame(2, count($m->actors));
        foreach ($m->actors as $actor) {
            self::assertGreaterThan(0, (int)$actor->get('deletedon'));
        }
    }

    /** 5k remove multiple keeps the followers until the purge */
    public function test_actor_remove_multiple_cascades_the_rest(): void
    {
        $m = self::removeEnv();
        self::runP(ActorRemove::class, $m, ['id' => 2]);
        self::runP(ActorRemoveMultiple::class, $m, ['actors' => '1,99']);
        self::assertSame(3, count($m->followers));
    }

    /** 5l no ids fails */
    public function test_actor_remove_multiple_no_ids_fails(): void
    {
        $m = self::removeEnv();
        self::assertFalse(self::runP(ActorRemoveMultiple::class, $m, [])['success']);
    }

    // --- 12. the login check -------------------------------------------------

    /** 12a create without a login fails */
    public function test_create_without_a_login_fails(): void
    {
        $m = self::env();
        self::assertFalse(self::runP(ActorCreate::class, $m, ['user' => 5])['success']);
    }

    /** 12b update for an anonymous user fails */
    public function test_update_for_an_anonymous_user_fails(): void
    {
        $m = self::env();
        $m->user = new GridFakeUser([]);
        self::assertFalse(self::runP(ActorUpdateFromGrid::class, $m, ['data' => json_encode(['id' => 1])])['success']);
    }

    /** 12c remove without a login fails */
    public function test_remove_without_a_login_fails(): void
    {
        $m = self::env();
        self::assertFalse(self::runP(ActorRemove::class, $m, ['id' => 1])['success']);
    }

    /** 12d the combo without a login returns nothing */
    public function test_the_combo_without_a_login_returns_nothing(): void
    {
        $m = self::env();
        self::assertFalse(self::runList(UserGetList::class, $m)['success']);
    }

    /** 12e the type combo without a login returns nothing */
    public function test_the_type_combo_without_a_login_returns_nothing(): void
    {
        $m = self::env();
        self::assertFalse(self::runList(ComboActorType::class, $m)['success']);
    }

    /** 12f the type combo with a login works */
    public function test_the_type_combo_with_a_login_works(): void
    {
        $m = self::env();
        self::login($m);
        self::assertTrue(self::runList(ComboActorType::class, $m)['success']);
    }

    // --- 13. lexicon strings for the 5b ui ----------------------------------

    /** 13 every key the manager grids and windows need */
    public static function lexiconKeysProvider(): array
    {
        return array_map(fn (string $key) => [$key], [
            'activitypub.actor.create', 'activitypub.actor.update', 'activitypub.actor_exists',
            'activitypub.field.user', 'activitypub.field.follower', 'activitypub.field.approved',
            'activitypub.field.target', 'activitypub.field.remoteid', 'activitypub.field.manuallyApprovesFollowers',
            'activitypub.follower.approve', 'activitypub.follower.unapprove',
            'activitypub.manage.follower', 'activitypub.manage.follower_desc',
            'activitypub.manage.inbound', 'activitypub.manage.inbound_desc',
            'activitypub.actor_remove_confirm', 'activitypub.actor_remove_multiple_confirm',
            'activitypub.follower_remove_confirm', 'activitypub.follower_remove_multiple_confirm',
            'activitypub.inbound_remove_confirm', 'activitypub.inbound_remove_multiple_confirm',
            'activitypub.activity_remove_confirm', 'activitypub.activity_remove_multiple_confirm',
            'activitypub.actor_err_ns', 'activitypub.actor_err_nfs', 'activitypub.actor_err_save', 'activitypub.actor_err_remove',
            'activitypub.follower_err_ns', 'activitypub.follower_err_nfs', 'activitypub.follower_err_save', 'activitypub.follower_err_remove',
            'activitypub.inbound_err_ns', 'activitypub.inbound_err_nfs', 'activitypub.inbound_err_remove',
            'activitypub.activity_err_ns', 'activitypub.activity_err_nfs', 'activitypub.activity_err_remove',
            'activitypub.user_err_ns', 'activitypub.user_err_nf', 'activitypub.actor_err_type',
            'activitypub.combo.empty.directive',
        ]);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('lexiconKeysProvider')]
    public function test_lexicon_key_exists(string $key): void
    {
        $lexiconFile = __DIR__ . '/../../../lexicon/en/default.inc.php';
        $lexicon = (static function () use ($lexiconFile): array {
            require $lexiconFile;
            return $_lang;
        })();
        self::assertArrayHasKey($key, $lexicon);
    }
}

/** The user row of this suite: the two combo relations are real properties. */
class GridFakeUser extends FakeUser
{
    public ?FakeProfile $profile = null;
    public ?FakeActor $actor = null;

    public function toArray($keyPrefix = '', $rawValues = false, $excludeLazy = false, $includeRelated = false)
    {
        return $this->data;
    }
}

/** The joined manager profile of the user combo. */
class FakeProfile extends modUserProfile
{
    use \MatDave\ActivityPub\Tests\Support\Fakes\ArrayRow;

    protected function defaults(): array
    {
        return ['id' => null, 'internalKey' => 0, 'fullname' => '', 'email' => ''];
    }

    protected function &store(): array
    {
        return $this->modx->profiles;
    }

    protected function idBase(): int
    {
        return 900;
    }
}

<?php

namespace MatDave\ActivityPub\Tests\Unit\Service;

use GuzzleHttp\Psr7\Response;
use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Model\ActorAlias;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Tests\Support\ConditionModx;
use MatDave\ActivityPub\Tests\Support\FakeModx;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActor;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActorAlias;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeFollower;
use MatDave\ActivityPub\Tests\Support\Http;
use MatDave\ActivityPub\Tests\Support\Keys;
use MatDave\ActivityPub\Tests\Support\MemoryDeliveryQueueStore;
use MatDave\ActivityPub\Tests\Support\RequestLog;
use MatDave\ActivityPub\Tests\Support\Seeds;
use MatDave\ActivityPub\Utils\ActivityBuilder;
use MatDave\ActivityPub\Utils\ActorDocument;
use MatDave\ActivityPub\Utils\Delivery;
use MatDave\ActivityPub\Utils\DeliveryQueue;
use MODX\Revolution\modX;
use PHPUnit\Framework\TestCase;

/**
 * Renaming an actor's username: the alias resolver, the allocation rule that
 * reserves retired names forever, the rename state machine and its failure
 * guarantees, the Update{Person} fanout and the purge that keeps the
 * reservations while the actor row goes.
 */
final class ActorRenameTest extends TestCase
{
    private const OLD_OWNER = 'https://social.mysite.tld/activitypub/users/alice';
    private const NEW_OWNER = 'https://social.mysite.tld/activitypub/users/alicia';
    private const BOB = 'https://remote.example/users/bob';
    private const CAROL = 'https://remote.example/users/carol';
    private const FAKE_PEM = "-----BEGIN PUBLIC KEY-----\nDUMMY\n-----END PUBLIC KEY-----";

    private static function service(FakeModx $modx): Service
    {
        $svc = (new \ReflectionClass(Service::class))->newInstanceWithoutConstructor();
        $svc->modx = $modx;
        $modx->services->items['activitypub'] = $svc;
        return $svc;
    }

    private static function actor(FakeModx $modx, array $data = []): FakeActor
    {
        $keys = Keys::generate();
        $actor = new FakeActor($data + [
            'id' => 1,
            'user' => 1,
            'username' => 'alice',
            'fullname' => 'Alice',
            'type' => 'Person',
            'privatekey' => $keys['private'],
            'publickey' => $keys['public'],
            'createdon' => 100,
        ]);
        $actor->modx = $modx;
        $modx->actors[] = $actor;
        return $actor;
    }

    private static function alias(FakeModx $modx, int $actorId, string $username): FakeActorAlias
    {
        $row = new FakeActorAlias(['actor' => $actorId, 'username' => $username, 'createdon' => 100]);
        $row->modx = $modx;
        $modx->actorAliases[] = $row;
        return $row;
    }

    private static function follower(FakeModx $modx, string $uri, int $approved = 1, int $actorId = 1): FakeFollower
    {
        $row = new FakeFollower(['actor' => $actorId, 'user' => $uri, 'approved' => $approved, 'createdon' => 100]);
        $row->modx = $modx;
        $modx->followers[] = $row;
        return $row;
    }

    /**
     * The federation environment: a real Delivery over the recorded client
     * and the in-memory queue, exactly the actor deletion harness.
     *
     * @return array{0: FakeModx, 1: FakeActor, 2: Service, 3: MemoryDeliveryQueueStore, 4: RequestLog}
     */
    private function federationEnv(array $responses, array $config = []): array
    {
        $log = new RequestLog();
        $modx = new ConditionModx($config + ['site_url' => Seeds::SITE_URL]);
        $modx->existingTables[] = 'modx_ap_delivery';
        $actor = self::actor($modx);
        $store = new MemoryDeliveryQueueStore();
        $queue = new DeliveryQueue($modx, $store);
        $delivery = new Delivery($modx, Http::client($responses, $log), $config);
        $delivery->setQueue($queue);
        $svc = self::service($modx);
        $svc->setDelivery($delivery);
        $svc->setDeliveryQueue($queue);
        return [$modx, $actor, $svc, $store, $log];
    }

    private static function followerDoc(string $uri, string $inbox, ?string $sharedInbox = null): Response
    {
        return Http::jsonResponse(Seeds::remoteActorDoc($uri, $inbox, self::FAKE_PEM, $sharedInbox));
    }

    // --- the resolver -----------------------------------------------------

    public function test_a_current_username_resolves(): void
    {
        $modx = new FakeModx(['site_url' => Seeds::SITE_URL]);
        $actor = self::actor($modx);

        self::assertSame($actor, self::service($modx)->actorForUsername('alice'));
    }

    public function test_a_retired_username_resolves_to_the_actor(): void
    {
        $modx = new FakeModx(['site_url' => Seeds::SITE_URL]);
        $actor = self::actor($modx, ['username' => 'alicia']);
        self::alias($modx, (int)$actor->get('id'), 'alice');

        self::assertSame($actor, self::service($modx)->actorForUsername('alice'));
    }

    public function test_an_unknown_username_resolves_to_null(): void
    {
        $modx = new FakeModx(['site_url' => Seeds::SITE_URL]);
        self::actor($modx);

        self::assertNull(self::service($modx)->actorForUsername('nobody'));
        self::assertNull(self::service($modx)->actorForUsername(''));
    }

    public function test_the_resolver_is_case_insensitive_on_both_sides(): void
    {
        $modx = new FakeModx(['site_url' => Seeds::SITE_URL]);
        $actor = self::actor($modx, ['username' => 'Alice']);
        self::alias($modx, (int)$actor->get('id'), 'AliceOld');

        $svc = self::service($modx);

        // the fake folds the username columns like the MySQL *_ci collation,
        // so the resolver needs no in-PHP fallback (and issues no scan)
        self::assertSame($actor, $modx->getObject(FakeActor::class, ['username' => 'alice']));
        self::assertSame($actor, $svc->actorForUsername('alice'));
        self::assertSame($actor, $svc->actorForUsername('ALICE'));
        self::assertSame($actor, $svc->actorForUsername('aliceold'));
        self::assertSame($actor, $svc->actorForUsername('ALICEOLD'));
    }

    public function test_a_username_miss_is_two_point_lookups_and_no_scan(): void
    {
        $modx = new FakeModx(['site_url' => Seeds::SITE_URL]);
        self::actor($modx);
        $svc = self::service($modx);
        $modx->reads = [];

        self::assertNull($svc->actorForUsername('nobody'));

        // one indexed read per table (ap_actor, then ap_actor_alias), no
        // getIterator: the cost of an unknown public username is constant,
        // never a walk over every actor row
        self::assertSame([
            ['getObject', Actor::class],
            ['getObject', ActorAlias::class],
        ], $modx->reads);
    }

    public function test_a_retired_name_never_shadows_a_live_one(): void
    {
        $modx = new FakeModx(['site_url' => Seeds::SITE_URL]);
        $live = self::actor($modx, ['username' => 'alice']);
        $other = self::actor($modx, ['id' => 2, 'user' => 2, 'username' => 'bob']);
        self::alias($modx, (int)$other->get('id'), 'alice');

        self::assertSame($live, self::service($modx)->actorForUsername('alice'));
    }

    public function test_before_the_alias_table_exists_only_current_names_resolve(): void
    {
        $modx = new FakeModx(['site_url' => Seeds::SITE_URL]);
        $modx->existingTables = ['modx_ap_actor', 'modx_ap_activity'];
        $actor = self::actor($modx, ['username' => 'alicia']);
        self::alias($modx, (int)$actor->get('id'), 'alice');

        $svc = self::service($modx);

        self::assertFalse($svc->actorAliasReady());
        self::assertNull($svc->actorForUsername('alice'));
        self::assertSame($actor, $svc->actorForUsername('alicia'));
    }

    // --- allocation -------------------------------------------------------

    public function test_a_retired_name_is_never_allocated_again(): void
    {
        $modx = new FakeModx(['site_url' => Seeds::SITE_URL]);
        $actor = self::actor($modx, ['username' => 'alicia']);
        self::alias($modx, (int)$actor->get('id'), 'alice');
        $svc = self::service($modx);

        self::assertTrue($svc->usernameTaken('alice'));
        self::assertTrue($svc->usernameTaken('ALICE'));
        self::assertSame('alice-2', $svc->uniqueUsername('alice'));
    }

    public function test_a_live_name_is_allocated_with_the_existing_suffix(): void
    {
        $modx = new FakeModx(['site_url' => Seeds::SITE_URL]);
        self::actor($modx, ['username' => 'alice']);
        self::actor($modx, ['id' => 2, 'user' => 2, 'username' => 'alice-2']);

        self::assertSame('alice-3', self::service($modx)->uniqueUsername('alice'));
    }

    public function test_the_suffix_skips_both_tables_together(): void
    {
        $modx = new FakeModx(['site_url' => Seeds::SITE_URL]);
        $actor = self::actor($modx, ['username' => 'alicia']);
        self::alias($modx, (int)$actor->get('id'), 'alice');
        self::alias($modx, (int)$actor->get('id'), 'alice-2');

        self::assertSame('alice-3', self::service($modx)->uniqueUsername('alice'));
    }

    public function test_a_new_actor_cannot_be_created_with_a_retired_name(): void
    {
        $modx = new FakeModx(['site_url' => Seeds::SITE_URL, 'activitypub.nodeName' => '']);
        $modx->users = [['id' => 1], ['id' => 2]];
        $first = self::actor($modx, ['username' => 'alicia']);
        self::alias($modx, (int)$first->get('id'), 'alice');
        $svc = self::service($modx);

        $created = $svc->ensureUserActor(Seeds::user(2, 'alice'));

        self::assertSame('alice-2', $created->get('username'));
    }

    // --- the rename state machine ----------------------------------------

    public function test_a_rename_writes_the_alias_and_the_new_username(): void
    {
        $modx = new FakeModx(['site_url' => Seeds::SITE_URL]);
        $actor = self::actor($modx);

        $result = self::service($modx)->renameActor($actor, 'alicia');

        self::assertSame([
            'ok' => true,
            'error' => null,
            'alias' => 'alice',
            'username' => 'alicia',
            'owner' => self::NEW_OWNER,
            'queued' => 0,
            'sent' => 0,
            'failed' => 0,
        ], $result);
        self::assertSame('alicia', $actor->get('username'));
        self::assertCount(1, $modx->actorAliases);
        self::assertSame('alice', $modx->actorAliases[0]->get('username'));
        self::assertSame(1, (int)$modx->actorAliases[0]->get('actor'));
        self::assertSame([$actor], $modx->actors);
        self::assertSame(['alice'], self::service($modx)->retiredUsernames($actor));
    }

    public function test_the_actors_followers_survive_a_rename(): void
    {
        $modx = new FakeModx(['site_url' => Seeds::SITE_URL]);
        $actor = self::actor($modx);
        self::follower($modx, self::BOB);

        self::service($modx)->renameActor($actor, 'alicia');

        self::assertCount(1, $modx->followers);
        self::assertSame(1, (int)$modx->followers[0]->get('actor'));
    }

    public function test_renaming_to_the_same_name_is_a_no_op(): void
    {
        $modx = new FakeModx(['site_url' => Seeds::SITE_URL]);
        $actor = self::actor($modx);

        $result = self::service($modx)->renameActor($actor, 'alice');

        self::assertFalse($result['ok']);
        self::assertSame('unchanged', $result['error']);
        self::assertSame('alice', $actor->get('username'));
        self::assertSame(0, $actor->saved);
        self::assertSame([], $modx->actorAliases);
    }

    public function test_a_case_only_change_of_a_legacy_name_is_unchanged(): void
    {
        $modx = new FakeModx(['site_url' => Seeds::SITE_URL]);
        $actor = self::actor($modx, ['username' => 'Alice']);

        $result = self::service($modx)->renameActor($actor, 'alice');

        self::assertSame('unchanged', $result['error']);
        self::assertSame('Alice', $actor->get('username'));
    }

    /** @return array<string, array{0: string}> */
    public static function invalidUsernameProvider(): array
    {
        return [
            'empty' => [''],
            'spaces only' => ['   '],
            'uppercase' => ['Alice'],
            'underscore' => ['alice_old'],
            'at sign' => ['alice@example'],
            'slash' => ['alice/old'],
            'dot' => ['alice.old'],
            'too long' => [str_repeat('a', 91)],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('invalidUsernameProvider')]
    public function test_an_invalid_username_is_refused(string $username): void
    {
        $modx = new FakeModx(['site_url' => Seeds::SITE_URL]);
        $actor = self::actor($modx);

        $result = self::service($modx)->renameActor($actor, $username);

        self::assertFalse($result['ok']);
        self::assertSame('invalid_username', $result['error']);
        self::assertSame('alice', $actor->get('username'));
        self::assertSame([], $modx->actorAliases);
    }

    public function test_a_live_username_cannot_be_taken(): void
    {
        $modx = new FakeModx(['site_url' => Seeds::SITE_URL]);
        $actor = self::actor($modx);
        self::actor($modx, ['id' => 2, 'user' => 2, 'username' => 'bob']);

        $result = self::service($modx)->renameActor($actor, 'bob');

        self::assertSame('taken', $result['error']);
        self::assertSame('alice', $actor->get('username'));
        self::assertSame([], $modx->actorAliases);
    }

    public function test_a_retired_username_cannot_be_taken(): void
    {
        $modx = new FakeModx(['site_url' => Seeds::SITE_URL]);
        $actor = self::actor($modx);
        $other = self::actor($modx, ['id' => 2, 'user' => 2, 'username' => 'bob']);
        self::alias($modx, (int)$other->get('id'), 'carol');

        $result = self::service($modx)->renameActor($actor, 'carol');

        self::assertSame('taken', $result['error']);
        self::assertSame('alice', $actor->get('username'));
    }

    public function test_an_actor_can_reclaim_a_name_it_retired(): void
    {
        $modx = new FakeModx(['site_url' => Seeds::SITE_URL]);
        $actor = self::actor($modx);
        $svc = self::service($modx);

        $away = $svc->renameActor($actor, 'alicia');
        $back = $svc->renameActor($actor, 'alice');

        self::assertTrue($away['ok']);
        self::assertTrue($back['ok']);
        self::assertSame('alicia', $back['alias']);
        self::assertSame('alice', $actor->get('username'));
        // the reclaimed row is deleted; exactly the name just retired remains
        self::assertCount(1, $modx->actorAliases);
        $remaining = array_values($modx->actorAliases)[0];
        self::assertSame('alicia', $remaining->get('username'));
        self::assertSame(1, (int)$remaining->get('actor'));
        self::assertSame(['alicia'], $svc->retiredUsernames($actor));
        self::assertSame($actor, $svc->actorForUsername('alicia'));
        self::assertSame($actor, $svc->actorForUsername('alice'));
        self::assertSame([self::NEW_OWNER], $svc->actorUpdateActivity($actor)['object']['alsoKnownAs']);
    }

    public function test_reclaiming_twice_keeps_the_alias_table_exact(): void
    {
        $modx = new FakeModx(['site_url' => Seeds::SITE_URL]);
        $actor = self::actor($modx);
        $svc = self::service($modx);

        $svc->renameActor($actor, 'alicia');
        $svc->renameActor($actor, 'alice');
        $again = $svc->renameActor($actor, 'alicia');

        self::assertTrue($again['ok']);
        self::assertSame('alicia', $actor->get('username'));
        self::assertSame(['alice'], $svc->retiredUsernames($actor));
    }

    public function test_the_reclaim_exemption_covers_only_that_actors_aliases(): void
    {
        $modx = new FakeModx(['site_url' => Seeds::SITE_URL]);
        $actor = self::actor($modx, ['username' => 'alicia']);
        self::alias($modx, (int)$actor->get('id'), 'alice');
        $svc = self::service($modx);

        self::assertTrue($svc->usernameTaken('alice'));
        self::assertFalse($svc->usernameTaken('alice', (int)$actor->get('id')));
    }

    public function test_another_actor_cannot_take_a_name_after_a_reclaim(): void
    {
        $modx = new FakeModx(['site_url' => Seeds::SITE_URL]);
        $actor = self::actor($modx);
        $other = self::actor($modx, ['id' => 2, 'user' => 2, 'username' => 'bob']);
        $svc = self::service($modx);

        $svc->renameActor($actor, 'alicia');
        $svc->renameActor($actor, 'alice');

        // alice is live again and alicia is retired: both stay taken
        self::assertSame('taken', $svc->renameActor($other, 'alice')['error']);
        self::assertSame('taken', $svc->renameActor($other, 'alicia')['error']);
        self::assertSame('bob', $other->get('username'));
    }

    public function test_a_third_party_alias_is_still_blocked_when_reclaiming(): void
    {
        $modx = new FakeModx(['site_url' => Seeds::SITE_URL]);
        $actor = self::actor($modx);
        $other = self::actor($modx, ['id' => 2, 'user' => 2, 'username' => 'bob']);
        self::alias($modx, (int)$actor->get('id'), 'alicia');
        self::alias($modx, (int)$other->get('id'), 'carol');

        $result = self::service($modx)->renameActor($actor, 'carol');

        self::assertSame('taken', $result['error']);
        self::assertSame('alice', $actor->get('username'));
        self::assertCount(2, $modx->actorAliases);
    }

    public function test_an_own_alias_never_releases_another_actors_live_name(): void
    {
        $modx = new FakeModx(['site_url' => Seeds::SITE_URL]);
        $actor = self::actor($modx);
        self::actor($modx, ['id' => 2, 'user' => 2, 'username' => 'bob']);
        self::alias($modx, (int)$actor->get('id'), 'bob');

        $result = self::service($modx)->renameActor($actor, 'bob');

        self::assertSame('taken', $result['error']);
        self::assertSame('alice', $actor->get('username'));
    }

    public function test_a_failed_reclaim_insert_restores_the_retired_row(): void
    {
        $modx = new FakeModx(['site_url' => Seeds::SITE_URL]);
        $actor = self::actor($modx, ['username' => 'alicia']);
        self::alias($modx, (int)$actor->get('id'), 'alice');
        $created = 0;
        $modx->decorateRow = function ($row, string $class) use (&$created): void {
            if (is_a($class, ActorAlias::class, true) && ++$created === 1) {
                $row->saveFailsWhen = fn () => true;
            }
        };

        $result = self::service($modx)->renameActor($actor, 'alice');

        self::assertSame('save_failed', $result['error']);
        self::assertSame('alicia', $actor->get('username'));
        self::assertSame(['alice'], array_map(fn ($row) => $row->get('username'), array_values($modx->actorAliases)));
        self::assertSame(1, (int)array_values($modx->actorAliases)[0]->get('actor'));
    }

    public function test_a_failed_reclaim_actor_save_restores_the_retired_row(): void
    {
        $modx = new FakeModx(['site_url' => Seeds::SITE_URL]);
        $actor = self::actor($modx, ['username' => 'alicia']);
        self::alias($modx, (int)$actor->get('id'), 'alice');
        $actor->saveFailsWhen = fn () => true;

        $result = self::service($modx)->renameActor($actor, 'alice');

        self::assertSame('save_failed', $result['error']);
        self::assertSame('alicia', $actor->get('username'));
        self::assertSame(['alice'], array_map(fn ($row) => $row->get('username'), array_values($modx->actorAliases)));
    }

    public function test_a_soft_deleted_actor_cannot_be_renamed(): void
    {
        $modx = new FakeModx(['site_url' => Seeds::SITE_URL]);
        $actor = self::actor($modx, ['deletedon' => 123]);

        $result = self::service($modx)->renameActor($actor, 'alicia');

        self::assertSame('deleted', $result['error']);
        self::assertSame('alice', $actor->get('username'));
        self::assertSame([], $modx->actorAliases);
    }

    public function test_a_rename_before_the_alias_table_exists_is_refused(): void
    {
        $modx = new FakeModx(['site_url' => Seeds::SITE_URL]);
        $modx->existingTables = ['modx_ap_actor', 'modx_ap_activity'];
        $actor = self::actor($modx);

        $result = self::service($modx)->renameActor($actor, 'alicia');

        self::assertSame('not_ready', $result['error']);
        self::assertSame('alice', $actor->get('username'));
        self::assertSame([], $modx->actorAliases);
    }

    public function test_a_failed_alias_insert_changes_nothing(): void
    {
        $modx = new FakeModx(['site_url' => Seeds::SITE_URL]);
        $modx->decorateRow = function ($row, string $class): void {
            if (is_a($class, ActorAlias::class, true)) {
                $row->saveFailsWhen = fn () => true;
            }
        };
        $actor = self::actor($modx);

        $result = self::service($modx)->renameActor($actor, 'alicia');

        self::assertSame('save_failed', $result['error']);
        self::assertSame('alice', $actor->get('username'));
        self::assertSame(0, $actor->saved);
        self::assertSame([], $modx->actorAliases);
    }

    public function test_a_failed_actor_save_rolls_the_alias_back(): void
    {
        $modx = new FakeModx(['site_url' => Seeds::SITE_URL]);
        $actor = self::actor($modx);
        $actor->saveFailsWhen = fn () => true;

        $result = self::service($modx)->renameActor($actor, 'alicia');

        self::assertSame('save_failed', $result['error']);
        self::assertSame('alice', $actor->get('username'));
        self::assertSame([], $modx->actorAliases);
    }

    // --- the Update{Person} -----------------------------------------------

    public function test_the_update_document_shape(): void
    {
        $modx = new FakeModx(['site_url' => Seeds::SITE_URL]);
        $actor = self::actor($modx);
        $svc = self::service($modx);
        $svc->renameActor($actor, 'alicia');

        $update = $svc->actorUpdateActivity($actor);

        self::assertSame(ActivityBuilder::CONTEXT, $update['@context']);
        self::assertSame('Update', $update['type']);
        self::assertSame(self::NEW_OWNER, $update['actor']);
        self::assertSame(self::NEW_OWNER . '#updates/actor/' . md5(self::NEW_OWNER), $update['id']);
        self::assertSame([self::NEW_OWNER . '/followers'], $update['to']);
        self::assertSame([ActivityBuilder::PUBLIC_AUDIENCE], $update['cc']);

        $object = $update['object'];
        self::assertSame(self::NEW_OWNER, $object['id']);
        self::assertSame('alicia', $object['preferredUsername']);
        self::assertSame(self::NEW_OWNER . '#main-key', $object['publicKey']['id']);
        self::assertSame(self::NEW_OWNER, $object['publicKey']['owner']);
        self::assertSame([self::OLD_OWNER], $object['alsoKnownAs']);
        self::assertArrayNotHasKey('movedTo', $object);
        self::assertArrayNotHasKey('movedTo', $update);
    }

    public function test_the_actor_document_is_shared_by_the_endpoint_and_the_update(): void
    {
        $modx = new FakeModx(['site_url' => Seeds::SITE_URL]);
        $actor = self::actor($modx);
        $svc = self::service($modx);
        $svc->renameActor($actor, 'alicia');

        self::assertSame(
            (new ActorDocument($modx))->build($actor),
            $svc->actorUpdateActivity($actor)['object'],
        );
    }

    public function test_one_update_is_enqueued_per_follower_inbox(): void
    {
        [$modx, $actor, $svc, $store, $log] = $this->federationEnv([
            $this->followerDoc(self::BOB, self::BOB . '/inbox'),
            $this->followerDoc(self::CAROL, self::CAROL . '/inbox'),
            new Response(202),
            new Response(202),
        ]);
        self::follower($modx, self::BOB);
        self::follower($modx, self::CAROL);

        $result = $svc->renameActor($actor, 'alicia');

        self::assertTrue($result['ok']);
        self::assertSame(2, $result['queued']);
        self::assertSame(2, $result['sent']);
        self::assertSame(0, $result['failed']);
        self::assertCount(2, $store->rows);
        self::assertSame([self::BOB, self::CAROL], array_column(array_values($store->rows), 'recipient'));
        self::assertCount(2, $log->posts());
    }

    public function test_a_shared_inbox_receives_one_update_only(): void
    {
        [$modx, $actor, $svc, $store] = $this->federationEnv([
            $this->followerDoc(self::BOB, self::BOB . '/inbox', 'https://remote.example/inbox'),
            $this->followerDoc(self::CAROL, self::CAROL . '/inbox', 'https://remote.example/inbox'),
            new Response(202),
        ]);
        self::follower($modx, self::BOB);
        self::follower($modx, self::CAROL);

        $result = $svc->renameActor($actor, 'alicia');

        self::assertSame(1, $result['queued']);
        self::assertCount(1, $store->rows);
        self::assertSame('https://remote.example/inbox', array_values($store->rows)[0]['inbox']);
    }

    public function test_the_queued_payload_is_the_new_document(): void
    {
        [$modx, $actor, $svc, $store] = $this->federationEnv([
            $this->followerDoc(self::BOB, self::BOB . '/inbox'),
            new Response(202),
        ]);
        self::follower($modx, self::BOB);

        $svc->renameActor($actor, 'alicia');

        $payload = json_decode((string)array_values($store->rows)[0]['payload'], true);
        self::assertSame('Update', $payload['type']);
        self::assertSame(self::NEW_OWNER, $payload['object']['id']);
        self::assertSame('alicia', $payload['object']['preferredUsername']);
        self::assertSame(self::NEW_OWNER . '#main-key', $payload['object']['publicKey']['id']);
        self::assertSame([self::OLD_OWNER], $payload['object']['alsoKnownAs']);
    }

    public function test_no_followers_enqueues_and_sends_nothing(): void
    {
        [$modx, $actor, $svc, $store, $log] = $this->federationEnv([]);

        $result = $svc->renameActor($actor, 'alicia');

        self::assertTrue($result['ok']);
        self::assertSame(0, $result['queued']);
        self::assertSame([], $store->rows);
        self::assertCount(0, $log->posts());
        self::assertSame([], $log->gets());
    }

    public function test_the_update_id_is_stable_across_calls(): void
    {
        $modx = new FakeModx(['site_url' => Seeds::SITE_URL]);
        $actor = self::actor($modx, ['username' => 'alicia']);
        $svc = self::service($modx);

        self::assertSame($svc->actorUpdateActivity($actor)['id'], $svc->actorUpdateActivity($actor)['id']);
    }

    // --- purge ------------------------------------------------------------

    public function test_the_purge_keeps_the_alias_rows_reserved(): void
    {
        $modx = new ConditionModx(['site_url' => Seeds::SITE_URL]);
        $actor = self::actor($modx, ['deletedon' => 123]);
        self::alias($modx, (int)$actor->get('id'), 'alice');
        $svc = self::service($modx);

        self::assertSame(1, $svc->purgeDeletedActors());
        self::assertSame([], $modx->actors);
        self::assertCount(1, $modx->actorAliases);
        self::assertSame('alice', $modx->actorAliases[0]->get('username'));
        self::assertTrue($svc->usernameTaken('alice'));
        self::assertSame('alice-2', $svc->uniqueUsername('alice'));
        self::assertNull($svc->actorForUsername('alice'));
    }

    public function test_the_rename_is_logged_on_a_retired_name_allocator(): void
    {
        $modx = new FakeModx(['site_url' => Seeds::SITE_URL]);
        $actor = self::actor($modx);
        self::service($modx)->renameActor($actor, 'alicia');
        $taken = self::service($modx)->uniqueUsername('alice');

        self::assertSame('alice-2', $taken);
        self::assertSame(1, $modx->logCount(modX::LOG_LEVEL_INFO, "actor username 'alice' is taken"));
    }
}

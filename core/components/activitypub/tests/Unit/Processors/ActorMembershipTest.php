<?php

namespace MatDave\ActivityPub\Tests\Unit\Processors;

use MatDave\ActivityPub\Processors\Actor\Create as ActorCreate;
use MatDave\ActivityPub\Processors\Actor\Remove as ActorRemove;
use MatDave\ActivityPub\Processors\Actor\UpdateFromGrid as ActorUpdateFromGrid;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActor;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeUser;
use MatDave\ActivityPub\Tests\Support\MembershipModx;
use MatDave\ActivityPub\Tests\Support\SeamDelivery;
use MatDave\ActivityPub\Utils\Permissions;
use MODX\Revolution\modX;
use PHPUnit\Framework\TestCase;

/**
 * The actor lifecycle keeps the self-service group in step: create enrols the
 * owner, a grid reassign moves the membership, a soft delete keeps it and the
 * purge drops it. Every path is idempotent and tolerates a missing group.
 */
final class ActorMembershipTest extends TestCase
{
    private static function env(bool $withGroup = true): MembershipModx
    {
        $modx = new MembershipModx(['site_url' => 'https://social.mysite.tld']);
        if ($withGroup) {
            $modx->addGroup(Permissions::USER_GROUP);
        }
        $modx->users = [
            new FakeUser(['id' => 5, 'username' => 'dave']),
            new FakeUser(['id' => 6, 'username' => 'jane']),
        ];
        $modx->user = new FakeUser(['id' => 9, 'username' => 'manager']);

        $service = (new \ReflectionClass(Service::class))->newInstanceWithoutConstructor();
        $service->modx = $modx;
        $service->setDelivery(new SeamDelivery($modx));
        $modx->services->items['activitypub'] = $service;

        return $modx;
    }

    private static function runProcessor(MembershipModx $modx, string $class, array $props = []): array
    {
        $modx->error->reset();
        $response = $class::getInstance($modx, $class, $props)->run()->response;

        return is_string($response) ? (json_decode($response, true) ?? []) : (array)$response;
    }

    private static function create(MembershipModx $modx, int $userId): array
    {
        return self::runProcessor($modx, ActorCreate::class, ['user' => $userId, 'fullname' => 'Dave']);
    }

    private static function addActor(MembershipModx $modx, array $data): FakeActor
    {
        $actor = new FakeActor($data);
        $actor->modx = $modx;
        if ($actor->get('id') === null) {
            $actor->set('id', count($modx->actors) + 1);
        }
        $modx->actors[] = $actor;

        return $actor;
    }

    /** @return int[] the member ids in the ActivityPub User group */
    private static function memberIds(MembershipModx $modx): array
    {
        return array_values(array_map(
            static fn ($row): int => (int)$row->get('member'),
            $modx->groupMembers
        ));
    }

    // --- create -------------------------------------------------------------

    public function test_create_actor_enrols_the_owner(): void
    {
        $modx = self::env();

        $response = self::create($modx, 5);

        self::assertTrue($response['success']);
        self::assertCount(1, $modx->actors);
        self::assertSame([5], self::memberIds($modx));
        self::assertSame((int)$modx->userGroups[0]->get('id'), (int)$modx->groupMembers[0]->get('user_group'));
        self::assertSame(1, (int)$modx->groupMembers[0]->get('role'));
        self::assertSame(1, $modx->cacheManager->permissionFlushes);
    }

    public function test_create_for_an_existing_member_adds_nothing(): void
    {
        $modx = self::env();
        $modx->addMember((int)$modx->userGroups[0]->get('id'), 5);
        $flushes = $modx->cacheManager->permissionFlushes;

        $response = self::create($modx, 5);

        self::assertTrue($response['success']);
        self::assertSame([5], self::memberIds($modx));
        self::assertSame($flushes, $modx->cacheManager->permissionFlushes);
    }

    public function test_the_membership_helper_never_duplicates_a_member(): void
    {
        $modx = self::env();

        self::assertTrue(Permissions::syncActorMembership($modx, 5));
        self::assertTrue(Permissions::syncActorMembership($modx, 5));

        self::assertSame([5], self::memberIds($modx));
        self::assertSame(1, $modx->cacheManager->permissionFlushes);
    }

    // --- reassign -----------------------------------------------------------

    public function test_reassigning_the_owner_moves_the_membership(): void
    {
        $modx = self::env();
        $created = self::create($modx, 5);
        $actorId = (int)$created['object']['id'];

        $response = self::runProcessor($modx, ActorUpdateFromGrid::class, [
            'data' => json_encode(['id' => $actorId, 'user' => 6]),
        ]);

        self::assertTrue($response['success']);
        self::assertSame(6, (int)$modx->actors[0]->get('user'));
        self::assertSame([6], self::memberIds($modx));
        self::assertCount(1, $modx->groupMembers);
    }

    public function test_reassigning_to_the_same_owner_changes_nothing(): void
    {
        $modx = self::env();
        $created = self::create($modx, 5);
        $flushes = $modx->cacheManager->permissionFlushes;

        $response = self::runProcessor($modx, ActorUpdateFromGrid::class, [
            'data' => json_encode(['id' => (int)$created['object']['id'], 'user' => 5, 'fullname' => 'Renamed']),
        ]);

        self::assertTrue($response['success']);
        self::assertSame([5], self::memberIds($modx));
        self::assertSame($flushes, $modx->cacheManager->permissionFlushes);
    }

    public function test_a_reassigned_owner_can_be_reassigned_again(): void
    {
        $modx = self::env();
        $created = self::create($modx, 5);
        $actorId = (int)$created['object']['id'];
        self::runProcessor($modx, ActorUpdateFromGrid::class, ['data' => json_encode(['id' => $actorId, 'user' => 6])]);

        self::runProcessor($modx, ActorUpdateFromGrid::class, ['data' => json_encode(['id' => $actorId, 'user' => 5])]);

        self::assertSame([5], self::memberIds($modx));
        self::assertCount(1, $modx->groupMembers);
    }

    // --- soft delete / purge ------------------------------------------------

    public function test_soft_delete_keeps_the_membership(): void
    {
        $modx = self::env();
        $created = self::create($modx, 5);
        $actorId = (int)$created['object']['id'];

        $response = self::runProcessor($modx, ActorRemove::class, ['id' => $actorId]);

        self::assertTrue($response['success']);
        self::assertCount(1, $modx->actors);
        self::assertTrue($modx->actors[0]->isDeleted());
        self::assertSame([5], self::memberIds($modx));
    }

    public function test_purge_drops_only_the_purged_users_membership(): void
    {
        $modx = self::env();
        $groupId = (int)$modx->userGroups[0]->get('id');
        $modx->addMember($groupId, 5);
        $modx->addMember($groupId, 7);
        self::addActor($modx, ['id' => 1, 'user' => 5, 'username' => 'dave', 'deletedon' => 123]);
        self::addActor($modx, ['id' => 2, 'user' => 7, 'username' => 'kept']);
        $service = $modx->services->get('activitypub');

        self::assertSame(1, $service->purgeDeletedActors());
        self::assertSame([7], self::memberIds($modx));
        self::assertCount(1, $modx->actors);
    }

    public function test_purge_of_a_zero_user_actor_creates_no_membership(): void
    {
        $modx = self::env();
        self::addActor($modx, ['id' => 1, 'user' => 0, 'username' => 'site', 'deletedon' => 123]);
        $service = $modx->services->get('activitypub');

        self::assertSame(1, $service->purgeDeletedActors());
        self::assertSame([], self::memberIds($modx));
        self::assertCount(0, $modx->logsAt(modX::LOG_LEVEL_WARN));
    }

    public function test_a_second_purge_is_a_no_op(): void
    {
        $modx = self::env();
        $groupId = (int)$modx->userGroups[0]->get('id');
        $modx->addMember($groupId, 5);
        self::addActor($modx, ['id' => 1, 'user' => 5, 'username' => 'dave', 'deletedon' => 123]);
        $service = $modx->services->get('activitypub');

        self::assertSame(1, $service->purgeDeletedActors());
        self::assertSame(0, $service->purgeDeletedActors());

        self::assertSame([], self::memberIds($modx));
        self::assertCount(0, $modx->groupMembers);
    }

    // --- edge cases ---------------------------------------------------------

    public function test_user_zero_is_skipped_without_an_error(): void
    {
        $modx = self::env();

        self::assertTrue(Permissions::syncActorMembership($modx, 0));
        self::assertTrue(Permissions::syncActorMembership($modx, 0, false));

        self::assertSame([], self::memberIds($modx));
        self::assertSame(0, $modx->cacheManager->permissionFlushes);
        self::assertSame([], $modx->logsAt(modX::LOG_LEVEL_WARN));
    }

    public function test_a_missing_group_returns_false_from_the_helper(): void
    {
        $modx = self::env(false);

        self::assertFalse(Permissions::syncActorMembership($modx, 5));
        self::assertFalse(Permissions::syncActorMembership($modx, 5, false));
        self::assertSame(2, $modx->logCount(modX::LOG_LEVEL_WARN, 'group is missing'));
    }

    public function test_a_missing_group_is_logged_and_create_still_succeeds(): void
    {
        $modx = self::env(false);

        $response = self::create($modx, 5);

        self::assertTrue($response['success']);
        self::assertCount(1, $modx->actors);
        self::assertSame([], self::memberIds($modx));
        self::assertSame(1, $modx->logCount(modX::LOG_LEVEL_WARN, 'group is missing'));
    }

    public function test_a_missing_group_is_logged_and_purge_still_completes(): void
    {
        $modx = self::env(false);
        self::addActor($modx, ['id' => 1, 'user' => 5, 'username' => 'dave', 'deletedon' => 123]);
        $service = $modx->services->get('activitypub');

        self::assertSame(1, $service->purgeDeletedActors());
        self::assertCount(0, $modx->actors);
        self::assertSame(1, $modx->logCount(modX::LOG_LEVEL_WARN, 'group is missing'));
    }
}

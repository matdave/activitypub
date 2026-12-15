<?php

namespace MatDave\ActivityPub\Tests\Unit\Processors;

use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Processors\Activity\GetList as ActivityGetList;
use MatDave\ActivityPub\Processors\Activity\Remove as ActivityRemove;
use MatDave\ActivityPub\Processors\Actor\Create as ActorCreate;
use MatDave\ActivityPub\Processors\Actor\Remove as ActorRemove;
use MatDave\ActivityPub\Processors\Actor\UpdateFromGrid as ActorUpdateFromGrid;
use MatDave\ActivityPub\Processors\Follower\GetList as FollowerGetList;
use MatDave\ActivityPub\Processors\Follower\Remove as FollowerRemove;
use MatDave\ActivityPub\Processors\Follower\UpdateFromGrid as FollowerUpdateFromGrid;
use MatDave\ActivityPub\Processors\Inbound\GetList as InboundGetList;
use MatDave\ActivityPub\Processors\Inbound\Remove as InboundRemove;
use MatDave\ActivityPub\Processors\Outbound\GetList as OutboundGetList;
use MatDave\ActivityPub\Processors\Outbound\Like as OutboundLike;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Tests\Support\ConditionModx;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActivity;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActor;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeFollower;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeInbound;
use MatDave\ActivityPub\Tests\Support\SeamDelivery;
use MatDave\ActivityPub\Tests\Support\Seeds;
use MatDave\ActivityPub\Utils\Permissions;
use PHPUnit\Framework\TestCase;

/**
 * The per-processor permission gates: each permission denies its processor
 * with permission_denied_processor and lets the same processor run when the
 * permission is granted. The login requirement stays: an anonymous request is
 * denied even when the permission map answers true.
 */
final class PermissionGateTest extends TestCase
{
    private static function env(): ConditionModx
    {
        $modx = new ConditionModx();
        $service = (new \ReflectionClass(Service::class))->newInstanceWithoutConstructor();
        $service->modx = $modx;
        $service->setDelivery(new SeamDelivery($modx));
        $modx->services->items['activitypub'] = $service;
        $modx->user = Seeds::user(1, 'manager');
        // the granular gates are what this test family exercises; the
        // self-service account permission is off unless a test opts in
        $modx->permissions = [Permissions::ACCOUNT => false];

        return $modx;
    }

    private static function runProcessor(ConditionModx $modx, string $class, array $props): array|string
    {
        $modx->error->reset();

        return $class::getInstance($modx, $class, $props)->run()->response;
    }

    private static function addActor(ConditionModx $modx, array $data = []): FakeActor
    {
        $actor = new FakeActor($data + [
            'id' => 1,
            'user' => 1,
            'username' => 'alice',
            'type' => 'Person',
        ]);
        $actor->modx = $modx;
        $modx->actors[] = $actor;

        return $actor;
    }

    private static function addFollower(ConditionModx $modx, array $data = []): FakeFollower
    {
        $follower = new FakeFollower($data + [
            'id' => 5,
            'actor' => 1,
            'user' => 'https://remote.example/bob',
            'approved' => 0,
            'createdon' => 100,
        ]);
        $follower->modx = $modx;
        $modx->followers[] = $follower;

        return $follower;
    }

    private static function addInbound(ConditionModx $modx, array $data = []): FakeInbound
    {
        $inbound = new FakeInbound($data + ['id' => 1, 'type' => 'Create', 'actor' => 'https://remote.example/bob']);
        $inbound->modx = $modx;
        $modx->inbounds[] = $inbound;

        return $inbound;
    }

    private static function addActivity(ConditionModx $modx, array $data = []): FakeActivity
    {
        $activity = new FakeActivity($data + ['id' => 1, 'actor' => 1, 'resource' => 42, 'type' => 'Create']);
        $activity->modx = $modx;
        $modx->activities[] = $activity;

        return $activity;
    }

    /** @return array<string, array{0: class-string, 1: string}> */
    public static function deniedProvider(): array
    {
        return [
            'activitypub_actor_create' => [ActorCreate::class, Permissions::ACTOR_CREATE],
            'activitypub_actor_edit' => [ActorUpdateFromGrid::class, Permissions::ACTOR_EDIT],
            'activitypub_actor_delete' => [ActorRemove::class, Permissions::ACTOR_DELETE],
            'activitypub_view_followers' => [FollowerGetList::class, Permissions::VIEW_FOLLOWERS],
            'activitypub_authorize_followers' => [FollowerUpdateFromGrid::class, Permissions::AUTHORIZE_FOLLOWERS],
            'activitypub_remove_followers' => [FollowerRemove::class, Permissions::REMOVE_FOLLOWERS],
            'activitypub_view_inbound' => [InboundGetList::class, Permissions::VIEW_INBOUND],
            'activitypub_moderate_inbound' => [InboundRemove::class, Permissions::MODERATE_INBOUND],
            'activitypub_view_activity' => [ActivityGetList::class, Permissions::VIEW_ACTIVITY],
            'activitypub_view_outbound' => [OutboundGetList::class, Permissions::VIEW_OUTBOUND],
            'activitypub_publish' => [OutboundLike::class, Permissions::PUBLISH],
        ];
    }

    /** @return array<string, array{0: class-string, 1: string, 2: callable}> */
    public static function allowedProvider(): array
    {
        return [
            'activitypub_actor_create' => [ActorCreate::class, Permissions::ACTOR_CREATE, static function (ConditionModx $modx): array {
                $modx->users[] = Seeds::user(1, 'alice');

                return ['user' => 1];
            }],
            'activitypub_actor_edit' => [ActorUpdateFromGrid::class, Permissions::ACTOR_EDIT, static function (ConditionModx $modx): array {
                self::addActor($modx);

                return ['data' => json_encode(['id' => 1, 'fullname' => 'Alice'])];
            }],
            'activitypub_actor_delete' => [ActorRemove::class, Permissions::ACTOR_DELETE, static function (ConditionModx $modx): array {
                self::addActor($modx);

                return ['id' => 1];
            }],
            'activitypub_view_followers' => [FollowerGetList::class, Permissions::VIEW_FOLLOWERS, static fn (ConditionModx $modx): array => []],
            'activitypub_authorize_followers' => [FollowerUpdateFromGrid::class, Permissions::AUTHORIZE_FOLLOWERS, static function (ConditionModx $modx): array {
                self::addActor($modx, ['manuallyApprovesFollowers' => 1]);
                self::addFollower($modx);

                return ['data' => json_encode(['id' => 5, 'approved' => true])];
            }],
            'activitypub_remove_followers' => [FollowerRemove::class, Permissions::REMOVE_FOLLOWERS, static function (ConditionModx $modx): array {
                self::addActor($modx);
                self::addFollower($modx, ['approved' => 1]);

                return ['id' => 5];
            }],
            'activitypub_view_inbound' => [InboundGetList::class, Permissions::VIEW_INBOUND, static fn (ConditionModx $modx): array => []],
            'activitypub_moderate_inbound' => [InboundRemove::class, Permissions::MODERATE_INBOUND, static function (ConditionModx $modx): array {
                self::addInbound($modx);

                return ['id' => 1];
            }],
            'activitypub_view_activity' => [ActivityGetList::class, Permissions::VIEW_ACTIVITY, static fn (ConditionModx $modx): array => []],
            'activitypub_view_outbound' => [OutboundGetList::class, Permissions::VIEW_OUTBOUND, static fn (ConditionModx $modx): array => []],
            'activitypub_publish' => [OutboundLike::class, Permissions::PUBLISH, static function (ConditionModx $modx): array {
                self::addActor($modx);
                $service = (new \ReflectionClass(PermissionTestService::class))->newInstanceWithoutConstructor();
                $service->modx = $modx;
                $modx->services->items['activitypub'] = $service;

                return ['actor' => 1, 'object' => 'https://remote.example/notes/1'];
            }],
        ];
    }

    /**
     * @dataProvider deniedProvider
     */
    public function test_the_permission_denies_the_processor(string $class, string $permission): void
    {
        $modx = self::env();
        $modx->permissions = [Permissions::ACCOUNT => false, $permission => false];

        $response = self::runProcessor($modx, $class, []);

        self::assertFalse($response['success']);
        self::assertSame('permission_denied_processor', $response['message']);
    }

    /**
     * @dataProvider allowedProvider
     */
    public function test_the_processor_still_succeeds_when_allowed(string $class, string $permission, callable $prepare): void
    {
        $modx = self::env();
        $modx->permissions = [$permission => true];
        $props = $prepare($modx);

        $response = self::runProcessor($modx, $class, $props);
        if (is_string($response)) {
            $response = json_decode($response, true) ?? [];
        }

        self::assertTrue($response['success']);
        self::assertNotSame('permission_denied_processor', $response['message'] ?? '');
    }

    /**
     * @dataProvider deniedProvider
     */
    public function test_the_login_requirement_survives_the_permission(string $class, string $permission): void
    {
        $modx = self::env();
        $modx->user = null;
        $modx->permissions = [Permissions::ACCOUNT => false, $permission => true];

        $response = self::runProcessor($modx, $class, []);

        self::assertFalse($response['success']);
        self::assertSame('permission_denied_processor', $response['message']);
    }

    public function test_the_manager_page_requires_activitypub_admin(): void
    {
        $modx = self::env();
        $controller = \MatDave\ActivityPub\Controllers\Home::getInstance(
            $modx,
            \MatDave\ActivityPub\Controllers\Home::class
        );

        $modx->permissions[Permissions::ADMIN] = false;
        self::assertFalse($controller->checkPermissions());

        $modx->permissions[Permissions::ADMIN] = true;
        self::assertTrue($controller->checkPermissions());
    }
}

/** The publish gate reaches sendLike() before any network call, so the stub answers ok. */
final class PermissionTestService extends Service
{
    public function sendLike(Actor $actor, string $objectUrl): array
    {
        return ['ok' => true, 'status' => 202, 'error' => null];
    }
}

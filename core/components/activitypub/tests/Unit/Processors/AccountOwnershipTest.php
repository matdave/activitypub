<?php

namespace MatDave\ActivityPub\Tests\Unit\Processors;

use MatDave\ActivityPub\Model\Follower;
use MatDave\ActivityPub\Processors\Activity\GetList as ActivityGetList;
use MatDave\ActivityPub\Processors\Activity\GetPayload as ActivityGetPayload;
use MatDave\ActivityPub\Processors\Follower\GetList as FollowerGetList;
use MatDave\ActivityPub\Processors\Follower\Remove as FollowerRemove;
use MatDave\ActivityPub\Processors\Follower\RemoveMultiple as FollowerRemoveMultiple;
use MatDave\ActivityPub\Processors\Follower\UpdateFromGrid as FollowerUpdateFromGrid;
use MatDave\ActivityPub\Processors\Inbound\GetList as InboundGetList;
use MatDave\ActivityPub\Processors\Inbound\GetPayload as InboundGetPayload;
use MatDave\ActivityPub\Tests\Support\ConditionModx;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActivity;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActor;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeFollower;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeInbound;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeMute;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeStatus;
use MatDave\ActivityPub\Tests\Support\Seeds;
use MatDave\ActivityPub\Utils\Permissions;
use PHPUnit\Framework\TestCase;

/**
 * The ownership matrix of the reused processors: an account-only caller is
 * pinned to the actor they own, whatever id the request carries; an admin
 * with the granular permissions keeps full visibility. The write tests also
 * assert the stored row, so a "denied" response can never hide a mutation.
 */
final class AccountOwnershipTest extends TestCase
{
    private static function env(bool $accountOnly): ConditionModx
    {
        $modx = new ConditionModx(['site_url' => 'https://social.mysite.tld/']);
        $modx->user = Seeds::user(1, 'alice');
        $modx->permissions = array_fill_keys(Permissions::all(), !$accountOnly);
        if ($accountOnly) {
            $modx->permissions[Permissions::ACCOUNT] = true;
        }

        self::addActor($modx, 1, 1, 'alice');
        self::addActor($modx, 2, 2, 'bob');

        self::addActivity($modx, 10, 1, 42, 'Create');
        self::addActivity($modx, 12, 2, 44, 'Create');

        $own = new FakeInbound([
            'id' => 1,
            'type' => 'Like',
            'actor' => 'https://remote.example/bob',
            'resource' => 42,
            'target' => 'https://remote.example/notes/1',
            'payload' => '{"type":"Like"}',
            'createdon' => 2000,
        ]);
        $own->modx = $modx;
        $modx->inbounds[] = $own;

        $foreign = new FakeInbound([
            'id' => 2,
            'type' => 'Create',
            'actor' => 'https://remote.example/eve',
            'resource' => 44,
            'target' => 'https://remote.example/notes/2',
            'payload' => '{"type":"Create"}',
            'createdon' => 3000,
        ]);
        $foreign->modx = $modx;
        $modx->inbounds[] = $foreign;

        self::addFollower($modx, 1, 1, 0);
        self::addFollower($modx, 5, 2, 0);

        return $modx;
    }

    private static function addActor(ConditionModx $modx, int $id, int $userId, string $username): FakeActor
    {
        $actor = new FakeActor(['id' => $id, 'user' => $userId, 'username' => $username]);
        $actor->modx = $modx;
        $modx->actors[] = $actor;

        return $actor;
    }

    private static function addActivity(ConditionModx $modx, int $id, int $actorId, int $resource, string $action): FakeActivity
    {
        $activity = new FakeActivity([
            'id' => $id,
            'actor' => $actorId,
            'resource' => $resource,
            'action' => $action,
            'type' => 'Note',
        ]);
        $activity->modx = $modx;
        $modx->activities[] = $activity;

        return $activity;
    }

    private static function addFollower(ConditionModx $modx, int $id, int $actorId, int $approved): FakeFollower
    {
        $follower = new FakeFollower([
            'id' => $id,
            'actor' => $actorId,
            'user' => 'https://remote.example/bob',
            'approved' => $approved,
        ]);
        $follower->modx = $modx;
        $modx->followers[] = $follower;

        return $follower;
    }

    private static function runProcessor(ConditionModx $modx, string $class, array $props = []): array
    {
        $modx->error->reset();
        $response = $class::getInstance($modx, $class, $props)->run()->response;
        if (is_string($response)) {
            return json_decode($response, true) ?? [];
        }
        return is_array($response) ? $response : [];
    }

    private static function rows(array $response): array
    {
        return $response['results'] ?? [];
    }

    private static function follower(ConditionModx $modx, int $id): ?Follower
    {
        $row = $modx->getObject(Follower::class, ['id' => $id]);

        return $row instanceof Follower ? $row : null;
    }

    // --- reads: activity ----------------------------------------------------

    public function test_an_account_user_reads_only_their_own_activity_when_another_actor_is_named(): void
    {
        $rows = self::rows(self::runProcessor(self::env(true), ActivityGetList::class, ['actor' => 2]));

        self::assertNotEmpty($rows);
        self::assertSame([1], array_values(array_unique(array_map(fn ($row) => (int)$row['actor'], $rows))));
    }

    public function test_an_account_user_reads_only_their_own_activity_when_another_actor_is_named_sql_style(): void
    {
        // the id-bearing request is the attack; the result must still be alice's
        $rows = self::rows(self::runProcessor(self::env(true), ActivityGetList::class, ['actor' => '2']));

        self::assertSame([10], array_map(fn ($row) => (int)$row['id'], $rows));
    }

    public function test_an_admin_can_read_another_actors_activity(): void
    {
        $rows = self::rows(self::runProcessor(self::env(false), ActivityGetList::class, ['actor' => 2]));

        self::assertSame([12], array_map(fn ($row) => (int)$row['id'], $rows));
    }

    // --- reads: followers ---------------------------------------------------

    public function test_an_account_user_cannot_filter_to_another_actors_followers(): void
    {
        $rows = self::rows(self::runProcessor(self::env(true), FollowerGetList::class, ['actor' => 2]));

        self::assertSame([1], array_map(fn ($row) => (int)$row['id'], $rows));
    }

    public function test_an_admin_can_read_another_actors_followers(): void
    {
        $rows = self::rows(self::runProcessor(self::env(false), FollowerGetList::class, ['actor' => 2]));

        self::assertSame([5], array_map(fn ($row) => (int)$row['id'], $rows));
    }

    // --- reads: inbound -----------------------------------------------------

    public function test_an_account_user_cannot_scope_inbound_to_another_actors_posts(): void
    {
        $rows = self::rows(self::runProcessor(self::env(true), InboundGetList::class, ['owner' => 2]));

        self::assertSame([1], array_map(fn ($row) => (int)$row['id'], $rows));
    }

    public function test_an_account_user_cannot_reach_a_foreign_resource_through_the_resource_filter(): void
    {
        $rows = self::rows(self::runProcessor(self::env(true), InboundGetList::class, [
            'owner' => 2,
            'resource' => 44,
        ]));

        self::assertSame([], $rows);
    }

    public function test_an_admin_can_scope_inbound_to_any_actor(): void
    {
        $rows = self::rows(self::runProcessor(self::env(false), InboundGetList::class, ['owner' => 2]));

        self::assertSame([2], array_map(fn ($row) => (int)$row['id'], $rows));
    }

    public function test_the_since_filter_stays_inside_the_owner_scope(): void
    {
        $modx = self::env(true);

        self::assertSame([1], array_map(
            fn ($row) => (int)$row['id'],
            self::rows(self::runProcessor($modx, InboundGetList::class, ['since' => 1500]))
        ));
        self::assertSame([], self::rows(self::runProcessor($modx, InboundGetList::class, ['since' => 2500])));
    }

    public function test_account_interactions_apply_moderation_before_totals_and_pagination(): void
    {
        $modx = self::env(true);
        $modx->config['activitypub.blocked_terms'] = 'blocked';
        $mute = new FakeMute(['actor' => 1, 'remote' => 'https://remote.example/bob']);
        $mute->modx = $modx;
        $modx->mutes[] = $mute;
        foreach ([
            ['id' => 3, 'createdon' => 1000],
            ['id' => 4, 'createdon' => 6000, 'type' => 'Create', 'payload' => '{"object":{"content":"Blocked text"}}'],
            ['id' => 5, 'createdon' => 5000, 'approved' => 0],
            ['id' => 7, 'createdon' => 800],
        ] as $fields) {
            $row = new FakeInbound($fields + ['resource' => 42, 'type' => 'Like', 'actor' => 'https://remote.example/other']);
            $row->modx = $modx;
            $modx->inbounds[] = $row;
        }

        $page = self::runProcessor($modx, InboundGetList::class, ['owner' => 2, 'limit' => 1, 'start' => 0]);
        self::assertSame(2, (int)$page['total']);
        self::assertSame([3], array_column(self::rows($page), 'id'));
        $page = self::runProcessor($modx, InboundGetList::class, ['owner' => 1, 'limit' => 1, 'start' => 1]);
        self::assertSame(2, (int)$page['total']);
        self::assertSame([7], array_column(self::rows($page), 'id'));

        $modx->mutes = [];
        $modx->config['activitypub.blocked_terms'] = '';
        $page = self::runProcessor($modx, InboundGetList::class, ['owner' => 1]);
        self::assertSame(4, (int)$page['total']);
        self::assertSame([4, 1, 3, 7], array_column(self::rows($page), 'id'));
    }

    public function test_mutes_are_actor_scoped_and_moderators_can_review_held_rows(): void
    {
        $modx = self::env(true);
        $modx->permissions[Permissions::MODERATE_INBOUND] = true;
        $mute = new FakeMute(['actor' => 1, 'remote' => 'https://remote.example/bob']);
        $mute->modx = $modx;
        $modx->mutes[] = $mute;
        $held = new FakeInbound(['id' => 3, 'resource' => 42, 'type' => 'Like', 'actor' => 'https://remote.example/other', 'approved' => 0]);
        $held->modx = $modx;
        $modx->inbounds[] = $held;
        $foreign = new FakeInbound(['id' => 4, 'resource' => 44, 'type' => 'Like', 'actor' => 'https://remote.example/bob']);
        $foreign->modx = $modx;
        $modx->inbounds[] = $foreign;

        self::assertSame([], self::rows(self::runProcessor($modx, InboundGetList::class, ['owner' => 1])));
        self::assertEqualsCanonicalizing([1, 3], array_column(self::rows(self::runProcessor($modx, InboundGetList::class)), 'id'));

        $modx->permissions[Permissions::VIEW_INBOUND] = true;
        self::assertContains(4, array_column(self::rows(self::runProcessor($modx, InboundGetList::class, ['owner' => 2])), 'id'));
    }

    public function test_account_status_interactions_and_failed_moderation_reads(): void
    {
        $modx = self::env(true);
        $status = new FakeStatus(['id' => 5, 'actor' => 1]);
        $status->modx = $modx;
        $modx->statuses[] = $status;
        $activity = new FakeActivity(['id' => 13, 'actor' => 1, 'status' => 5, 'action' => 'Create']);
        $activity->modx = $modx;
        $modx->activities[] = $activity;
        $row = new FakeInbound(['id' => 3, 'status' => 5, 'type' => 'Like', 'actor' => 'https://remote.example/other']);
        $row->modx = $modx;
        $modx->inbounds[] = $row;

        $visible = self::runProcessor($modx, InboundGetList::class, ['owner' => 1]);
        self::assertEqualsCanonicalizing([1, 3], array_column(self::rows($visible), 'id'));

        $modx->pdo->failMuteRead = true;
        $hidden = self::runProcessor($modx, InboundGetList::class, ['owner' => 1]);
        self::assertSame(0, (int)$hidden['total']);
        self::assertSame([], self::rows($hidden));
    }

    // --- reads: payloads ----------------------------------------------------

    public function test_an_account_user_cannot_fetch_another_actors_inbound_payload(): void
    {
        $response = self::runProcessor(self::env(true), InboundGetPayload::class, ['id' => 2]);

        self::assertFalse($response['success']);
        self::assertSame('permission_denied_processor', $response['message']);
    }

    public function test_an_account_user_can_fetch_their_own_inbound_payload(): void
    {
        $response = self::runProcessor(self::env(true), InboundGetPayload::class, ['id' => 1]);

        self::assertTrue($response['success']);
        self::assertSame(['type' => 'Like'], $response['object']['payload_json']);
    }

    public function test_an_admin_can_fetch_any_inbound_payload(): void
    {
        $response = self::runProcessor(self::env(false), InboundGetPayload::class, ['id' => 2]);

        self::assertTrue($response['success']);
        self::assertSame(['type' => 'Create'], $response['object']['payload_json']);
    }

    public function test_an_account_user_cannot_fetch_another_actors_activity_payload(): void
    {
        $response = self::runProcessor(self::env(true), ActivityGetPayload::class, ['id' => 12]);

        self::assertFalse($response['success']);
        self::assertSame('permission_denied_processor', $response['message']);
    }

    // --- writes: approve ----------------------------------------------------

    public function test_an_account_user_cannot_approve_a_foreign_follower(): void
    {
        $modx = self::env(true);
        $response = self::runProcessor($modx, FollowerUpdateFromGrid::class, [
            'data' => json_encode(['id' => 5, 'approved' => true]),
        ]);

        self::assertFalse($response['success']);
        self::assertSame(0, (int)self::follower($modx, 5)->get('approved'));
    }

    public function test_an_account_user_can_approve_their_own_follower(): void
    {
        $modx = self::env(true);
        $response = self::runProcessor($modx, FollowerUpdateFromGrid::class, [
            'data' => json_encode(['id' => 1, 'approved' => true]),
        ]);

        self::assertTrue($response['success']);
        self::assertSame(1, (int)self::follower($modx, 1)->get('approved'));
    }

    public function test_an_admin_can_approve_any_follower(): void
    {
        $modx = self::env(false);
        $response = self::runProcessor($modx, FollowerUpdateFromGrid::class, [
            'data' => json_encode(['id' => 5, 'approved' => true]),
        ]);

        self::assertTrue($response['success']);
        self::assertSame(1, (int)self::follower($modx, 5)->get('approved'));
    }

    // --- writes: remove -----------------------------------------------------

    public function test_an_account_user_cannot_remove_a_foreign_follower(): void
    {
        $modx = self::env(true);
        $response = self::runProcessor($modx, FollowerRemove::class, ['id' => 5]);

        self::assertFalse($response['success']);
        self::assertNotNull(self::follower($modx, 5));
    }

    public function test_an_account_user_cannot_bulk_remove_a_foreign_follower(): void
    {
        $modx = self::env(true);
        $response = self::runProcessor($modx, FollowerRemoveMultiple::class, ['followers' => '5']);

        self::assertFalse($response['success']);
        self::assertNotNull(self::follower($modx, 5));
    }

    public function test_an_account_user_can_remove_their_own_follower(): void
    {
        $modx = self::env(true);
        $response = self::runProcessor($modx, FollowerRemove::class, ['id' => 1]);

        self::assertTrue($response['success']);
        self::assertNull(self::follower($modx, 1));
    }

    public function test_an_admin_can_remove_any_follower(): void
    {
        $modx = self::env(false);
        $response = self::runProcessor($modx, FollowerRemove::class, ['id' => 5]);

        self::assertTrue($response['success']);
        self::assertNull(self::follower($modx, 5));
    }

    // --- an account user without an actor reads and writes nothing ---------

    public function test_an_account_user_without_an_actor_reads_no_activity(): void
    {
        $modx = self::env(true);
        $modx->actors = [];

        $rows = self::rows(self::runProcessor($modx, ActivityGetList::class, ['actor' => 2]));

        self::assertSame([], $rows);
    }

    public function test_an_account_user_without_an_actor_reads_no_followers(): void
    {
        $modx = self::env(true);
        $modx->actors = [];

        self::assertSame([], self::rows(self::runProcessor($modx, FollowerGetList::class)));
    }
}

<?php

namespace MatDave\ActivityPub\Tests\Unit\Processors;

use MatDave\ActivityPub\Processors\Account\GetSummary;
use MatDave\ActivityPub\Processors\Account\MarkSeen;
use MatDave\ActivityPub\Processors\Account\SavePreferences;
use MatDave\ActivityPub\Tests\Support\ConditionModx;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActivity;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActor;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeFollower;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeInbound;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeNotification;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeUserSetting;
use MatDave\ActivityPub\Tests\Support\Seeds;
use MatDave\ActivityPub\Utils\AccountState;
use MatDave\ActivityPub\Utils\Permissions;
use PHPUnit\Framework\TestCase;

/**
 * The self-service summary and preference processors. The fixture has two
 * actors: alice (id 1, the logged-in user) owns resources 42 and 43, bob
 * (id 2) owns 44. Alice has notification rows for all four types, plus
 * pending follower rows; bob's notifications must never count at alice's
 * summary. Inbound rows no longer feed the counts.
 */
final class AccountProcessorsTest extends TestCase
{
    private const OWNER = 'https://social.mysite.tld/activitypub/users/alice';

    private static function env(): ConditionModx
    {
        $modx = new ConditionModx(['site_url' => 'https://social.mysite.tld/']);
        $modx->user = Seeds::user(1, 'alice');

        self::addActor($modx, 1, 1, 'alice');
        self::addActor($modx, 2, 2, 'bob');

        self::addActivity($modx, 10, 1, 42, 'Create');
        self::addActivity($modx, 11, 1, 43, 'Create');
        self::addActivity($modx, 12, 2, 44, 'Create');

        // alice's notifications: 2 like, 1 reply, 2 share, 1 follow
        self::addNotification($modx, 1, 1, 'like', 'https://remote.example/notes/1');
        self::addNotification($modx, 1, 1, 'like', 'https://remote.example/notes/2');
        self::addNotification($modx, 1, 1, 'reply', 'https://remote.example/notes/3');
        self::addNotification($modx, 1, 1, 'share', 'https://remote.example/notes/4');
        self::addNotification($modx, 1, 1, 'share', 'https://remote.example/notes/5');
        self::addNotification($modx, 1, 1, 'follow', '');

        // bob's rows must never count for alice
        self::addNotification($modx, 2, 2, 'like', 'https://remote.example/notes/6');
        self::addNotification($modx, 2, 2, 'reply', 'https://remote.example/notes/7');

        self::addFollower($modx, 1, 1, 0);
        self::addFollower($modx, 2, 1, 1);
        self::addFollower($modx, 3, 2, 0);

        return $modx;
    }

    private static function addActor(ConditionModx $modx, int $id, int $userId, string $username): FakeActor
    {
        $actor = new FakeActor(['id' => $id, 'user' => $userId, 'username' => $username, 'type' => 'Person']);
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

    private static function addInbound(ConditionModx $modx, int $id, string $type, ?int $resource, ?string $target, int $createdon): FakeInbound
    {
        $inbound = new FakeInbound([
            'id' => $id,
            'type' => $type,
            'actor' => 'https://remote.example/actor',
            'resource' => $resource,
            'target' => $target,
            'createdon' => $createdon,
            'payload' => '{}',
        ]);
        $inbound->modx = $modx;
        $modx->inbounds[] = $inbound;

        return $inbound;
    }

    private static function addNotification(ConditionModx $modx, int $id, int $actorId, string $type, string $target, ?int $inbound = null): FakeNotification
    {
        $notification = new FakeNotification([
            'id' => $id,
            'actor' => $actorId,
            'type' => $type,
            'source' => 'https://remote.example/actor',
            'target' => $target,
            'inbound' => $inbound,
            'createdon' => 1000,
        ]);
        $notification->modx = $modx;
        $modx->notifications[] = $notification;

        return $notification;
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

    private static function seedPrefs(ConditionModx $modx, array $prefs, int $userId = 1): void
    {
        $row = new FakeUserSetting([
            'user' => $userId,
            'key' => AccountState::KEY,
            'namespace' => AccountState::NAMESPACE,
            'value' => json_encode($prefs),
        ]);
        $row->modx = $modx;
        $modx->userSettings[] = $row;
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

    private static function summary(ConditionModx $modx): array
    {
        return self::runProcessor($modx, GetSummary::class)['object'] ?? [];
    }

    // --- the counts --------------------------------------------------------

    public function test_the_summary_counts_every_type(): void
    {
        self::assertSame(
            ['like' => 2, 'reply' => 1, 'share' => 2, 'follow' => 1],
            self::summary(self::env())['counts']
        );
    }

    public function test_the_raw_counts_ignore_toggles(): void
    {
        $modx = self::env();
        $prefs = AccountState::defaults();
        $prefs['types']['like'] = false;
        self::seedPrefs($modx, $prefs);

        $summary = self::summary($modx);
        self::assertSame(0, $summary['counts']['like']);
        self::assertSame(2, $summary['raw']['like']);
    }

    public function test_inbound_rows_do_not_add_to_the_notification_counts(): void
    {
        $modx = self::env();
        self::addInbound($modx, 1, 'Like', 42, self::OWNER . '/posts/10', 1000);
        self::addInbound($modx, 2, 'Announce', 43, self::OWNER . '/posts/11', 1000);
        self::addInbound($modx, 3, 'Create', 42, self::OWNER . '/posts/900', 1000);

        $summary = self::summary($modx);
        self::assertSame(['like' => 2, 'reply' => 1, 'share' => 2, 'follow' => 1], $summary['raw']);
        self::assertSame(['like' => 2, 'reply' => 1, 'share' => 2, 'follow' => 1], $summary['counts']);
    }

    public function test_notifications_of_another_actor_are_excluded(): void
    {
        $summary = self::summary(self::env());
        self::assertSame(2, $summary['raw']['like']);
        self::assertSame(1, $summary['raw']['reply']);
        self::assertSame(2, $summary['raw']['share']);
    }

    public function test_the_pending_followers_are_counted(): void
    {
        $summary = self::summary(self::env());
        self::assertSame(1, $summary['pending_followers']);
        self::assertSame(1, $summary['raw']['follow']);
    }

    // --- read state and toggles -------------------------------------------

    public function test_a_legacy_seen_timestamp_does_not_hide_notifications(): void
    {
        $modx = self::env();
        $prefs = AccountState::defaults();
        $prefs['seen'] = ['like' => 999999, 'reply' => 999999, 'share' => 999999, 'follow' => 999999];
        self::seedPrefs($modx, $prefs);

        $summary = self::summary($modx);
        self::assertSame(2, $summary['counts']['like']);
        self::assertSame(1, $summary['counts']['reply']);
        self::assertSame(2, $summary['counts']['share']);
        self::assertSame(1, $summary['counts']['follow']);
        self::assertArrayNotHasKey('seen', $summary['prefs']);
    }

    public function test_pending_followers_are_separate_from_follow_notifications(): void
    {
        $modx = self::env();
        // a second pending follower row with no notification row
        self::addFollower($modx, 4, 1, 0);

        $summary = self::summary($modx);
        self::assertSame(2, $summary['pending_followers']);
        self::assertSame(1, $summary['raw']['follow']);
    }

    public function test_a_disabled_type_reports_zero_but_keeps_the_raw_count(): void
    {
        $modx = self::env();
        $prefs = AccountState::defaults();
        $prefs['types']['reply'] = false;
        self::seedPrefs($modx, $prefs);

        $summary = self::summary($modx);
        self::assertSame(0, $summary['counts']['reply']);
        self::assertSame(1, $summary['raw']['reply']);
        self::assertFalse($summary['enabled']['reply']);
    }

    // --- the actor states ---------------------------------------------------

    public function test_a_missing_actor_reports_zero_counts(): void
    {
        $modx = new ConditionModx(['site_url' => 'https://social.mysite.tld/']);
        $modx->user = Seeds::user(1, 'alice');
        $modx->permissions = [Permissions::ACTOR_CREATE => false];

        $summary = self::summary($modx);
        self::assertNull($summary['actor']);
        self::assertSame(['like' => 0, 'reply' => 0, 'share' => 0, 'follow' => 0], $summary['counts']);
        self::assertSame(['like' => 0, 'reply' => 0, 'share' => 0, 'follow' => 0], $summary['raw']);
        self::assertFalse($summary['can_create_actor']);
    }

    public function test_a_missing_notification_table_reads_zero_counts_without_error(): void
    {
        $modx = self::env();
        $modx->existingTables = array_values(array_diff($modx->existingTables, ['modx_ap_notification']));

        $summary = self::summary($modx);

        self::assertSame(['like' => 0, 'reply' => 0, 'share' => 0, 'follow' => 0], $summary['raw']);
        self::assertSame(['like' => 0, 'reply' => 0, 'share' => 0, 'follow' => 0], $summary['counts']);
        // pending follower rows are still read from ap_follower
        self::assertSame(1, $summary['pending_followers']);
    }

    public function test_a_soft_deleted_actor_is_reported(): void
    {
        $modx = self::env();
        $modx->actors[0]->set('deletedon', 1700000000);

        $summary = self::summary($modx);
        self::assertTrue($summary['actor']['deleted']);
        self::assertSame('alice', $summary['actor']['username']);
        self::assertSame(self::OWNER, $summary['actor']['uri']);
        self::assertSame(2, $summary['counts']['like']);
    }

    public function test_the_actor_uri_is_the_owner_uri(): void
    {
        self::assertSame(self::OWNER, self::summary(self::env())['actor']['uri']);
    }

    public function test_the_actor_summary_carries_the_raw_editable_profile_fields(): void
    {
        $modx = self::env();
        $actor = $modx->actors[0];
        $actor->set('type', 'Service');
        $actor->set('fullname', 'Alice');
        $actor->set('profile', '~alice');
        $actor->set('icon', 'avatar.png');
        $actor->set('manuallyApprovesFollowers', 1);

        $summary = self::summary($modx);

        self::assertSame([
            'id' => 1,
            'username' => 'alice',
            'uri' => self::OWNER,
            'deleted' => false,
            'type' => 'Service',
            'fullname' => 'Alice',
            'profile' => '~alice',
            'icon' => 'avatar.png',
            'manuallyApprovesFollowers' => true,
        ], $summary['actor']);
        self::assertArrayNotHasKey('privatekey', $summary['actor']);
        self::assertArrayNotHasKey('publickey', $summary['actor']);
    }

    // --- SavePreferences ----------------------------------------------------

    public function test_save_preferences_persists_the_types(): void
    {
        $modx = self::env();
        $response = self::runProcessor($modx, SavePreferences::class, [
            'types' => json_encode(['like' => false, 'follow' => true]),
        ]);

        self::assertTrue($response['success']);
        self::assertFalse($response['object']['types']['like']);
        self::assertTrue($response['object']['types']['follow']);
        self::assertArrayNotHasKey('seen', $response['object']);
        self::assertFalse((new AccountState($modx))->load(1)['types']['like']);
    }

    public function test_save_preferences_rejects_an_unknown_type(): void
    {
        $response = self::runProcessor(self::env(), SavePreferences::class, [
            'types' => json_encode(['mention' => true]),
        ]);

        self::assertFalse($response['success']);
        self::assertSame('activitypub.account_err_type', $response['message']);
    }

    public function test_save_preferences_rejects_a_non_object_payload(): void
    {
        $response = self::runProcessor(self::env(), SavePreferences::class, ['types' => 'not json']);

        self::assertFalse($response['success']);
    }

    public function test_save_preferences_is_idempotent(): void
    {
        $modx = self::env();
        $props = ['types' => json_encode(['like' => false])];
        self::runProcessor($modx, SavePreferences::class, $props);
        $second = self::runProcessor($modx, SavePreferences::class, $props);

        self::assertTrue($second['success']);
        self::assertCount(1, $modx->userSettings);
    }

    // --- MarkSeen -----------------------------------------------------------

    private static function markSeen(ConditionModx $modx, array $props): array
    {
        return self::runProcessor($modx, MarkSeen::class, $props);
    }

    public function test_mark_seen_deletes_only_the_named_types(): void
    {
        $modx = self::env();
        $response = self::markSeen($modx, ['types' => 'like,share']);

        self::assertTrue($response['success']);
        self::assertSame(['like', 'reply', 'share', 'follow'], array_keys($response['object']['types']));
        self::assertSame(
            ['reply', 'follow'],
            array_values(array_map(fn ($row) => $row->get('type'), array_filter(
                $modx->notifications,
                fn ($row) => (int)$row->get('actor') === 1
            )))
        );
        self::assertCount(2, array_filter($modx->notifications, fn ($row) => (int)$row->get('actor') === 2));
    }

    public function test_mark_seen_deletes_every_type_when_none_is_named(): void
    {
        $modx = self::env();
        $response = self::markSeen($modx, ['types' => 'all']);

        self::assertTrue($response['success']);
        self::assertSame(['like', 'reply', 'share', 'follow'], array_keys($response['object']['types']));
        self::assertSame([], array_values(array_filter($modx->notifications, fn ($row) => (int)$row->get('actor') === 1)));
        self::assertCount(2, array_values(array_filter($modx->notifications, fn ($row) => (int)$row->get('actor') === 2)));
        self::assertSame(1, self::summary($modx)['pending_followers']);
    }

    public function test_mark_seen_returns_the_unmodified_preferences(): void
    {
        $modx = self::env();
        $prefs = AccountState::defaults();
        $prefs['types']['like'] = false;
        self::seedPrefs($modx, $prefs);

        $response = self::markSeen($modx, ['types' => 'reply']);

        self::assertTrue($response['success']);
        self::assertFalse($response['object']['types']['like']);
        self::assertTrue($response['object']['types']['reply']);
    }

    public function test_mark_seen_refuses_an_unknown_type(): void
    {
        $modx = self::env();
        $before = count($modx->notifications);

        $response = self::markSeen($modx, ['types' => 'like,mention']);

        self::assertFalse($response['success']);
        self::assertSame('activitypub.account_err_type', $response['message']);
        self::assertCount($before, $modx->notifications);
    }

    public function test_mark_seen_without_the_notification_table_still_returns_the_prefs(): void
    {
        $modx = self::env();
        $modx->existingTables = array_values(array_diff($modx->existingTables, ['modx_ap_notification']));

        $response = self::markSeen($modx, ['types' => 'all']);

        self::assertTrue($response['success']);
        self::assertSame(['like', 'reply', 'share', 'follow'], array_keys($response['object']['types']));
    }

    public function test_mark_seen_is_idempotent(): void
    {
        $modx = self::env();
        self::markSeen($modx, ['types' => 'like']);
        $second = self::markSeen($modx, ['types' => 'like']);

        self::assertTrue($second['success']);
        self::assertSame([], array_values(array_filter($modx->notifications, fn ($row) => (int)$row->get('actor') === 1 && $row->get('type') === 'like')));
    }
}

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
use MatDave\ActivityPub\Tests\Support\Fakes\FakeUserSetting;
use MatDave\ActivityPub\Tests\Support\Seeds;
use MatDave\ActivityPub\Utils\AccountState;
use MatDave\ActivityPub\Utils\Permissions;
use PHPUnit\Framework\TestCase;

/**
 * The self-service summary and preference processors. The fixture has two
 * actors: alice (id 1, the logged-in user) owns resources 42 and 43, bob
 * (id 2) owns 44. The inbound rows cover the four counting rules, including
 * a like that only names alice's canonical post URI, a reply that names its
 * own target, and rows of bob that must never count.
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

        $post42 = self::OWNER . '/posts/10';
        $post43 = self::OWNER . '/posts/11';
        self::addInbound($modx, 1, 'Like', 42, 'https://remote.example/notes/1', 1000);
        self::addInbound($modx, 2, 'Like', null, $post42, 2000);
        self::addInbound($modx, 3, 'Like', null, 'https://remote.example/notes/2', 3000);
        self::addInbound($modx, 4, 'Announce', 43, 'https://remote.example/notes/3', 1000);
        self::addInbound($modx, 5, 'Create', 42, self::OWNER . '/posts/900', 1000);
        self::addInbound($modx, 6, 'Create', null, $post42, 2000);
        self::addInbound($modx, 7, 'Create', 44, 'https://remote.example/notes/4', 500);
        self::addInbound($modx, 8, 'Like', 44, 'https://remote.example/notes/5', 500);
        self::addInbound($modx, 9, 'Announce', null, $post43, 3000);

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

    public function test_a_like_that_only_names_my_post_uri_counts(): void
    {
        self::assertSame(2, self::summary(self::env())['raw']['like']);
    }

    public function test_a_like_on_an_external_target_without_my_resource_is_excluded(): void
    {
        // row 3 (resource null, external target) is the only like that may
        // not count; the two counted likes prove the exclusion is specific
        self::assertSame(2, self::summary(self::env())['raw']['like']);
    }

    public function test_a_reply_counts_by_resource_not_target(): void
    {
        // row 6 targets alice's post URI but carries no resource: counting
        // replies by target would make this two instead of one
        self::assertSame(1, self::summary(self::env())['raw']['reply']);
    }

    public function test_rows_of_another_actors_resources_are_excluded(): void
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

    // --- seen and toggles ---------------------------------------------------

    public function test_seen_timestamps_reduce_the_counts(): void
    {
        $modx = self::env();
        $prefs = AccountState::defaults();
        $prefs['seen']['like'] = 1500;
        $prefs['seen']['share'] = 2500;
        self::seedPrefs($modx, $prefs);

        $summary = self::summary($modx);
        self::assertSame(1, $summary['counts']['like']);
        self::assertSame(1, $summary['counts']['share']);
        self::assertSame(1, $summary['counts']['reply']);
        self::assertSame(['like' => 2, 'reply' => 1, 'share' => 2, 'follow' => 1], $summary['raw']);
    }

    public function test_pending_follows_ignore_the_seen_timestamp(): void
    {
        $modx = self::env();
        $prefs = AccountState::defaults();
        $prefs['seen']['follow'] = 999999;
        self::seedPrefs($modx, $prefs);

        self::assertSame(1, self::summary($modx)['counts']['follow']);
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
        self::assertFalse($summary['can_create_actor']);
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

    private static function markSeen(ConditionModx $modx, array $props, int $now = 1700000000): array
    {
        $modx->error->reset();
        $processor = MarkSeen::getInstance($modx, MarkSeen::class, $props);
        $processor->now = $now;
        $response = $processor->run()->response;

        return is_array($response) ? $response : (json_decode((string)$response, true) ?? []);
    }

    public function test_mark_seen_stamps_the_named_types(): void
    {
        $response = self::markSeen(self::env(), ['types' => 'like,share']);

        self::assertTrue($response['success']);
        self::assertSame(1700000000, $response['object']['seen']['like']);
        self::assertSame(1700000000, $response['object']['seen']['share']);
        self::assertSame(0, $response['object']['seen']['reply']);
    }

    public function test_mark_seen_stamps_every_type_when_none_is_named(): void
    {
        $response = self::markSeen(self::env(), ['types' => 'all']);

        foreach (AccountState::TYPES as $type) {
            self::assertSame(1700000000, $response['object']['seen'][$type]);
        }
    }

    public function test_mark_seen_is_idempotent(): void
    {
        $modx = self::env();
        self::markSeen($modx, ['types' => 'like']);
        $second = self::markSeen($modx, ['types' => 'like']);

        self::assertTrue($second['success']);
        self::assertSame(1700000000, (new AccountState($modx))->load(1)['seen']['like']);
    }
}

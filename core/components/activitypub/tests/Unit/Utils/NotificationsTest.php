<?php

namespace MatDave\ActivityPub\Tests\Unit\Utils;

use InvalidArgumentException;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Tests\Support\ConditionModx;
use MatDave\ActivityPub\Tests\Support\FakeModx;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActivity;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeInbound;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeMute;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeNotification;
use MatDave\ActivityPub\Tests\Support\Seeds;
use MatDave\ActivityPub\Utils\Notifications;
use PHPUnit\Framework\TestCase;

/**
 * The ap_notification table service: insertion, grouped counts, deletes by
 * actor/type, by inbound id, by follow source and by remote source, plus the
 * pre-upgrade no-op when the table does not exist.
 */
final class NotificationsTest extends TestCase
{
    private static function env(): FakeModx
    {
        return Seeds::modx();
    }

    private static function add(FakeModx $modx, array $data): FakeNotification
    {
        $row = new FakeNotification($data);
        $row->modx = $modx;
        $modx->notifications[] = $row;
        return $row;
    }

    public function test_record_inserts_one_row_with_its_fields(): void
    {
        $modx = self::env();
        $id = (new Notifications($modx))->record(4, 'like', 'https://remote.example/bob', 'https://social.mysite.tld/posts/10', 77, 12345);

        self::assertGreaterThan(0, $id);
        self::assertCount(1, $modx->notifications);
        $row = $modx->notifications[0];
        self::assertSame(4, (int)$row->get('actor'));
        self::assertSame('like', $row->get('type'));
        self::assertSame('https://remote.example/bob', $row->get('source'));
        self::assertSame('https://social.mysite.tld/posts/10', $row->get('target'));
        self::assertSame(77, (int)$row->get('inbound'));
        self::assertSame(12345, (int)$row->get('createdon'));
    }

    public function test_record_uses_the_current_time_for_follows_with_no_inbound(): void
    {
        $modx = self::env();
        $notifications = new Notifications($modx);

        $notifications->record(4, 'follow', 'https://remote.example/bob', '', null);

        self::assertNull($modx->notifications[0]->get('inbound'));
        self::assertSame('', $modx->notifications[0]->get('target'));
        self::assertGreaterThan(0, (int)$modx->notifications[0]->get('createdon'));
    }

    public function test_record_rejects_an_unknown_type(): void
    {
        $modx = self::env();

        self::assertSame(0, (new Notifications($modx))->record(4, 'mention', 'https://remote.example/bob'));
        self::assertSame([], $modx->notifications);
    }

    public function test_counts_groups_by_type_for_one_actor_only(): void
    {
        $modx = self::env();
        $n = new Notifications($modx);
        $n->record(1, 'like', 'a', 't');
        $n->record(1, 'like', 'b', 't');
        $n->record(1, 'reply', 'a', 't');
        $n->record(2, 'like', 'c', 't');

        self::assertSame(['like' => 2, 'reply' => 1, 'share' => 0, 'follow' => 0], $n->counts(1));
        self::assertSame(['like' => 1, 'reply' => 0, 'share' => 0, 'follow' => 0], $n->counts(2));
        self::assertSame(['like' => 0, 'reply' => 0, 'share' => 0, 'follow' => 0], $n->counts(99));
    }

    public function test_counts_recheck_linked_inbound_moderation(): void
    {
        $modx = new ConditionModx(['site_url' => Seeds::SITE_URL]);
        foreach ([1 => 42, 2 => 43] as $actor => $resource) {
            $activity = new FakeActivity(['id' => $resource, 'actor' => $actor, 'resource' => $resource, 'action' => 'Create']);
            $activity->modx = $modx;
            $modx->activities[] = $activity;
        }
        $rows = [
            ['id' => 1, 'actor' => 'bob', 'type' => 'Like', 'resource' => 42],
            ['id' => 2, 'actor' => 'bob', 'type' => 'Create', 'resource' => 42, 'approved' => 0, 'payload' => '{"object":{"content":"hello"}}'],
            ['id' => 3, 'actor' => 'carol', 'type' => 'Create', 'resource' => 42, 'payload' => '{"object":{"content":"blocked word"}}'],
            ['id' => 4, 'actor' => 'bob', 'type' => 'Like', 'resource' => 43],
        ];
        foreach ($rows as $data) {
            $inbound = new FakeInbound($data);
            $inbound->modx = $modx;
            $modx->inbounds[] = $inbound;
        }
        self::add($modx, ['actor' => 1, 'type' => 'like', 'inbound' => 1]);
        self::add($modx, ['actor' => 1, 'type' => 'reply', 'inbound' => 2]);
        self::add($modx, ['actor' => 1, 'type' => 'reply', 'inbound' => 3]);
        self::add($modx, ['actor' => 2, 'type' => 'like', 'inbound' => 4]);
        self::add($modx, ['actor' => 1, 'type' => 'like', 'inbound' => 4]);
        self::add($modx, ['actor' => 1, 'type' => 'like', 'inbound' => 999]);
        self::add($modx, ['actor' => 1, 'type' => 'follow']);

        $notifications = new Notifications($modx);
        self::assertSame(['like' => 1, 'reply' => 1, 'share' => 0, 'follow' => 1], $notifications->counts(1));
        $modx->inbounds[1]->set('approved', 1);
        $modx->config['activitypub.blocked_terms'] = 'blocked';
        $mute = new FakeMute(['actor' => 1, 'remote' => 'bob']);
        $mute->modx = $modx;
        $modx->mutes[] = $mute;
        self::assertSame(['like' => 0, 'reply' => 0, 'share' => 0, 'follow' => 1], $notifications->counts(1));
        self::assertSame(['like' => 1, 'reply' => 0, 'share' => 0, 'follow' => 0], $notifications->counts(2));
        $modx->mutes = [];
        $modx->config['activitypub.blocked_terms'] = '';
        self::assertSame(['like' => 1, 'reply' => 2, 'share' => 0, 'follow' => 1], $notifications->counts(1));
        $modx->inbounds = array_values(array_filter($modx->inbounds, fn ($row) => (int)$row->get('id') !== 1));
        self::assertSame(['like' => 0, 'reply' => 2, 'share' => 0, 'follow' => 1], $notifications->counts(1));
        $modx->existingTables = array_values(array_diff($modx->existingTables, ['modx_ap_mute']));
        self::assertSame(['like' => 0, 'reply' => 0, 'share' => 0, 'follow' => 1], $notifications->counts(1));
    }

    public function test_delete_for_actor_deletes_every_type_by_default(): void
    {
        $modx = self::env();
        $n = new Notifications($modx);
        foreach (['like', 'reply', 'share', 'follow'] as $type) {
            $n->record(1, $type, 'https://remote.example/bob');
        }
        $n->record(2, 'like', 'https://remote.example/carol');

        self::assertSame(4, $n->deleteForActor(1));

        $left = array_values($modx->notifications);
        self::assertCount(1, $left);
        self::assertSame(2, (int)$left[0]->get('actor'));
    }

    public function test_delete_for_actor_with_types_deletes_only_those_types(): void
    {
        $modx = self::env();
        $n = new Notifications($modx);
        foreach (['like', 'reply', 'share', 'follow'] as $type) {
            $n->record(1, $type, 'https://remote.example/bob');
        }

        self::assertSame(2, $n->deleteForActor(1, ['like', 'share']));

        $left = array_values(array_map(fn ($row) => $row->get('type'), $modx->notifications));
        self::assertSame(['reply', 'follow'], $left);
    }

    public function test_delete_for_actor_refuses_an_unknown_type(): void
    {
        $modx = self::env();
        $n = new Notifications($modx);
        $n->record(1, 'like', 'https://remote.example/bob');

        try {
            $n->deleteForActor(1, ['like', 'mention']);
            self::fail('expected InvalidArgumentException');
        } catch (InvalidArgumentException) {
            self::assertCount(1, $modx->notifications);
        }
    }

    public function test_delete_by_inbound_removes_only_the_referencing_row(): void
    {
        $modx = self::env();
        $n = new Notifications($modx);
        $n->record(1, 'like', 'https://remote.example/bob', 't', 10);
        $n->record(1, 'reply', 'https://remote.example/bob', 't', 11);
        $n->record(1, 'follow', 'https://remote.example/bob', '', null);

        self::assertSame(1, $n->deleteByInbound(10));

        $left = array_values(array_map(fn ($row) => $row->get('type'), $modx->notifications));
        self::assertSame(['reply', 'follow'], $left);
    }

    public function test_delete_by_follow_source_can_be_scoped_to_one_actor(): void
    {
        $modx = self::env();
        $n = new Notifications($modx);
        $n->record(1, 'follow', 'https://remote.example/bob');
        $n->record(2, 'follow', 'https://remote.example/bob');
        $n->record(1, 'like', 'https://remote.example/bob', 't', 5);

        self::assertSame(1, $n->deleteByFollowSource('https://remote.example/bob', 1));

        $left = array_values(array_map(
            fn ($row) => $row->get('actor') . ':' . $row->get('type'),
            $modx->notifications
        ));
        sort($left);
        self::assertSame(['1:like', '2:follow'], $left);
    }

    public function test_delete_by_source_removes_every_notification_of_the_remote_across_actors(): void
    {
        $modx = self::env();
        $n = new Notifications($modx);
        $n->record(1, 'like', 'https://remote.example/bob', 't', 5);
        $n->record(1, 'follow', 'https://remote.example/bob');
        $n->record(2, 'reply', 'https://remote.example/bob', 't', 6);
        $n->record(1, 'like', 'https://remote.example/carol', 't', 7);

        self::assertSame(3, $n->deleteBySource('https://remote.example/bob'));

        $left = array_values($modx->notifications);
        self::assertCount(1, $left);
        self::assertSame('https://remote.example/carol', $left[0]->get('source'));
    }

    public function test_missing_table_makes_every_operation_a_noop(): void
    {
        $modx = self::env();
        $modx->existingTables = array_values(array_diff($modx->existingTables, ['modx_ap_notification']));
        // a row in the in-memory store must stay untouched when the table is absent
        self::add($modx, ['actor' => 1, 'type' => 'like', 'source' => 'https://remote.example/bob']);
        $n = new Notifications($modx);

        self::assertFalse($n->isReady());
        self::assertSame(0, $n->record(1, 'like', 'https://remote.example/bob'));
        self::assertSame(['like' => 0, 'reply' => 0, 'share' => 0, 'follow' => 0], $n->counts(1));
        self::assertSame(0, $n->deleteForActor(1));
        self::assertSame(0, $n->deleteByInbound(1));
        self::assertSame(0, $n->deleteByFollowSource('https://remote.example/bob'));
        self::assertSame(0, $n->deleteBySource('https://remote.example/bob'));
        self::assertCount(1, $modx->notifications);
    }

    public function test_service_probe_reports_the_notification_table_presence(): void
    {
        $modx = self::env();
        $svc = (new \ReflectionClass(Service::class))->newInstanceWithoutConstructor();
        $svc->modx = $modx;
        self::assertTrue($svc->notificationsReady());

        $missing = self::env();
        $missing->existingTables = array_values(array_diff($missing->existingTables, ['modx_ap_notification']));
        $svc2 = (new \ReflectionClass(Service::class))->newInstanceWithoutConstructor();
        $svc2->modx = $missing;
        self::assertFalse($svc2->notificationsReady());
    }

    public function test_inbound_type_mapping(): void
    {
        self::assertSame('reply', Notifications::typeForInbound('Create'));
        self::assertSame('like', Notifications::typeForInbound('Like'));
        self::assertSame('share', Notifications::typeForInbound('Announce'));
        self::assertNull(Notifications::typeForInbound('Follow'));
        self::assertNull(Notifications::typeForInbound('Delete'));
    }
}

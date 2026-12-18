<?php

namespace MatDave\ActivityPub\Tests\Unit\Utils;

use InvalidArgumentException;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActor;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeNotification;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeUserSetting;
use MatDave\ActivityPub\Tests\Support\Seeds;
use MatDave\ActivityPub\Utils\AccountState;
use PHPUnit\Framework\TestCase;

/**
 * The per-user notification preferences: one modUserSetting row in the
 * activitypub namespace holding only the type toggles. Missing rows have
 * defaults, a malformed value falls back, old `seen` documents still load
 * (ignored), and unknown type keys are refused.
 */
final class AccountStateTest extends TestCase
{
    private static function state(): AccountState
    {
        return new AccountState(Seeds::modx());
    }

    private static function addActor($modx, int $id, int $userId): FakeActor
    {
        $actor = new FakeActor(['id' => $id, 'user' => $userId, 'username' => 'user' . $userId]);
        $actor->modx = $modx;
        $modx->actors[] = $actor;
        return $actor;
    }

    private static function addNotification($modx, int $actorId, string $type): FakeNotification
    {
        $row = new FakeNotification(['actor' => $actorId, 'type' => $type, 'source' => 'https://remote.example/bob']);
        $row->modx = $modx;
        $modx->notifications[] = $row;
        return $row;
    }

    public static function defaultTypesProvider(): array
    {
        return [
            'like' => ['like'],
            'reply' => ['reply'],
            'share' => ['share'],
            'follow' => ['follow'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('defaultTypesProvider')]
    public function test_missing_row_reads_the_defaults(string $type): void
    {
        $prefs = self::state()->load(1);

        self::assertTrue($prefs['types'][$type]);
        self::assertSame(['like', 'reply', 'share', 'follow'], array_keys($prefs['types']));
        self::assertSame(['types'], array_keys($prefs));
    }

    public function test_store_and_reload_round_trips_the_types(): void
    {
        $state = self::state();
        $saved = $state->saveTypes(7, ['like' => false, 'share' => false]);

        self::assertFalse($saved['types']['like']);
        self::assertFalse($saved['types']['share']);
        self::assertTrue($saved['types']['reply']);

        $reloaded = $state->load(7);
        self::assertSame($saved, $reloaded);
    }

    public function test_the_row_sits_in_the_activitypub_namespace(): void
    {
        $modx = Seeds::modx();
        (new AccountState($modx))->saveTypes(7, ['reply' => false]);

        $row = $modx->getObject(\MODX\Revolution\modUserSetting::class, [
            'user' => 7,
            'key' => AccountState::KEY,
            'namespace' => 'activitypub',
        ]);
        self::assertNotNull($row);
        self::assertSame('activitypub', $row->get('namespace'));
    }

    public function test_mark_seen_deletes_the_actors_notifications_and_returns_the_prefs(): void
    {
        $modx = Seeds::modx();
        self::addActor($modx, 10, 7);
        self::addNotification($modx, 10, 'like');
        self::addNotification($modx, 10, 'reply');
        $state = new AccountState($modx);

        $prefs = $state->markSeen(7, ['like']);

        self::assertSame(['types' => array_fill_keys(AccountState::TYPES, true)], $prefs);
        $left = array_values($modx->notifications);
        self::assertCount(1, $left);
        self::assertSame('reply', $left[0]->get('type'));
    }

    public function test_mark_seen_defaults_to_every_type(): void
    {
        $modx = Seeds::modx();
        self::addActor($modx, 10, 7);
        foreach (AccountState::TYPES as $type) {
            self::addNotification($modx, 10, $type);
        }

        (new AccountState($modx))->markSeen(7, []);

        self::assertSame([], $modx->notifications);
    }

    public function test_a_malformed_value_falls_back_to_the_defaults(): void
    {
        $modx = Seeds::modx();
        $row = new FakeUserSetting(['user' => 7, 'key' => AccountState::KEY, 'namespace' => 'activitypub', 'value' => '{broken json']);
        $row->modx = $modx;
        $modx->userSettings[] = $row;

        self::assertSame(AccountState::defaults(), (new AccountState($modx))->load(7));
    }

    public function test_a_partial_document_keeps_the_other_defaults_and_ignores_seen(): void
    {
        $prefs = AccountState::normalize('{"types":{"like":false},"seen":{"reply":"1700000000"}}');

        self::assertFalse($prefs['types']['like']);
        self::assertTrue($prefs['types']['follow']);
        self::assertSame(['types'], array_keys($prefs));
    }

    public function test_an_old_stored_document_with_seen_loads_without_breaking(): void
    {
        $modx = Seeds::modx();
        $row = new FakeUserSetting([
            'user' => 7,
            'key' => AccountState::KEY,
            'namespace' => 'activitypub',
            'value' => json_encode([
                'types' => ['like' => false, 'reply' => true, 'share' => false, 'follow' => true],
                'seen' => ['like' => 1700000000, 'reply' => 1, 'share' => 2, 'follow' => 3],
            ]),
        ]);
        $row->modx = $modx;
        $modx->userSettings[] = $row;

        $prefs = (new AccountState($modx))->load(7);

        self::assertFalse($prefs['types']['like']);
        self::assertTrue($prefs['types']['follow']);
        self::assertArrayNotHasKey('seen', $prefs);
    }

    public function test_unknown_type_keys_are_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        self::state()->saveTypes(7, ['mention' => true]);
    }

    public function test_saving_types_drops_a_legacy_seen_map(): void
    {
        $modx = Seeds::modx();
        $row = new FakeUserSetting([
            'user' => 7,
            'key' => AccountState::KEY,
            'namespace' => 'activitypub',
            'value' => '{"types":{"like":true,"reply":true,"share":true,"follow":true},"seen":{"like":1700000000}}',
        ]);
        $row->modx = $modx;
        $modx->userSettings[] = $row;

        $prefs = (new AccountState($modx))->saveTypes(7, ['reply' => false]);

        self::assertFalse($prefs['types']['reply']);
        self::assertArrayNotHasKey('seen', $prefs);
        self::assertSame(['types' => $prefs['types']], json_decode((string)$row->get('value'), true));
    }
}

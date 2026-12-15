<?php

namespace MatDave\ActivityPub\Tests\Unit\Utils;

use InvalidArgumentException;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeUserSetting;
use MatDave\ActivityPub\Tests\Support\Seeds;
use MatDave\ActivityPub\Utils\AccountState;
use PHPUnit\Framework\TestCase;

/**
 * The per-user notification state: one modUserSetting row in the activitypub
 * namespace. Missing rows have defaults, a malformed value falls back, and
 * unknown type keys are refused.
 */
final class AccountStateTest extends TestCase
{
    private static function state(): AccountState
    {
        return new AccountState(Seeds::modx());
    }

    public static function defaultsProvider(): array
    {
        return [
            'every type on' => ['types', 'like', true],
            'no type seen yet' => ['seen', 'follow', 0],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('defaultsProvider')]
    public function test_missing_row_reads_the_defaults(string $half, string $type, mixed $expected): void
    {
        $prefs = self::state()->load(1);

        self::assertSame($expected, $prefs[$half][$type]);
        self::assertSame(['like', 'reply', 'share', 'follow'], array_keys($prefs['types']));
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

    public function test_mark_seen_advances_the_timestamp(): void
    {
        $state = self::state();
        $state->markSeen(7, ['like'], 1700000000);

        self::assertSame(1700000000, $state->load(7)['seen']['like']);
        self::assertSame(0, $state->load(7)['seen']['reply']);
    }

    public function test_mark_seen_defaults_to_every_type(): void
    {
        $state = self::state();
        $prefs = $state->markSeen(7, [], 1700000000);

        foreach (AccountState::TYPES as $type) {
            self::assertSame(1700000000, $prefs['seen'][$type]);
        }
    }

    public function test_mark_seen_is_idempotent(): void
    {
        $state = self::state();
        $state->markSeen(7, ['reply'], 1700000000);
        $second = $state->markSeen(7, ['reply'], 1700000000);

        self::assertSame(1700000000, $second['seen']['reply']);
    }

    public function test_a_malformed_value_falls_back_to_the_defaults(): void
    {
        $modx = Seeds::modx();
        $row = new FakeUserSetting(['user' => 7, 'key' => AccountState::KEY, 'namespace' => 'activitypub', 'value' => '{broken json']);
        $row->modx = $modx;
        $modx->userSettings[] = $row;

        self::assertSame(AccountState::defaults(), (new AccountState($modx))->load(7));
    }

    public function test_a_partial_document_keeps_the_other_defaults(): void
    {
        $prefs = AccountState::normalize('{"types":{"like":false},"seen":{"reply":"1700000000"}}');

        self::assertFalse($prefs['types']['like']);
        self::assertTrue($prefs['types']['follow']);
        self::assertSame(1700000000, $prefs['seen']['reply']);
        self::assertSame(0, $prefs['seen']['share']);
    }

    public function test_unknown_type_keys_are_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        self::state()->saveTypes(7, ['mention' => true]);
    }

    public function test_saving_types_keeps_the_seen_timestamps(): void
    {
        $state = self::state();
        $state->markSeen(7, ['like'], 1700000000);
        $prefs = $state->saveTypes(7, ['reply' => false]);

        self::assertSame(1700000000, $prefs['seen']['like']);
        self::assertFalse($prefs['types']['reply']);
    }
}

<?php

namespace MatDave\ActivityPub\Tests\Unit\Processors;

use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Processors\Account\UpdateActor;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Tests\Support\ConditionModx;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActor;
use MatDave\ActivityPub\Tests\Support\SeamDelivery;
use MatDave\ActivityPub\Tests\Support\Seeds;
use MatDave\ActivityPub\Utils\Permissions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The self-service profile update processor: the logged-in user's own actor is
 * updated, identity/keys/other actors are never touched from the request, and
 * the validation mirrors Actor\Create.
 */
final class AccountUpdateActorTest extends TestCase
{
    private const OWNER = 'https://social.mysite.tld/activitypub/users/alice';

    private static function env(): ConditionModx
    {
        $modx = new ConditionModx(['site_url' => 'https://social.mysite.tld/']);
        $modx->user = Seeds::user(1, 'alice');

        self::addActor($modx, [
            'id' => 1,
            'user' => 1,
            'username' => 'alice',
            'type' => 'Person',
            'fullname' => 'Alice Old',
            'profile' => '~alice-old',
            'icon' => 'old.png',
            'manuallyApprovesFollowers' => 0,
            'privatekey' => 'PRIVKEY-1',
            'publickey' => 'PUBKEY-1',
        ]);
        self::addActor($modx, [
            'id' => 2,
            'user' => 2,
            'username' => 'bob',
            'type' => 'Person',
            'fullname' => 'Bob',
            'profile' => '~bob',
            'icon' => 'bob.png',
            'manuallyApprovesFollowers' => 0,
            'privatekey' => 'PRIVKEY-2',
            'publickey' => 'PUBKEY-2',
        ]);

        $svc = (new \ReflectionClass(Service::class))->newInstanceWithoutConstructor();
        $svc->modx = $modx;
        $svc->setDelivery(new SeamDelivery($modx));
        $modx->services->items['activitypub'] = $svc;

        return $modx;
    }

    private static function addActor(ConditionModx $modx, array $data): FakeActor
    {
        $actor = new FakeActor($data);
        $actor->modx = $modx;
        $modx->actors[] = $actor;

        return $actor;
    }

    private static function runProcessor(ConditionModx $modx, array $props = []): array
    {
        $modx->error->reset();
        $response = UpdateActor::getInstance($modx, UpdateActor::class, $props)->run()->response;
        if (is_string($response)) {
            return json_decode($response, true) ?? [];
        }
        return is_array($response) ? $response : [];
    }

    public function test_updates_the_own_actor_and_returns_the_summary(): void
    {
        $modx = self::env();
        $response = self::runProcessor($modx, [
            'type' => 'Service',
            'fullname' => '  Alice Smith  ',
            'profile' => '  https://example.com/@alice  ',
            'icon' => '  avatar.png  ',
            'manuallyApprovesFollowers' => 'on',
        ]);

        self::assertTrue($response['success']);
        self::assertSame('activitypub.account.profile_saved', $response['message']);
        self::assertSame([
            'id' => 1,
            'username' => 'alice',
            'uri' => self::OWNER,
            'deleted' => false,
            'type' => 'Service',
            'fullname' => 'Alice Smith',
            'profile' => 'https://example.com/@alice',
            'icon' => 'avatar.png',
            'manuallyApprovesFollowers' => true,
        ], $response['object']);
        self::assertArrayNotHasKey('privatekey', $response['object']);
        self::assertArrayNotHasKey('publickey', $response['object']);

        $actor = $modx->actors[0];
        self::assertSame('Service', $actor->get('type'));
        self::assertSame('Alice Smith', $actor->get('fullname'));
        self::assertSame('https://example.com/@alice', $actor->get('profile'));
        self::assertSame('avatar.png', $actor->get('icon'));
        self::assertSame(1, $actor->get('manuallyApprovesFollowers'));
    }

    public function test_forged_identity_and_key_fields_are_ignored(): void
    {
        $modx = self::env();
        $response = self::runProcessor($modx, [
            'id' => 2,
            'user' => 2,
            'username' => 'hacked',
            'deletedon' => 1700000000,
            'createdon' => 12345,
            'privatekey' => 'EVIL',
            'publickey' => 'EVILPUB',
            'fullname' => 'Alice New',
        ]);

        self::assertTrue($response['success']);
        self::assertSame(1, $response['object']['id']);
        self::assertSame('alice', $response['object']['username']);

        $alice = $modx->actors[0];
        self::assertSame(1, $alice->get('user'));
        self::assertSame('alice', $alice->get('username'));
        self::assertSame('Alice New', $alice->get('fullname'));
        self::assertSame('PRIVKEY-1', $alice->get('privatekey'));
        self::assertSame('PUBKEY-1', $alice->get('publickey'));
        self::assertNull($alice->get('deletedon'));
        self::assertSame(0, $alice->get('createdon'));

        $bob = $modx->actors[1];
        self::assertSame('bob', $bob->get('username'));
        self::assertSame('Bob', $bob->get('fullname'));
        self::assertSame('Person', $bob->get('type'));
        self::assertSame('~bob', $bob->get('profile'));
        self::assertSame('bob.png', $bob->get('icon'));
        self::assertSame(0, $bob->get('manuallyApprovesFollowers'));
        self::assertSame('PRIVKEY-2', $bob->get('privatekey'));
        self::assertSame('PUBKEY-2', $bob->get('publickey'));
    }

    public function test_rejects_an_unknown_type_and_keeps_the_actor(): void
    {
        $modx = self::env();
        $response = self::runProcessor($modx, [
            'type' => 'Banana',
            'fullname' => 'Changed',
        ]);

        self::assertFalse($response['success']);
        self::assertSame('activitypub.actor_err_type', $response['message']);
        self::assertSame('Person', $modx->actors[0]->get('type'));
        self::assertSame('Alice Old', $modx->actors[0]->get('fullname'));
    }

    public function test_empty_or_absent_type_keeps_the_stored_type(): void
    {
        $modx = self::env();
        $modx->actors[0]->set('type', 'Group');

        $empty = self::runProcessor($modx, ['type' => '', 'fullname' => 'Alice Empty']);
        self::assertTrue($empty['success']);
        self::assertSame('Group', $modx->actors[0]->get('type'));

        $absent = self::runProcessor($modx, ['fullname' => 'Alice Absent']);
        self::assertTrue($absent['success']);
        self::assertSame('Group', $modx->actors[0]->get('type'));
    }

    public function test_long_values_are_clamped_like_actor_create(): void
    {
        $modx = self::env();
        $response = self::runProcessor($modx, [
            'fullname' => str_repeat('a', 150),
            'profile' => str_repeat('b', 300),
            'icon' => str_repeat('c', 300),
        ]);

        self::assertTrue($response['success']);
        self::assertSame(str_repeat('a', 100), $modx->actors[0]->get('fullname'));
        self::assertSame(str_repeat('b', 255), $modx->actors[0]->get('profile'));
        self::assertSame(str_repeat('c', 255), $modx->actors[0]->get('icon'));
    }

    public static function checkboxProvider(): array
    {
        return [
            'string one' => ['1', 1],
            'int one' => [1, 1],
            'bool true' => [true, 1],
            'string true' => ['true', 1],
            'string on' => ['on', 1],
            'string yes' => ['yes', 1],
            'string zero' => ['0', 0],
            'int zero' => [0, 0],
            'bool false' => [false, 0],
            'string false' => ['false', 0],
            'string off' => ['off', 0],
            'empty' => ['', 0],
        ];
    }

    #[DataProvider('checkboxProvider')]
    public function test_manually_approves_followers_boolean_variants(mixed $input, int $expected): void
    {
        $modx = self::env();
        $response = self::runProcessor($modx, ['manuallyApprovesFollowers' => $input]);

        self::assertTrue($response['success']);
        self::assertSame($expected, $modx->actors[0]->get('manuallyApprovesFollowers'));
        self::assertSame($expected === 1, $response['object']['manuallyApprovesFollowers']);
    }

    public function test_absent_manual_flag_keeps_the_stored_value(): void
    {
        $modx = self::env();
        $modx->actors[0]->set('manuallyApprovesFollowers', 1);

        $response = self::runProcessor($modx, ['fullname' => 'Alice Kept']);

        self::assertTrue($response['success']);
        self::assertSame(1, $modx->actors[0]->get('manuallyApprovesFollowers'));
    }

    public function test_requires_an_actor(): void
    {
        $modx = new ConditionModx(['site_url' => 'https://social.mysite.tld/']);
        $modx->user = Seeds::user(1, 'alice');

        $response = self::runProcessor($modx, ['fullname' => 'Nobody']);

        self::assertFalse($response['success']);
        self::assertSame('activitypub.account.err_no_actor', $response['message']);
        self::assertSame([], $modx->actors);
    }

    public function test_refuses_a_soft_deleted_actor(): void
    {
        $modx = self::env();
        $modx->actors[0]->set('deletedon', 1700000000);

        $response = self::runProcessor($modx, [
            'type' => 'Service',
            'fullname' => 'Changed',
        ]);

        self::assertFalse($response['success']);
        self::assertSame('activitypub.account.err_deleted', $response['message']);
        self::assertSame('Person', $modx->actors[0]->get('type'));
        self::assertSame('Alice Old', $modx->actors[0]->get('fullname'));
    }

    public function test_save_failure_returns_the_error(): void
    {
        $modx = self::env();
        $modx->actors[0]->saveFailsWhen = static fn (): bool => true;

        $response = self::runProcessor($modx, ['fullname' => 'Alice Fail']);

        self::assertFalse($response['success']);
        self::assertSame('activitypub.actor_err_save', $response['message']);
        self::assertSame(1, $modx->actors[0]->saved);
    }

    public function test_denies_a_caller_without_the_account_permission(): void
    {
        $modx = self::env();
        $modx->permissions[Permissions::ACCOUNT] = false;

        $response = self::runProcessor($modx, ['fullname' => 'Hacked']);

        self::assertFalse($response['success']);
        self::assertSame('permission_denied_processor', $response['message']);
        self::assertSame('Alice Old', $modx->actors[0]->get('fullname'));
    }

    public function test_denies_a_logged_out_caller(): void
    {
        $modx = self::env();
        $modx->user = null;

        $response = self::runProcessor($modx, ['fullname' => 'Hacked']);

        self::assertFalse($response['success']);
        self::assertSame('permission_denied_processor', $response['message']);
        self::assertSame('Alice Old', $modx->actors[0]->get('fullname'));
    }
}

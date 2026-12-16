<?php

namespace MatDave\ActivityPub\Tests\Unit\Processors;

use MatDave\ActivityPub\Processors\Actor\Rename as ActorRename;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Tests\Support\ConditionModx;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActor;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeUser;
use MatDave\ActivityPub\Tests\Support\Seeds;
use MatDave\ActivityPub\Utils\Permissions;
use PHPUnit\Framework\TestCase;

/**
 * The rename processor: the owner path (activitypub_account, own actor only),
 * the administrator path (activitypub_actor_edit, any actor), the ownership
 * denial, and the lexicon + JS wiring the manager pages need.
 */
final class ActorRenameProcessorTest extends TestCase
{
    private static function env(array $permissions = []): ConditionModx
    {
        $modx = new ConditionModx(['site_url' => Seeds::SITE_URL]);
        $svc = (new \ReflectionClass(Service::class))->newInstanceWithoutConstructor();
        $svc->modx = $modx;
        $modx->services->items['activitypub'] = $svc;
        $modx->permissions = $permissions;
        $modx->user = new FakeUser(['id' => 1, 'username' => 'alice']);
        return $modx;
    }

    private static function actor(ConditionModx $modx, array $data = []): FakeActor
    {
        $actor = new FakeActor($data + [
            'id' => 1,
            'user' => 1,
            'username' => 'alice',
            'fullname' => 'Alice',
            'type' => 'Person',
            'createdon' => 100,
        ]);
        $actor->modx = $modx;
        $modx->actors[] = $actor;
        return $actor;
    }

    private static function runProcessor(ConditionModx $modx, array $props): array
    {
        $modx->error->reset();
        $response = ActorRename::getInstance($modx, ActorRename::class, $props)->run()->response;
        return is_string($response) ? (json_decode($response, true) ?? []) : (array)$response;
    }

    public function test_the_owner_renames_the_own_actor_without_an_id(): void
    {
        $modx = self::env([Permissions::ACTOR_EDIT => false]);
        $actor = self::actor($modx);

        $response = self::runProcessor($modx, ['username' => 'alicia']);

        self::assertTrue($response['success']);
        self::assertSame('alicia', $response['object']['username']);
        self::assertSame('alice', $response['object']['alias']);
        self::assertSame('alicia', $actor->get('username'));
    }

    public function test_the_owner_renames_the_own_actor_by_id(): void
    {
        $modx = self::env([Permissions::ACTOR_EDIT => false]);
        $actor = self::actor($modx);

        $response = self::runProcessor($modx, ['id' => 1, 'username' => 'alicia']);

        self::assertTrue($response['success']);
        self::assertSame('alicia', $actor->get('username'));
    }

    public function test_an_account_caller_cannot_rename_a_foreign_actor(): void
    {
        $modx = self::env([Permissions::ACTOR_EDIT => false]);
        self::actor($modx);
        $foreign = self::actor($modx, ['id' => 2, 'user' => 2, 'username' => 'bob']);

        $response = self::runProcessor($modx, ['id' => 2, 'username' => 'bobby']);

        self::assertFalse($response['success']);
        self::assertSame('bob', $foreign->get('username'));
        self::assertSame([], $modx->actorAliases);
    }

    public function test_an_administrator_renames_any_actor(): void
    {
        $modx = self::env();
        self::actor($modx);
        $foreign = self::actor($modx, ['id' => 2, 'user' => 2, 'username' => 'bob']);

        $response = self::runProcessor($modx, ['id' => 2, 'username' => 'bobby']);

        self::assertTrue($response['success']);
        self::assertSame('bobby', $foreign->get('username'));
        self::assertSame('bob', $modx->actorAliases[0]->get('username'));
    }

    public function test_a_missing_actor_fails(): void
    {
        $modx = self::env();

        $response = self::runProcessor($modx, ['id' => 99, 'username' => 'alicia']);

        self::assertFalse($response['success']);
        self::assertSame([], $modx->actorAliases);
    }

    public function test_an_invalid_username_maps_to_its_lexicon_message(): void
    {
        $modx = self::env();
        $actor = self::actor($modx);

        $response = self::runProcessor($modx, ['username' => 'Not Valid']);

        self::assertFalse($response['success']);
        self::assertSame('activitypub.actor_rename_err_invalid_username', $response['message']);
        self::assertSame('alice', $actor->get('username'));
    }

    public function test_the_processor_requires_a_logged_in_user(): void
    {
        $modx = self::env();
        $modx->user = null;

        $response = self::runProcessor($modx, ['username' => 'alicia']);

        self::assertFalse($response['success']);
    }

    // --- manager wiring ---------------------------------------------------

    private static function repoRoot(): string
    {
        return dirname(__DIR__, 6);
    }

    /** @return array<string, string> the shipped English lexicon */
    private static function lexicon(): array
    {
        $file = self::repoRoot() . '/core/components/activitypub/lexicon/en/default.inc.php';
        return (static function () use ($file): array {
            require $file;
            return $_lang;
        })();
    }

    /** @return array<string, array{0: string}> */
    public static function renameLexiconProvider(): array
    {
        return array_map(fn (string $key) => [$key], [
            'activitypub.actor.rename',
            'activitypub.actor.rename_username',
            'activitypub.actor.rename_confirm',
            'activitypub.actor_rename_msg',
            'activitypub.actor_rename_err_nfs',
            'activitypub.actor_rename_err_service',
            'activitypub.actor_rename_err_invalid_username',
            'activitypub.actor_rename_err_unchanged',
            'activitypub.actor_rename_err_taken',
            'activitypub.actor_rename_err_not_ready',
            'activitypub.actor_rename_err_deleted',
            'activitypub.actor_rename_err_save_failed',
        ]);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('renameLexiconProvider')]
    public function test_the_rename_lexicon_key_exists(string $key): void
    {
        self::assertArrayHasKey($key, self::lexicon());
    }

    public function test_the_confirmation_states_the_consequences(): void
    {
        $confirm = self::lexicon()['activitypub.actor.rename_confirm'];

        self::assertStringContainsString('followers keep following', $confirm);
        self::assertStringContainsString('redirect', $confirm);
        self::assertStringContainsString('permanently reserved', $confirm);
    }

    public function test_both_pages_load_the_rename_window(): void
    {
        foreach (['Home.php', 'Account.php'] as $controller) {
            $source = file_get_contents(self::repoRoot() . '/core/components/activitypub/src/Controllers/' . $controller);
            self::assertStringContainsString('widgets/actor/rename.js', (string)$source, $controller);
        }
    }

    public function test_the_rename_window_calls_the_rename_processor(): void
    {
        $source = file_get_contents(self::repoRoot() . '/assets/components/activitypub/js/mgr/widgets/actor/rename.js');

        self::assertStringContainsString('MatDave\\\\ActivityPub\\\\Processors\\\\Actor\\\\Rename', (string)$source);
    }

    public function test_the_admin_grid_offers_the_rename_action(): void
    {
        $source = file_get_contents(self::repoRoot() . '/assets/components/activitypub/js/mgr/widgets/actor/grid.js');

        self::assertStringContainsString("text: _('activitypub.actor.rename')", (string)$source);
        self::assertStringContainsString('activitypub.renameActor', (string)$source);
    }
}

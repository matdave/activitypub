<?php

namespace MatDave\ActivityPub\Tests\Unit\Utils;

use MatDave\ActivityPub\Controllers\Account as AccountController;
use MatDave\ActivityPub\Controllers\Home;
use MatDave\ActivityPub\Processors\Activity;
use MatDave\ActivityPub\Processors\Actor;
use MatDave\ActivityPub\Processors\Follower;
use MatDave\ActivityPub\Processors\Inbound;
use MatDave\ActivityPub\Processors\Outbound;
use MatDave\ActivityPub\Utils\Permissions;
use PHPUnit\Framework\TestCase;

/**
 * The permission names are declared once: every constant is in all(), every
 * gate reads a constant instead of a literal, and every permission has a
 * gate. The install script reads the same class, so the list it declares and
 * the list the processors enforce cannot drift.
 */
final class PermissionsTest extends TestCase
{
    /** The shipped gate per class: the literal the processor or controller checks. */
    private static function gates(): array
    {
        return [
            Home::class => 'ADMIN',
            AccountController::class => 'ACCOUNT',
            Actor\Create::class => 'ACTOR_CREATE',
            Actor\UpdateFromGrid::class => 'ACTOR_EDIT',
            Actor\Remove::class => 'ACTOR_DELETE',
            Actor\RemoveMultiple::class => 'ACTOR_DELETE',
            Follower\GetList::class => 'VIEW_FOLLOWERS',
            Follower\UpdateFromGrid::class => 'AUTHORIZE_FOLLOWERS',
            Follower\Remove::class => 'REMOVE_FOLLOWERS',
            Follower\RemoveMultiple::class => 'REMOVE_FOLLOWERS',
            Inbound\GetList::class => 'VIEW_INBOUND',
            Inbound\GetPayload::class => 'VIEW_INBOUND',
            Inbound\Remove::class => 'MODERATE_INBOUND',
            Inbound\RemoveMultiple::class => 'MODERATE_INBOUND',
            Activity\GetList::class => 'VIEW_ACTIVITY',
            Activity\GetPayload::class => 'VIEW_ACTIVITY',
            Activity\Remove::class => 'VIEW_ACTIVITY',
            Activity\RemoveMultiple::class => 'VIEW_ACTIVITY',
            Activity\Review::class => 'MODERATE_OUTBOUND',
            Outbound\GetList::class => 'VIEW_OUTBOUND',
            Outbound\GetPayload::class => 'VIEW_OUTBOUND',
            Outbound\Like::class => 'PUBLISH',
            Outbound\Announce::class => 'PUBLISH',
            Outbound\Undo::class => 'PUBLISH',
            Outbound\Remove::class => 'PUBLISH',
            Outbound\RemoveMultiple::class => 'PUBLISH',
        ];
    }

    private static function sourceOf(string $class, string $method): string
    {
        $reflection = new \ReflectionMethod($class, $method);
        $file = $reflection->getFileName();
        self::assertIsString($file);

        return (string)file_get_contents($file);
    }

    public function test_all_lists_every_permission_constant_in_order(): void
    {
        $constants = self::permissionConstants();

        self::assertSame(array_values($constants), Permissions::all());
        self::assertSame(count($constants), count(array_unique(Permissions::all())));
    }

    public function test_every_permission_constant_has_a_plain_text_description(): void
    {
        $constants = self::permissionConstants();
        $descriptions = Permissions::descriptions();

        self::assertSame(array_values($constants), array_keys($descriptions));
        foreach ($descriptions as $name => $description) {
            self::assertNotSame('', trim($description), $name);
            self::assertStringNotContainsString('activitypub.', $description, $name);
        }
    }

    /** @return array<string, string> every constant except the group-name one */
    private static function permissionConstants(): array
    {
        return array_filter(
            (new \ReflectionClass(Permissions::class))->getConstants(),
            static fn (string $name): bool => $name !== 'USER_GROUP',
            ARRAY_FILTER_USE_KEY
        );
    }

    public function test_every_gate_uses_the_shared_constant(): void
    {
        foreach (self::gates() as $class => $constant) {
            $source = self::sourceOf($class, 'checkPermissions');
            self::assertStringContainsString(
                'Permissions::' . $constant,
                $source,
                $class . ' does not gate on Permissions::' . $constant
            );
            self::assertStringNotContainsString(
                "'activitypub_",
                $source,
                $class . ' carries a permission literal instead of a constant'
            );
        }
    }

    public function test_every_permission_has_a_gate(): void
    {
        $used = array_values(self::gates());
        $installScript = (string)file_get_contents(dirname(__DIR__, 6) . '/_build/scripts/permissions.gpm.php');

        foreach (Permissions::all() as $name) {
            $constant = array_search($name, (new \ReflectionClass(Permissions::class))->getConstants(), true);
            self::assertIsString($constant, $name . ' has no constant');

            if ($constant === 'ACCOUNT') {
                // the self-service page controller and its processors gate on
                // the same constant; the installer also provisions it
                self::assertStringContainsString('Permissions::ACCOUNT', $installScript);
                continue;
            }

            self::assertContains($constant, $used, $name . ' has no processor or controller gate');
        }
    }

    public function test_inherited_gates_stay_inherited(): void
    {
        $expected = [
            Actor\RemoveMultiple::class => Actor\Remove::class,
            Follower\RemoveMultiple::class => Follower\Remove::class,
            Inbound\RemoveMultiple::class => Inbound\Remove::class,
            Activity\RemoveMultiple::class => Activity\Remove::class,
            Outbound\RemoveMultiple::class => Outbound\Remove::class,
            Outbound\Announce::class => Outbound\Like::class,
        ];

        foreach ($expected as $class => $parent) {
            $method = new \ReflectionMethod($class, 'checkPermissions');
            self::assertSame($parent, $method->getDeclaringClass()->getName(), $class . ' overrides its inherited gate');
        }
    }
}

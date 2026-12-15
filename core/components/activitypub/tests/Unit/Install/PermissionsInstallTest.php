<?php

namespace MatDave\ActivityPub\Tests\Unit\Install;

use MatDave\ActivityPub\Tests\Support\Fakes\FakeActor;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeInstallRow;
use MatDave\ActivityPub\Tests\Support\InstallModx;
use MatDave\ActivityPub\Utils\Permissions;
use MODX\Revolution\modAccessPolicy;
use MODX\Revolution\modAccessPolicyTemplate;
use MODX\Revolution\modUserGroup;
use MODX\Revolution\modX;
use PHPUnit\Framework\TestCase;
use xPDO\Transport\xPDOTransport;

/**
 * The permission installer: the declared permissions, the Administrator
 * grant, the ActivityPub User group/policy/context access, the membership
 * sync of existing actors, idempotency on a second run, the upgrade sync,
 * and the deliberate no-op on uninstall.
 */
final class PermissionsInstallTest extends TestCase
{
    private static function script(): callable
    {
        return require dirname(__DIR__, 6) . '/_build/scripts/permissions.gpm.php';
    }

    /** A MODX with the core AdministratorTemplate and Administrator policy. */
    private static function env(array $adminData = [], array $actorUsers = []): InstallModx
    {
        $modx = new InstallModx();

        $template = new FakeInstallRow(['name' => 'AdministratorTemplate']);
        $template->storeName = 'policyTemplates';
        $template->modx = $modx;
        $template->save();

        $policy = new FakeInstallRow([
            'name' => 'Administrator',
            'template' => (int)$template->get('id'),
            'data' => $adminData,
        ]);
        $policy->storeName = 'accessPolicies';
        $policy->modx = $modx;
        $policy->save();

        foreach ($actorUsers as $user) {
            $actor = new FakeActor(['user' => $user]);
            $actor->modx = $modx;
            $actor->save();
        }

        return $modx;
    }

    private static function install(InstallModx $modx, int $action = xPDOTransport::ACTION_INSTALL): void
    {
        $script = self::script();
        self::assertTrue($script($modx, $action));
    }

    private static function policy(InstallModx $modx, string $name): FakeInstallRow
    {
        $policy = $modx->getObject(modAccessPolicy::class, ['name' => $name]);
        self::assertInstanceOf(FakeInstallRow::class, $policy);

        return $policy;
    }

    private static function describedNames(InstallModx $modx): array
    {
        return array_map(static fn ($row): string => (string)$row->get('name'), $modx->accessPermissions);
    }

    public function test_fresh_install_declares_every_permission_once(): void
    {
        $modx = self::env();
        self::install($modx);

        self::assertSame(Permissions::all(), self::describedNames($modx));
        self::assertSame(count(Permissions::all()), count($modx->accessPermissions));
    }

    public function test_every_declared_permission_is_on_the_administrator_template(): void
    {
        $modx = self::env();
        self::install($modx);

        $template = $modx->getObject(modAccessPolicyTemplate::class, ['name' => 'AdministratorTemplate']);
        foreach ($modx->accessPermissions as $permission) {
            self::assertSame((int)$template->get('id'), (int)$permission->get('template'));
            self::assertTrue((bool)$permission->get('value'));
            self::assertNotSame('', (string)$permission->get('description'));
        }
    }

    public function test_the_administrator_policy_gains_every_permission(): void
    {
        $modx = self::env(['frames' => true]);
        self::install($modx);

        $data = self::policy($modx, 'Administrator')->get('data');
        self::assertTrue($data['frames']);
        foreach (Permissions::all() as $name) {
            self::assertArrayHasKey($name, $data);
            self::assertTrue($data[$name]);
        }
    }

    public function test_the_user_policy_carries_the_container_frames_and_the_account_permission(): void
    {
        $modx = self::env();
        self::install($modx);

        $policy = self::policy($modx, 'ActivityPub User');
        self::assertEquals([
            'frames' => true,
            'components' => true,
            Permissions::ACCOUNT => true,
        ], $policy->get('data'));
        self::assertSame(3, count($policy->get('data')));
        self::assertSame('permissions', $policy->get('lexicon'));

        $template = $modx->getObject(modAccessPolicyTemplate::class, ['name' => 'AdministratorTemplate']);
        self::assertSame((int)$template->get('id'), (int)$policy->get('template'));
    }

    public function test_the_user_group_is_created_once(): void
    {
        $modx = self::env();
        self::install($modx);
        self::install($modx);

        self::assertSame(1, count($modx->userGroups));
        self::assertSame('ActivityPub User', $modx->userGroups[0]->get('name'));
    }

    public function test_the_manager_context_access_points_at_the_group_and_policy(): void
    {
        $modx = self::env();
        self::install($modx);

        self::assertSame(1, count($modx->contextAccess));
        $access = $modx->contextAccess[0];
        $group = $modx->userGroups[0];
        $policy = self::policy($modx, 'ActivityPub User');

        self::assertSame('mgr', $access->get('target'));
        self::assertSame(modUserGroup::class, $access->get('principal_class'));
        self::assertSame((int)$group->get('id'), (int)$access->get('principal'));
        self::assertSame((int)$policy->get('id'), (int)$access->get('policy'));
        self::assertSame(9999, (int)$access->get('authority'));
    }

    public function test_the_membership_sync_registers_the_model_package(): void
    {
        $modx = self::env([], [3]);
        self::install($modx);

        self::assertNotEmpty($modx->packagesAdded);
        self::assertSame('MatDave\ActivityPub\Model', $modx->packagesAdded[0][0]);
        self::assertStringEndsWith('/src/', $modx->packagesAdded[0][1]);
    }

    public function test_existing_actor_owners_are_synced_into_the_group(): void
    {        $modx = self::env([], [3, 0, 7, 3]);
        self::install($modx);

        self::assertSame(2, count($modx->groupMembers));
        self::assertSame([3, 7], array_map(
            static fn ($row): int => (int)$row->get('member'),
            $modx->groupMembers
        ));
        foreach ($modx->groupMembers as $member) {
            self::assertSame(1, (int)$member->get('role'));
            self::assertSame((int)$modx->userGroups[0]->get('id'), (int)$member->get('user_group'));
        }
    }

    public function test_a_fresh_install_flushes_the_permission_cache_once(): void
    {
        $modx = self::env();
        self::install($modx);

        self::assertSame(1, $modx->cacheManager->permissionFlushes);
    }

    public function test_a_reinstall_creates_no_duplicate_permissions(): void
    {
        $modx = self::env();
        self::install($modx);
        $before = count($modx->accessPermissions);

        self::install($modx);

        self::assertSame($before, count($modx->accessPermissions));
        self::assertSame(Permissions::all(), self::describedNames($modx));
    }

    public function test_a_reinstall_does_not_save_unchanged_policies(): void
    {
        $modx = self::env();
        self::install($modx);
        $administrator = self::policy($modx, 'Administrator');
        $userPolicy = self::policy($modx, 'ActivityPub User');
        $adminSaves = $administrator->saved;
        $userSaves = $userPolicy->saved;

        self::install($modx);

        self::assertSame($adminSaves, $administrator->saved);
        self::assertSame($userSaves, $userPolicy->saved);
    }

    public function test_a_reinstall_does_not_duplicate_group_policy_access_or_membership(): void
    {
        $modx = self::env([], [3]);
        self::install($modx);
        $policySaves = self::policy($modx, 'ActivityPub User')->saved;
        $groupSaves = $modx->userGroups[0]->saved;

        self::install($modx);

        self::assertSame(1, count($modx->userGroups));
        self::assertSame(1, count($modx->groupMembers));
        self::assertSame(2, count($modx->accessPolicies));
        self::assertSame(1, count($modx->contextAccess));
        self::assertSame($policySaves, self::policy($modx, 'ActivityPub User')->saved);
        self::assertSame($groupSaves, $modx->userGroups[0]->saved);
    }

    public function test_a_reinstall_with_nothing_to_change_does_not_flush(): void
    {
        $modx = self::env();
        self::install($modx);

        self::install($modx);

        self::assertSame(1, $modx->cacheManager->permissionFlushes);
    }

    public function test_an_upgrade_syncs_actors_created_after_the_first_install(): void
    {
        $modx = self::env([], [3]);
        self::install($modx);

        $actor = new FakeActor(['user' => 8]);
        $actor->modx = $modx;
        $actor->save();

        self::install($modx, xPDOTransport::ACTION_UPGRADE);

        self::assertSame([3, 8], array_map(
            static fn ($row): int => (int)$row->get('member'),
            $modx->groupMembers
        ));
    }

    public function test_uninstall_does_nothing(): void
    {
        $modx = self::env(['frames' => true], [3]);
        self::install($modx, xPDOTransport::ACTION_UNINSTALL);

        self::assertSame([], $modx->accessPermissions);
        self::assertSame([], $modx->userGroups);
        self::assertSame([], $modx->groupMembers);
        self::assertSame([], $modx->contextAccess);
        self::assertSame(1, count($modx->accessPolicies));
        self::assertSame(['frames' => true], self::policy($modx, 'Administrator')->get('data'));
        self::assertSame(0, $modx->cacheManager->permissionFlushes);
    }

    public function test_uninstall_after_install_leaves_the_acls_in_place(): void
    {
        $modx = self::env([], [3]);
        self::install($modx);
        $permissions = count($modx->accessPermissions);
        $members = count($modx->groupMembers);

        self::install($modx, xPDOTransport::ACTION_UNINSTALL);

        self::assertSame($permissions, count($modx->accessPermissions));
        self::assertSame($members, count($modx->groupMembers));
        self::assertSame(2, count($modx->accessPolicies));
        self::assertSame(1, $modx->cacheManager->permissionFlushes);
    }

    public function test_a_missing_administrator_template_is_logged_and_never_throws(): void
    {
        $modx = new InstallModx();
        $script = self::script();

        self::assertTrue($script($modx, xPDOTransport::ACTION_INSTALL));
        self::assertSame(0, count($modx->accessPermissions));
        self::assertGreaterThan(0, $modx->logCount(modX::LOG_LEVEL_ERROR));
    }
}

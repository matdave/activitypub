<?php

/**
 * Declares the extra's permissions on install and upgrade, grants them to the
 * Administrator policy, and provisions the "ActivityPub User" group and
 * policy used by the self-service account page.
 *
 * The rows are created idempotently: modAccessPermission has no unique
 * constraint on (template, name), so every insert is guarded by a getObject
 * first; an unchanged policy is never saved, and the membership sync skips
 * users that are already members. Existing installs get the whole sync on
 * their next package upgrade, including the memberships of actors that were
 * created before this version.
 *
 * Uninstall leaves the ACLs in place on purpose: an administrator may have
 * customised the group's membership, and the rows are inert once the extra is
 * gone.
 *
 * No `use` statements: GPM's packing strips them with a dollar-anchored regex
 * PCRE does not match before a `\r`, so a CRLF script would keep them inside
 * the packed wrapper and fatal the install — the classes are qualified
 * instead.
 */

return new class() {
    private const TEMPLATE = 'AdministratorTemplate';
    private const ADMIN_POLICY = 'Administrator';
    private const USER_POLICY = 'ActivityPub User';
    private const GROUP_CONTEXT = 'mgr';
    private const GROUP_AUTHORITY = 9999;
    private const MEMBER_ROLE = 1;

    protected \MODX\Revolution\modX $modx;

    /** @var string[] every declared permission name */
    protected array $names = [];

    protected bool $changed = false;

    public function __invoke(\MODX\Revolution\modX $modx, int $action, array $options = [], array $object = [])
    {
        $this->modx = $modx;

        if ($action === (int)\xPDO\Transport\xPDOTransport::ACTION_UNINSTALL) {
            return true;
        }

        try {
            $this->provision();
        } catch (\Throwable $e) {
            $modx->log(
                \MODX\Revolution\modX::LOG_LEVEL_ERROR,
                'ActivityPub permissions: unexpected failure: ' . $e->getMessage()
            );
        }

        return true;
    }

    private function provision(): void
    {
        $this->names = $this->permissionNames();
        if ($this->names === []) {
            $this->modx->log(
                \MODX\Revolution\modX::LOG_LEVEL_ERROR,
                'ActivityPub permissions: the shared permission list is unavailable, no permission was declared.'
            );
            return;
        }

        $this->run('access permissions', function () {
            $this->ensurePermissions($this->templateId());
        });

        $this->run('Administrator policy', function () {
            $this->grantAdministrator();
        });

        $this->run('ActivityPub User group, policy and context access', function () {
            $templateId = $this->templateId();
            $policy = $this->ensureUserPolicy($templateId);
            $group = $this->ensureUserGroup();
            $this->ensureContextAccess($group, $policy);
        });

        $this->run('ActivityPub User membership sync', function () {
            $this->loadActorPackage();
            $group = $this->modx->getObject(\MODX\Revolution\modUserGroup::class, ['name' => \MatDave\ActivityPub\Utils\Permissions::USER_GROUP]);
            if (!$group) {
                throw new \RuntimeException('the ActivityPub User group was not found after provisioning');
            }
            $this->syncMembership($group);
        });

        if ($this->changed) {
            $this->run('permission cache flush', function () {
                $this->modx->cacheManager->flushPermissions();
            });
        }
    }

    /**
     * Runs one provisioning step, logging a failure and continuing with the
     * next step: a broken ACL record must never abort the package install.
     */
    private function run(string $step, callable $callback): void
    {
        try {
            $callback();
        } catch (\Throwable $e) {
            $this->modx->log(
                \MODX\Revolution\modX::LOG_LEVEL_ERROR,
                'ActivityPub permissions: ' . $step . ' failed: ' . $e->getMessage()
            );
        }
    }

    /** @return string[] */
    private function permissionNames(): array
    {
        $class = \MatDave\ActivityPub\Utils\Permissions::class;
        if (!class_exists($class)) {
            $corePath = $this->corePath();
            $autoload = $corePath === '' ? '' : $corePath . 'vendor/autoload.php';
            if ($autoload !== '' && is_file($autoload)) {
                require_once $autoload;
            }
        }

        return class_exists($class) ? \MatDave\ActivityPub\Utils\Permissions::all() : [];
    }

    /** The component's core path, with the trailing slash, or '' when unknown. */
    private function corePath(): string
    {
        $core = (string)$this->modx->getOption(
            'activitypub.core_path',
            null,
            $this->modx->getOption('core_path', null, '') . 'components/activitypub/'
        );

        return $core === '' ? '' : $core;
    }

    private function templateId(): int
    {
        $template = $this->modx->getObject(
            \MODX\Revolution\modAccessPolicyTemplate::class,
            ['name' => self::TEMPLATE]
        );
        if (!$template) {
            throw new \RuntimeException('the ' . self::TEMPLATE . ' policy template was not found');
        }

        return (int)$template->get('id');
    }

    private function ensurePermissions(int $templateId): void
    {
        $descriptions = \MatDave\ActivityPub\Utils\Permissions::descriptions();
        foreach ($this->names as $name) {
            $permission = $this->modx->getObject(
                \MODX\Revolution\modAccessPermission::class,
                ['template' => $templateId, 'name' => $name]
            );
            if ($permission) {
                continue;
            }

            $permission = $this->modx->newObject(\MODX\Revolution\modAccessPermission::class);
            if (!$permission) {
                throw new \RuntimeException('unable to create the ' . $name . ' permission');
            }
            $permission->set('template', $templateId);
            $permission->set('name', $name);
            $permission->set('description', $descriptions[$name] ?? $name);
            $permission->set('value', true);
            if (!$permission->save()) {
                throw new \RuntimeException('unable to save the ' . $name . ' permission');
            }
            $this->changed = true;
        }
    }

    private function grantAdministrator(): void
    {
        $policy = $this->modx->getObject(
            \MODX\Revolution\modAccessPolicy::class,
            ['name' => self::ADMIN_POLICY]
        );
        if (!$policy) {
            throw new \RuntimeException('the ' . self::ADMIN_POLICY . ' access policy was not found');
        }

        $data = $this->policyData($policy);
        $modified = false;
        foreach ($this->names as $name) {
            if (empty($data[$name])) {
                $data[$name] = true;
                $modified = true;
            }
        }
        if (!$modified) {
            return;
        }

        $policy->set('data', $data);
        if (!$policy->save()) {
            throw new \RuntimeException('unable to save the ' . self::ADMIN_POLICY . ' access policy');
        }
        $this->changed = true;
    }

    private function ensureUserPolicy(int $templateId)
    {
        $wanted = [
            // the manager shell needs frames; the account menu lives under the
            // core Extras container, which is gated by the components permission
            'frames' => true,
            'components' => true,
            \MatDave\ActivityPub\Utils\Permissions::ACCOUNT => true,
        ];

        $policy = $this->modx->getObject(
            \MODX\Revolution\modAccessPolicy::class,
            ['name' => self::USER_POLICY]
        );
        if (!$policy) {
            $policy = $this->modx->newObject(\MODX\Revolution\modAccessPolicy::class);
            if (!$policy) {
                throw new \RuntimeException('unable to create the ' . self::USER_POLICY . ' access policy');
            }
            $policy->set('name', self::USER_POLICY);
            $policy->set('description', 'Self-service access to the owner\'s ActivityPub actors');
            $policy->set('parent', 0);
            $policy->set('template', $templateId);
            $policy->set('class', '');
            $policy->set('data', $wanted);
            $policy->set('lexicon', 'permissions');
            if (!$policy->save()) {
                throw new \RuntimeException('unable to save the ' . self::USER_POLICY . ' access policy');
            }
            $this->changed = true;

            return $policy;
        }

        $data = $this->policyData($policy);
        $modified = false;
        foreach ($wanted as $name => $value) {
            if (empty($data[$name])) {
                $data[$name] = $value;
                $modified = true;
            }
        }
        if ((int)$policy->get('template') !== $templateId) {
            $policy->set('template', $templateId);
            $modified = true;
        }
        if (!$modified) {
            return $policy;
        }

        $policy->set('data', $data);
        if (!$policy->save()) {
            throw new \RuntimeException('unable to save the ' . self::USER_POLICY . ' access policy');
        }
        $this->changed = true;

        return $policy;
    }

    private function ensureUserGroup()
    {
        $group = $this->modx->getObject(
            \MODX\Revolution\modUserGroup::class,
            ['name' => \MatDave\ActivityPub\Utils\Permissions::USER_GROUP]
        );
        if ($group) {
            return $group;
        }

        $group = $this->modx->newObject(\MODX\Revolution\modUserGroup::class);
        if (!$group) {
            throw new \RuntimeException('unable to create the ' . \MatDave\ActivityPub\Utils\Permissions::USER_GROUP . ' user group');
        }
        $group->set('name', \MatDave\ActivityPub\Utils\Permissions::USER_GROUP);
        $group->set('description', 'Owners of ActivityPub actors, with self-service account access');
        $group->set('parent', 0);
        $group->set('rank', 0);
        $group->set('dashboard', 1);
        if (!$group->save()) {
            throw new \RuntimeException('unable to save the ' . \MatDave\ActivityPub\Utils\Permissions::USER_GROUP . ' user group');
        }
        $this->changed = true;

        return $group;
    }

    private function ensureContextAccess($group, $policy): void
    {
        $access = $this->modx->getObject(\MODX\Revolution\modAccessContext::class, [
            'target' => self::GROUP_CONTEXT,
            'principal_class' => \MODX\Revolution\modUserGroup::class,
            'principal' => (int)$group->get('id'),
            'policy' => (int)$policy->get('id'),
        ]);
        if ($access) {
            return;
        }

        $access = $this->modx->newObject(\MODX\Revolution\modAccessContext::class);
        if (!$access) {
            throw new \RuntimeException('unable to create the manager context access');
        }
        $access->set('target', self::GROUP_CONTEXT);
        $access->set('principal_class', \MODX\Revolution\modUserGroup::class);
        $access->set('principal', (int)$group->get('id'));
        $access->set('authority', self::GROUP_AUTHORITY);
        $access->set('policy', (int)$policy->get('id'));
        if (!$access->save()) {
            throw new \RuntimeException('unable to save the manager context access');
        }
        $this->changed = true;
    }

    /**
     * Registers the component's model package: scriptsAfter runs before the
     * namespace bootstrap, so xPDO does not know the Actor class yet.
     */
    private function loadActorPackage(): void
    {
        $corePath = $this->corePath();
        if ($corePath === '' || !is_dir($corePath . 'src')) {
            throw new \RuntimeException('the component path is unavailable');
        }
        $this->modx->addPackage(
            'MatDave\\ActivityPub\\Model',
            $corePath . 'src/',
            null,
            'MatDave\\ActivityPub\\'
        );
    }

    private function syncMembership($group): void
    {
        $groupId = (int)$group->get('id');
        foreach ($this->modx->getIterator(\MatDave\ActivityPub\Model\Actor::class, []) as $actor) {
            $userId = (int)$actor->get('user');
            if ($userId <= 0) {
                continue;
            }

            $member = $this->modx->getObject(\MODX\Revolution\modUserGroupMember::class, [
                'user_group' => $groupId,
                'member' => $userId,
            ]);
            if ($member) {
                continue;
            }

            $member = $this->modx->newObject(\MODX\Revolution\modUserGroupMember::class);
            if (!$member) {
                throw new \RuntimeException('unable to add user ' . $userId . ' to the ActivityPub User group');
            }
            $member->set('user_group', $groupId);
            $member->set('member', $userId);
            $member->set('role', self::MEMBER_ROLE);
            $member->set('rank', 0);
            if (!$member->save()) {
                throw new \RuntimeException('unable to save the membership of user ' . $userId);
            }
            $this->changed = true;
        }
    }

    /** @return array<string, mixed> */
    private function policyData($policy): array
    {
        $data = $policy->get('data');
        if (is_string($data)) {
            $data = json_decode($data, true);
        }

        return is_array($data) ? $data : [];
    }
};

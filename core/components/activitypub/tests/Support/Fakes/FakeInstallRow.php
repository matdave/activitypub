<?php

namespace MatDave\ActivityPub\Tests\Support\Fakes;

use xPDO\Om\xPDOSimpleObject;

/**
 * The in-memory row of the ACL models the installer provisions. The store is
 * chosen by InstallModx::newObject(), so one row class covers the access
 * permissions, policies, policy templates, user groups, memberships and
 * context ACLs.
 */
class FakeInstallRow extends xPDOSimpleObject
{
    use ArrayRow;

    public string $storeName = '';

    protected function defaults(): array
    {
        return [];
    }

    protected function &store(): array
    {
        return $this->modx->{$this->storeName};
    }

    protected function idBase(): int
    {
        return match ($this->storeName) {
            'policyTemplates' => 100,
            'accessPolicies' => 2000,
            'accessPermissions' => 1000,
            'userGroups' => 3000,
            'groupMembers' => 4000,
            'contextAccess' => 5000,
            'systemSettings' => 6000,
            default => 9000,
        };
    }
}

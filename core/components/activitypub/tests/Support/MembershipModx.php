<?php

namespace MatDave\ActivityPub\Tests\Support;

use MatDave\ActivityPub\Tests\Support\Fakes\FakeCacheManager;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeInstallRow;
use MODX\Revolution\modUserGroup;
use MODX\Revolution\modUserGroupMember;

/**
 * A ConditionModx with the two ACL stores the runtime membership helper
 * touches, mirroring InstallModx's ACL fakes so the install sync and the
 * actor lifecycle can be asserted against the same row shape.
 */
class MembershipModx extends ConditionModx
{
    public array $userGroups = [];
    public array $groupMembers = [];

    public function __construct(array $config = [])
    {
        parent::__construct($config);
        $this->cacheManager = new FakeCacheManager();
    }

    public function rowsFor(string $className): array
    {
        $store = self::storeNameFor($className);

        return $store === null ? parent::rowsFor($className) : $this->{$store};
    }

    public function newObject($className, $fields = [])
    {
        $store = self::storeNameFor((string)$className);
        if ($store === null) {
            return parent::newObject($className, $fields);
        }

        $row = new FakeInstallRow((array)$fields);
        $row->storeName = $store;
        $row->modx = $this;

        return $row;
    }

    public function addGroup(string $name): FakeInstallRow
    {
        $group = new FakeInstallRow(['name' => $name]);
        $group->storeName = 'userGroups';
        $group->modx = $this;
        $group->save();

        return $group;
    }

    public function addMember(int $groupId, int $userId, int $role = 1): FakeInstallRow
    {
        $member = new FakeInstallRow(['user_group' => $groupId, 'member' => $userId, 'role' => $role]);
        $member->storeName = 'groupMembers';
        $member->modx = $this;
        $member->save();

        return $member;
    }

    private static function storeNameFor(string $className): ?string
    {
        return match (true) {
            is_a($className, modUserGroup::class, true) => 'userGroups',
            is_a($className, modUserGroupMember::class, true) => 'groupMembers',
            default => null,
        };
    }
}

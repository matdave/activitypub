<?php

namespace MatDave\ActivityPub\Tests\Support;

use MatDave\ActivityPub\Tests\Support\Fakes\FakeCacheManager;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeInstallRow;
use MODX\Revolution\modAccessContext;
use MODX\Revolution\modAccessPermission;
use MODX\Revolution\modAccessPolicy;
use MODX\Revolution\modAccessPolicyTemplate;
use MODX\Revolution\modSystemSetting;
use MODX\Revolution\modUserGroup;
use MODX\Revolution\modUserGroupMember;

/**
 * The FakeModx of the installer tests: the base fakes plus the MODX ACL
 * stores the install script provisions. Row ids are assigned per store so the
 * assertions can tell the group, the policy and the ACL apart.
 */
class InstallModx extends FakeModx
{
    public array $accessPermissions = [];
    public array $accessPolicies = [];
    public array $policyTemplates = [];
    public array $userGroups = [];
    public array $groupMembers = [];
    public array $contextAccess = [];
    public array $systemSettings = [];

    /** every addPackage() call as [package, path] */
    public array $packagesAdded = [];

    public function __construct(array $config = [])
    {
        parent::__construct($config + ['core_path' => dirname(__DIR__, 4) . '/']);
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

    /** The installer registers the model package before iterating ap_actor. */
    public function addPackage($pkg = '', $path = '', $prefix = null, $namespacePrefix = null)
    {
        $this->packagesAdded[] = [$pkg, $path];

        return true;
    }

    private static function storeNameFor(string $className): ?string
    {
        return match (true) {
            is_a($className, modAccessPermission::class, true) => 'accessPermissions',
            is_a($className, modAccessPolicy::class, true) => 'accessPolicies',
            is_a($className, modAccessPolicyTemplate::class, true) => 'policyTemplates',
            is_a($className, modUserGroup::class, true) => 'userGroups',
            is_a($className, modUserGroupMember::class, true) => 'groupMembers',
            is_a($className, modAccessContext::class, true) => 'contextAccess',
            is_a($className, modSystemSetting::class, true) => 'systemSettings',
            default => null,
        };
    }
}

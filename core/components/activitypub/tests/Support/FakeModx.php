<?php

namespace MatDave\ActivityPub\Tests\Support;

use MatDave\ActivityPub\Model\Activity;
use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Model\ActorAlias;
use MatDave\ActivityPub\Model\Credential;
use MatDave\ActivityPub\Model\Crosspost;
use MatDave\ActivityPub\Model\Delivery;
use MatDave\ActivityPub\Model\Follower;
use MatDave\ActivityPub\Model\Inbound;
use MatDave\ActivityPub\Model\Mute;
use MatDave\ActivityPub\Model\Notification;
use MatDave\ActivityPub\Model\Outbound;
use MatDave\ActivityPub\Model\ResourceData;
use MatDave\ActivityPub\Model\Status;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActivity;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActor;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeActorAlias;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeCountQuery;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeCredential;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeCrosspost;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeDelivery;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeFollower;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeInbound;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeMute;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeLexicon;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeManagerLog;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeNotification;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeOutbound;
use MatDave\ActivityPub\Tests\Support\Fakes\FakePdo;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeResourceData;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeServices;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeStatus;
use MatDave\ActivityPub\Tests\Support\Fakes\FakeUserSetting;
use MODX\Revolution\Error\modError;
use MODX\Revolution\modManagerLog;
use MODX\Revolution\modResource;
use MODX\Revolution\modUser;
use MODX\Revolution\modUserSetting;
use MODX\Revolution\modX;

/**
 * The shared modX double of the PHPUnit suite: the model rows live in
 * public arrays, the object/criteria dispatch is defined once here, and the
 * divergences between the harness families are parameters, not forks.
 *
 * Parameters:
 * - $config            the option map getOption() answers from (the site_url,
 *                      the activitypub.* settings);
 * - $existingTables    the table names FakePdo reports existing — flip to []
 *                      to replay the pre-install window;
 * - $decorateRow       a hook to decorate every newObject()-created row (the
 *                      save-failure seam);
 * - $fakeFactories     class-name factories for model classes the base map
 *                      does not cover (a later wave's modUserProfile etc.);
 *                      entries are callables(array $fields): object, matched
 *                      by exact name first, then by is_a().
 *
 * Semantics fixed in one place:
 * - getObject/getIterator match rows by loose (==) field comparison over the
 *   criteria map, scalar criteria match the primary key, null matches nothing;
 * - the username columns of Actor/ActorAlias compare case-insensitively, the
 *   way their MySQL *_ci collation does (a per-class column set, so every
 *   other string comparison keeps its exact semantics);
 * - the user store holds plain row arrays: countable, but never returned from
 *   getObject/getIterator (the harnesses only count users);
 * - getTableName() quotes through the backtick shape the real xPDO driver
 *   produces, so Service::tableExists() probes the same SQL.
 */
class FakeModx extends modX
{
    /** model class => row store property */
    protected const STORES = [
        Actor::class => 'actors',
        ActorAlias::class => 'actorAliases',
        Activity::class => 'activities',
        Credential::class => 'credentials',
        Crosspost::class => 'crossposts',
        Delivery::class => 'deliveries',
        Follower::class => 'followers',
        Inbound::class => 'inbounds',
        Mute::class => 'mutes',
        Notification::class => 'notifications',
        Outbound::class => 'outbounds',
        ResourceData::class => 'resourceData',
        Status::class => 'statuses',
        modManagerLog::class => 'managerLogs',
        modUserSetting::class => 'userSettings',
    ];

    /** model class => xPDO table name (as getTableName reports it) */
    protected const TABLES = [
        Actor::class => 'ap_actor',
        ActorAlias::class => 'ap_actor_alias',
        Activity::class => 'ap_activity',
        Credential::class => 'ap_credential',
        Crosspost::class => 'ap_crosspost',
        Delivery::class => 'ap_delivery',
        Follower::class => 'ap_follower',
        Inbound::class => 'ap_inbound',
        Mute::class => 'ap_mute',
        Notification::class => 'ap_notification',
        Outbound::class => 'ap_outbound',
        ResourceData::class => 'ap_resource',
        Status::class => 'ap_status',
    ];

    /**
     * model class => columns whose MySQL collation is case-insensitive. Only
     * these fold; every other string comparison keeps its exact semantics.
     * MySQL compares the actor username columns under the database's *_ci
     * collation, so the fakes fold them too instead of forcing production
     * code to compensate.
     */
    protected const CASE_INSENSITIVE = [
        Actor::class => ['username'],
        ActorAlias::class => ['username'],
    ];

    public array $actors = [];
    public array $actorAliases = [];
    public array $activities = [];
    public array $credentials = [];
    public array $crossposts = [];
    public array $deliveries = [];
    public array $followers = [];
    public array $inbounds = [];
    public array $mutes = [];
    public array $notifications = [];
    public array $outbounds = [];
    public array $resourceData = [];
    public array $statuses = [];
    /** per-user setting rows (the self-service notification preferences) */
    public array $userSettings = [];
    /** plain user rows (arrays); countable, never fetchable */
    public array $users = [];
    public array $resources = [];
    /** @var array<array{int,string}> every log call as [level, message] */
    public array $logs = [];

    /**
     * Every getObject()/getIterator() call as [method, class], in order. The
     * lookup-budget tests read it: a username miss must cost point lookups,
     * never a full-table scan.
     */
    public array $reads = [];

    /** the hasPermission() answers, defaulting to allowed */
    public array $permissions = [];

    /** The tables the fake PDO answers FROM for — [] replays pre-install. */
    public array $existingTables = [
        'modx_ap_actor',
        'modx_ap_actor_alias',
        'modx_ap_activity',
        'modx_ap_follower',
        'modx_ap_inbound',
        'modx_ap_mute',
        'modx_ap_notification',
        'modx_ap_outbound',
        'modx_ap_resource',
        'modx_ap_status',
        'modx_ap_crosspost',
    ];

    /** Created lazily on the first connect(), like the real modX. @var FakePdo|null */
    public $pdo = null;

    /** Optional hook: decorate every newObject()-created row (test seams). */
    public ?\Closure $decorateRow = null;

    /** Per-test extension point: class => callable(array $fields): object. */
    public array $fakeFactories = [];

    /** The manager action logs the real processors write on every save. */
    public array $managerLogs = [];

    public function __construct(array $config = [])
    {
        $this->event = new \stdClass();
        $this->event->name = '';
        $this->services = new FakeServices();
        $this->lexicon = new FakeLexicon();
        $this->error = new modError($this);
        $this->config = $config;
    }

    public function log($level, $msg, $target = '', $def = '', $file = '', $line = '')
    {
        $this->logs[] = [$level, $msg];
    }

    /** The logged messages only, for needle counts. */
    public function messages(): array
    {
        return array_column($this->logs, 1);
    }

    /** The log pairs of one level, for WARN/ERROR assertions. */
    public function logsAt(int $level): array
    {
        return array_values(array_filter($this->logs, fn($l) => $l[0] === $level));
    }

    /** How many log calls of one level carry a needle (all levels when ''). */
    public function logCount(int $level, string $needle = ''): int
    {
        return count(array_filter(
            $this->logs,
            fn($l) => $l[0] === $level && ($needle === '' || str_contains((string)$l[1], $needle)),
        ));
    }

    public function getOption($key, $options = null, $default = null, $skipEmpty = false)
    {
        if ($options !== null && array_key_exists($key, $options)) {
            return $options[$key];
        }
        return $this->config[$key] ?? $default;
    }

    public function hasPermission($pm)
    {
        return $this->permissions[$pm] ?? true;
    }

    public function connect($driverOptions = [], array $options = [])
    {
        $this->pdo ??= new FakePdo($this);
        return true;
    }

    public function getTableName($className, $includeDb = false)
    {
        $table = self::tableOf((string)$className);
        return $table === null ? null : '`modx_' . $table . '`';
    }

    public static function tableOf(string $className): ?string
    {
        foreach (self::TABLES as $class => $table) {
            if (is_a($className, $class, true)) {
                return $table;
            }
        }
        return null;
    }

    public function getCount($className, $criteria = null)
    {
        return count(array_filter($this->rowsFor((string)$className), fn($row) => $this->matchesCriteria($row, $criteria)));
    }

    public function getObject($className, $criteria = null, $cacheFlag = true)
    {
        $this->reads[] = ['getObject', (string)$className];
        foreach ($this->rowsFor((string)$className) as $row) {
            if (is_object($row) && $this->matchesCriteria($row, $criteria)) {
                return $row;
            }
        }
        return null;
    }

    public function getIterator($className, $criteria = null, $cacheFlag = true)
    {
        $this->reads[] = ['getIterator', (string)$className];
        $matched = [];
        foreach ($this->rowsFor((string)$className) as $row) {
            if (is_object($row) && $this->matchesCriteria($row, $criteria)) {
                $matched[] = $row;
            }
        }
        return new \ArrayIterator($matched);
    }

    public function newObject($className, $fields = [])
    {
        $row = $this->fakeFor((string)$className, (array)$fields);
        if ($this->decorateRow) {
            ($this->decorateRow)($row, (string)$className, (array)$fields);
        }
        return $row;
    }

    public function newQuery($className, $criteria = null, $cacheFlag = true)
    {
        return new FakeCountQuery();
    }

    public function makeUrl($id, $context = '', $args = '', $scheme = -1, array $options = [])
    {
        return rtrim((string)($this->config['site_url'] ?? ''), '/') . '/r' . $id;
    }

    /** The rows of one model class: objects from its store, arrays for users. */
    public function rowsFor(string $className): array
    {
        foreach (self::STORES as $class => $store) {
            if (is_a($className, $class, true)) {
                return $this->{$store};
            }
        }
        if (is_a($className, modUser::class, true)) {
            return $this->users;
        }
        if (is_a($className, modResource::class, true)) {
            return $this->resources;
        }
        return [];
    }

    /** Build the fake row of a model class: the base map, then the hooks. */
    protected function fakeFor(string $className, array $fields = []): ?object
    {
        foreach ($this->fakeFactories as $class => $factory) {
            if ($class === $className || is_a($className, $class, true)) {
                return $factory($fields);
            }
        }
        $row = match (true) {
            is_a($className, Actor::class, true) => new FakeActor($fields),
            is_a($className, ActorAlias::class, true) => new FakeActorAlias($fields),
            is_a($className, Activity::class, true) => new FakeActivity($fields),
            is_a($className, Credential::class, true) => new FakeCredential($fields),
            is_a($className, Crosspost::class, true) => new FakeCrosspost($fields),
            is_a($className, Delivery::class, true) => new FakeDelivery($fields),
            is_a($className, Follower::class, true) => new FakeFollower($fields),
            is_a($className, Inbound::class, true) => new FakeInbound($fields),
            is_a($className, Mute::class, true) => new FakeMute($fields),
            is_a($className, Notification::class, true) => new FakeNotification($fields),
            is_a($className, Outbound::class, true) => new FakeOutbound($fields),
            is_a($className, ResourceData::class, true) => new FakeResourceData($fields),
            is_a($className, Status::class, true) => new FakeStatus($fields),
            is_a($className, modManagerLog::class, true) => new FakeManagerLog($fields),
            is_a($className, modUserSetting::class, true) => new FakeUserSetting($fields),
            default => null,
        };
        if ($row) {
            $row->modx = $this;
        }
        return $row;
    }

    /** The ONE criteria matcher: field comparison, scalar => primary key. */
    protected function matchesCriteria(mixed $row, mixed $criteria): bool
    {
        if (!is_array($criteria)) {
            return $criteria !== null && $this->fieldOf($row, 'id') == $criteria;
        }
        foreach ($criteria as $key => $value) {
            $actual = $this->fieldOf($row, (string)$key);
            if (self::columnIsCaseInsensitive($row, (string)$key)) {
                if (strcasecmp((string)$actual, (string)$value) !== 0) {
                    return false;
                }
                continue;
            }
            if ($actual != $value) {
                return false;
            }
        }
        return true;
    }

    /**
     * Does the store compare this column case-insensitively? Modelled per
     * class and column over the deployed collation, so a fake never lowers
     * every string comparison to mask a production query.
     */
    public static function columnIsCaseInsensitive(mixed $row, string $column): bool
    {
        if (!is_object($row)) {
            return false;
        }
        foreach (self::CASE_INSENSITIVE as $class => $columns) {
            if (is_a($row, $class) && in_array($column, $columns, true)) {
                return true;
            }
        }
        return false;
    }

    protected function fieldOf(mixed $row, string $key): mixed
    {
        return is_object($row) ? $row->get($key) : ($row[$key] ?? null);
    }
}

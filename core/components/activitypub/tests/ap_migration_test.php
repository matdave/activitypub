<?php
// Harness: the 0.6.0 migration out of the template variables.
//
// The per-resource lazy pass (Service::migrateResourceTvs) and the bulk pass
// (Service::migrateAllResourceTvs) carry the non-default values of
// activitypubExclude / activitypubAudience / activitypubHashtags into
// ap_resource rows — the TV values are authoritative for this one-time pass,
// all-default resources get no row, an existing row is never touched, a dry
// run writes nothing, and a broken TV read is a failure that KEEPS the
// template variables instead of silently losing the value.
//
// The same migrate-then-remove pass ships as _build/scripts/migrate.gpm.php,
// a scriptsBefore vehicle of the transport AND the GPM build: it creates the
// ap_resource table when the tables vehicle has not run yet, migrates, and
// only removes the three template variables when nothing is left unmigrated
// (their removal cascades the stored values, so a failed pass keeps them for
// the next upgrade). The uninstall action is a no-op.
//
// Patterns follow ap_phase65_test.php (the fakes) and ap_phase6a_test.php
// (the plugin-style include).
require __DIR__ . '/../vendor/autoload.php';

if (!defined('MODX_CORE_PATH')) {
    define('MODX_CORE_PATH', dirname(__DIR__) . '/../..');
}

use MatDave\ActivityPub\Model\Activity;
use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Model\ResourceData;
use MatDave\ActivityPub\Service;
use MODX\Revolution\modResource;
use MODX\Revolution\modTemplateVar;
use MODX\Revolution\modUser;
use MODX\Revolution\modX;

const SCRIPT_PATH = __DIR__ . '/../../../../_build/scripts/migrate.gpm.php';

// ---------- fakes ----------

class FakeResource extends modResource
{
    public $context_key = 'web';
    public array $data;
    /** TV values by name; a missing name is a TV that does not exist */
    public array $tvs;
    /** the TV reads throw (the migration failure case) */
    public bool $throwTvReads = false;

    public function __construct(array $data = [], array $tvs = []) {
        $this->data = $data + [
            'id' => 42,
            'pagetitle' => 'Hello',
            'description' => 'A page',
            'publishedon' => 1000,
            'editedon' => 2000,
            'published' => 1,
            'deleted' => 0,
            'createdby' => 1,
            'context_key' => 'web',
            'template' => 1,
        ];
        $this->tvs = $tvs;
    }

    public function set($k, $v = null, $vType = '') { $this->data[$k] = $v; return $this; }

    public function get($k, $format = null, $formatTemplate = null) { return $this->data[$k] ?? null; }

    public function getTVValue($pk) {
        if ($this->throwTvReads) {
            throw new RuntimeException('the TV is unreadable');
        }
        return $this->tvs[$pk] ?? null;
    }
}

class FakeResourceData extends ResourceData
{
    public FakeModx $modx;
    public array $data = ['id' => null, 'resource' => 0, 'exclude' => 0, 'audience' => 'public', 'hashtags' => '[]', 'createdon' => 0];
    /** save() returns false */
    public bool $unsaveable = false;

    public function __construct(array $data = []) { $this->data = $data + $this->data; }

    public function set($k, $v = null, $vType = '') { $this->data[$k] = $v; return $this; }

    public function get($k, $format = null, $formatTemplate = null) { return $this->data[$k] ?? null; }

    public function save($cacheFlag = null) {
        if ($this->unsaveable) {
            return false;
        }
        if ($this->data['id'] === null && isset($this->modx)) {
            $this->data['id'] = 1 + count($this->modx->resourceData);
            $this->modx->resourceData[(int)$this->data['resource']] = $this;
        }
        return true;
    }

    public function remove($ancestors = []) {
        if (isset($this->modx)) {
            unset($this->modx->resourceData[(int)$this->data['resource']]);
        }
        return true;
    }
}

class FakeTemplateVar extends modTemplateVar
{
    public FakeModx $modx;
    public array $data = ['id' => 0, 'name' => ''];
    public int $removals = 0;

    public function __construct(array $data = []) { $this->data = $data + $this->data; }

    public function set($k, $v = null, $vType = '') { $this->data[$k] = $v; return $this; }

    public function get($k, $format = null, $formatTemplate = null) { return $this->data[$k] ?? null; }

    public function remove(array $ancestors = []) {
        $this->removals++;
        return true;
    }
}

class FakeUser extends modUser
{
    public array $data = ['id' => null, 'username' => ''];

    public function __construct(array $data = []) { $this->data = $data + $this->data; }

    public function get($k, $format = null, $formatTemplate = null) { return $this->data[$k] ?? null; }
}

class FakeActor extends Actor
{
    public FakeModx $modx;
    public array $data = ['id' => null, 'type' => 'Person', 'user' => 0, 'username' => ''];

    public function __construct(array $data = []) { $this->data = $data + $this->data; }

    public function set($k, $v = null, $vType = '') { $this->data[$k] = $v; return $this; }

    public function get($k, $format = null, $formatTemplate = null) { return $this->data[$k] ?? null; }

    public function save($cacheFlag = null) {
        if ($this->data['id'] === null) {
            $this->data['id'] = 100 + count($this->modx->actors);
            $this->modx->actors[] = $this;
        }
        return true;
    }
}

class FakeServices
{
    public array $items = [];
    public function get($id) { return $this->items[$id] ?? null; }
    public function has($id) { return isset($this->items[$id]); }
}

class FakeLexicon
{
    public function load(...$args) { return true; }
    public function process($key, $params = [], $language = '') { return $key; }
}

class FakePdo
{
    public function __construct(public array $tables = ['modx_ap_actor', 'modx_ap_activity', 'modx_ap_follower', 'modx_ap_resource']) {}
    public function query($sql) {
        return preg_match('/FROM `([^`]+)`/', $sql, $m) && in_array($m[1], $this->tables, true)
            ? new \stdClass() : false;
    }
}

class FakeManager
{
    public array $created = [];
    public bool $fails = false;

    public function createObjectContainer($className) {
        $this->created[] = $className;
        return !$this->fails;
    }
}

class FakeModx extends modX
{
    public array $actors = [];
    public array $activities = [];
    public array $resources = [];
    public array $resourceData = [];
    public array $users = [];
    /** the template variables, keyed by name */
    public array $tvs = [];
    public array $logs = [];
    /** @var FakeManager the fake xPDOManager */
    public $manager;
    public bool $packageAdded = false;
    /** new ap_resource rows cannot be saved (the failing-migration case) */
    public bool $newRowsFail = false;

    public function __construct() {
        $this->event = new stdClass();
        $this->event->name = '';
        $this->services = new FakeServices();
        $this->lexicon = new FakeLexicon();
        $this->config = [];
        $this->pdo = new FakePdo();
        $this->manager = new FakeManager();
    }

    public function log($level, $msg, $target = '', $def = '', $file = '', $line = '') { $this->logs[] = [$level, $msg]; }

    public function getManager() { return $this->manager; }

    public function addPackage($pkg = '', $path = '', $prefix = null, $namespacePrefix = null) {
        $this->packageAdded = true;
        return true;
    }

    public function getTableName($className, $includeDb = false) {
        $tables = [
            \MatDave\ActivityPub\Model\Actor::class => 'ap_actor',
            \MatDave\ActivityPub\Model\Activity::class => 'ap_activity',
            \MatDave\ActivityPub\Model\Follower::class => 'ap_follower',
            \MatDave\ActivityPub\Model\Inbound::class => 'ap_inbound',
            ResourceData::class => 'ap_resource',
        ];
        $table = $tables[$className] ?? null;
        return $table === null ? null : '`modx_' . $table . '`';
    }

    public function getOption($key, $options = null, $default = null, $skipEmpty = false) {
        if ($options !== null && array_key_exists($key, $options)) return $options[$key];
        return $this->config[$key] ?? $default;
    }

    public function newObject($className, $fields = []) {
        $obj = match (true) {
            is_a((string)$className, Activity::class, true) => new class extends Activity {
                public function save($cacheFlag = null) { return true; }
                public function set($k, $v = null, $vType = '') { return $this; }
                public function get($k, $format = null, $formatTemplate = null) { return null; }
            },
            is_a((string)$className, ResourceData::class, true) => new FakeResourceData(),
            is_a((string)$className, modUser::class, true) => new FakeUser(),
            default => new FakeActor(),
        };
        if ($obj instanceof FakeResourceData) {
            $obj->modx = $this;
            $obj->unsaveable = $this->newRowsFail;
        } elseif ($obj instanceof FakeActor) {
            $obj->modx = $this;
        }
        return $obj;
    }

    public function getIterator($className, $criteria = null, $cacheFlag = true) {
        return new ArrayIterator($this->rowsFor($className));
    }

    public function getCount($className, $criteria = null) {
        return count($this->matchRows($this->rowsFor($className), $criteria));
    }

    public function getObject($className, $criteria = null, $cacheFlag = true) {
        foreach ($this->matchRows($this->rowsFor($className), $criteria) as $row) {
            return $row;
        }
        return null;
    }

    public function rowsFor(string $className): array {
        return match (true) {
            is_a($className, modTemplateVar::class, true) => array_values($this->tvs),
            is_a($className, modResource::class, true) => $this->resources,
            is_a($className, ResourceData::class, true) => array_values($this->resourceData),
            default => [],
        };
    }

    private function matchRows(array $rows, $criteria): array {
        if (!is_array($criteria)) {
            return $rows;
        }
        return array_values(array_filter($rows, function ($row) use ($criteria) {
            foreach ($criteria as $key => $value) {
                if (is_int($key)) {
                    continue;
                }
                $column = (string)$key;
                $operator = '=';
                if (str_contains($column, ':')) {
                    [$column, $operator] = explode(':', $column, 2);
                }
                $actual = $row->get($column);
                $ok = match ($operator) {
                    'IN' => is_array($value) && in_array($actual, $value, true),
                    default => (string)$actual === (string)$value,
                };
                if (!$ok) {
                    return false;
                }
            }
            return true;
        }));
    }
}

// ---------- helpers ----------

$fail = 0;
function check(string $label, $actual, $expected) {
    global $fail;
    $ok = $actual === $expected;
    if (!$ok) $fail++;
    printf("%s %s => %s%s\n", $ok ? 'PASS' : 'FAIL', $label, var_export($actual, true), $ok ? '' : "\n       expected " . var_export($expected, true));
}

function makeEnv(): FakeModx {
    $m = new FakeModx();
    $m->config = [
        'site_url' => 'https://social.mysite.tld/',
        'activitypub.attribution' => 'site',
        'activitypub.site_user' => 1,
    ];
    $svc = (new ReflectionClass(Service::class))->newInstanceWithoutConstructor();
    $svc->modx = $m;
    $m->services->items['activitypub'] = $svc;
    return $m;
}

function service(FakeModx $m): Service {
    return $m->services->get('activitypub');
}

function seedTv(FakeModx $m, string $name, int $id): FakeTemplateVar {
    $tv = new FakeTemplateVar(['id' => $id, 'name' => $name]);
    $m->tvs[$name] = $tv;
    return $tv;
}

/** The migration script, invoked against a fake modX. */
function runScript(FakeModx $m, int $action = 1) {
    global $fail;
    $invokable = include SCRIPT_PATH;
    if (!is_object($invokable) || !is_callable($invokable)) {
        $fail++;
        echo "FAIL the migration script returns an invokable\n";
        return null;
    }
    return $invokable($m, $action);
}

function warns(FakeModx $m): array {
    return array_values(array_filter($m->logs, fn($l) => $l[0] === modX::LOG_LEVEL_WARN));
}

// =====================================================================
echo "--- 1. the lazy pass: migrateResourceTvs ---\n";

// an all-default resource needs no row
$m = makeEnv();
$resource = new FakeResource(['id' => 42]);
$report = service($m)->migrateResourceTvs($resource);
check('1 a default resource is clean', $report['status'], 'clean');
check('1 a default resource gets no row', count($m->resourceData), 0);

// the exclude TV is authoritative for the pass
$m = makeEnv();
$resource = new FakeResource(['id' => 42], ['activitypubExclude' => '1']);
$report = service($m)->migrateResourceTvs($resource);
check('1 the exclude TV migrates', $report['status'], 'migrated');
check('1 the row carries the exclusion', (int)$report['row']->get('exclude'), 1);
check('1 the row is stored', count($m->resourceData), 1);
check('1 the migrated audience is the default', $report['row']->get('audience'), 'public');
check('1 the migrated hashtags are empty', json_decode((string)$report['row']->get('hashtags'), true), []);

// the audience and hashtags TVs migrate sanitized
$m = makeEnv();
$resource = new FakeResource(['id' => 42], ['activitypubAudience' => 'followers', 'activitypubHashtags' => '#ModX, web, , sp ace']);
$report = service($m)->migrateResourceTvs($resource);
check('1 the audience TV migrates', $report['row']->get('audience'), 'followers');
check('1 the hashtags TV migrates sanitized', json_decode((string)$report['row']->get('hashtags'), true), ['ModX', 'web']);

// an out-of-range audience TV value is read as the public default
$m = makeEnv();
$resource = new FakeResource(['id' => 42], ['activitypubAudience' => 'everyone']);
$report = service($m)->migrateResourceTvs($resource);
check('1 a garbage audience TV needs no row', $report['status'], 'clean');

// an existing row is never touched
$m = makeEnv();
$m->resourceData[42] = new FakeResourceData(['resource' => 42, 'exclude' => 0, 'audience' => 'unlisted']);
$resource = new FakeResource(['id' => 42], ['activitypubExclude' => '1']);
$report = service($m)->migrateResourceTvs($resource);
check('1 an existing row reports existing', $report['status'], 'existing');
check('1 the existing row stays', $report['row']->get('audience'), 'unlisted');
check('1 the TV value did not overwrite the row', (int)$m->resourceData[42]->get('exclude'), 0);

// the dry run reports without writing
$m = makeEnv();
$resource = new FakeResource(['id' => 42], ['activitypubExclude' => '1', 'activitypubAudience' => 'unlisted']);
$report = service($m)->migrateResourceTvs($resource, true);
check('1 the dry run reports would_migrate', $report['status'], 'would_migrate');
check('1 the dry run names the would-be exclusion', $report['exclude'], true);
check('1 the dry run names the would-be audience', $report['audience'], 'unlisted');
check('1 the dry run writes nothing', count($m->resourceData), 0);

// a broken TV read is a failure, never a silent default
$m = makeEnv();
$resource = new FakeResource(['id' => 42], ['activitypubExclude' => '1']);
$resource->throwTvReads = true;
$report = service($m)->migrateResourceTvs($resource);
check('1 a broken TV read fails the pass', $report['status'], 'failed');
check('1 a broken TV read writes nothing', count($m->resourceData), 0);

// a resource without an id (a new resource) is skipped
$m = makeEnv();
$report = service($m)->migrateResourceTvs(new FakeResource(['id' => 0], ['activitypubExclude' => '1']));
check('1 an id-less resource is skipped', $report['status'], 'not_ready');

// the read the tree events use: resourceSettings returns the row
$m = makeEnv();
$resource = new FakeResource(['id' => 42], ['activitypubAudience' => 'followers']);
check('1 resourceSettings migrates', service($m)->resourceSettings($resource)?->get('audience'), 'followers');

// =====================================================================
echo "--- 2. the bulk pass: migrateAllResourceTvs ---\n";

$m = makeEnv();
$m->resources = [
    new FakeResource(['id' => 1]),
    new FakeResource(['id' => 2], ['activitypubExclude' => '1']),
    new FakeResource(['id' => 3], ['activitypubAudience' => 'followers']),
    new FakeResource(['id' => 4], ['activitypubExclude' => '0']),
];
$summary = service($m)->migrateAllResourceTvs();
check('2 the bulk pass scans every resource', $summary['scanned'], 4);
check('2 the bulk pass migrates the non-default ones', $summary['migrated'], 2);
check('2 the bulk pass skips the defaults', $summary['skipped'], 2);
check('2 the bulk pass fails nothing', $summary['failed'], 0);
check('2 the rows carry the TVs', [
    (int)($m->resourceData[2]->get('exclude') ?? 0),
    $m->resourceData[3]->get('audience'),
], [1, 'followers']);
check('2 the excluded TV of value 0 stays default', count($m->resourceData), 2);

// the dry run reports without writing
$m = makeEnv();
$m->resources = [
    new FakeResource(['id' => 1]),
    new FakeResource(['id' => 2], ['activitypubExclude' => '1']),
];
$summary = service($m)->migrateAllResourceTvs(true);
check('2 the dry run counts what it would migrate', $summary['would_migrate'], 1);
check('2 the dry run writes nothing', count($m->resourceData), 0);
check('2 the dry run flag', $summary['dry_run'], true);

// a failing resource does not abort the run, it is counted
$m = makeEnv();
$service = service($m);
$failing = new class extends FakeResource {
    public function getTVValue($pk) {
        if ($pk === 'activitypubHashtags') {
            throw new RuntimeException('the TV is unreadable');
        }
        return null;
    }
};
$failing->data = ['id' => 2];
$m->resources = [new FakeResource(['id' => 1], ['activitypubExclude' => '1']), $failing];
$summary = $service->migrateAllResourceTvs();
check('2 a failing resource counts as failed', $summary['failed'], 1);
check('2 the failing resource does not abort the run', $summary['migrated'], 1);
check('2 the failure names the resource', count($summary['errors']), 1);

// the missing table fails the whole run with one error
$m = makeEnv();
$m->pdo = new FakePdo([]);
$summary = service($m)->migrateAllResourceTvs();
check('2 a missing table errors the run', $summary['errors'], ['the ap_resource table does not exist yet']);
check('2 a missing table scans nothing', $summary['scanned'], 0);

// =====================================================================
echo "--- 3. the scriptsBefore vehicle: the happy path ---\n";

// an install without template variables (a fresh install) is a no-op
$m = makeEnv();
check('3 the fresh install script is a no-op', runScript($m, 0), true);
check('3 the fresh install creates no table', $m->manager->created, []);

// the uninstall action never touches anything
$m = makeEnv();
seedTv($m, 'activitypubExclude', 10);
check('3 the uninstall action is a no-op', runScript($m, 2), true);
check('3 the uninstall keeps the TV', count($m->tvs), 1);

// the upgrade action migrates and then removes the template variables
$m = makeEnv();
service($m)->ensureSiteActor();
$m->resources = [
    new FakeResource(['id' => 1, 'createdby' => 1]),
    new FakeResource(['id' => 2, 'createdby' => 1], ['activitypubExclude' => '1']),
    new FakeResource(['id' => 3, 'createdby' => 1], ['activitypubAudience' => 'unlisted', 'activitypubHashtags' => 'modx']),
];
$excludeTv = seedTv($m, 'activitypubExclude', 10);
seedTv($m, 'activitypubAudience', 11);
seedTv($m, 'activitypubHashtags', 12);
check('3 the upgrade script completes', runScript($m, 1), true);
check('3 the rows are migrated', count($m->resourceData), 2);
check('3 the exclusion carried over', (int)($m->resourceData[2]->get('exclude') ?? 0), 1);
check('3 the audience carried over', $m->resourceData[3]->get('audience'), 'unlisted');
check('3 the hashtags carried over sanitized', json_decode((string)$m->resourceData[3]->get('hashtags'), true), ['modx']);
check('3 the template variables are removed', array_map(fn($tv) => $tv->removals, [$excludeTv, $m->tvs['activitypubAudience'], $m->tvs['activitypubHashtags']]), [1, 1, 1]);

// the pass is idempotent: a second run is a no-op (the TVs are gone)
check('3 the second run is a no-op', runScript($m, 1), true);
check('3 the second run writes no extra row', count($m->resourceData), 2);

// =====================================================================
echo "--- 4. the scriptsBefore vehicle: the failure paths ---\n";

// a failing migration keeps the template variables (their values are the
// only copy of the settings of the failed resources)
$m = makeEnv();
service($m)->ensureSiteActor();
$m->newRowsFail = true;
$m->resources = [new FakeResource(['id' => 1, 'createdby' => 1]), new FakeResource(['id' => 2, 'createdby' => 1], ['activitypubExclude' => '1'])];
$excludeTv = seedTv($m, 'activitypubExclude', 10);
seedTv($m, 'activitypubAudience', 11);
seedTv($m, 'activitypubHashtags', 12);
check('4 the failing-pass run completes', runScript($m, 1), true);
check('4 the failing-pass run keeps the TVs', count($m->tvs), 3);
check('4 the failing-pass run removes nothing', $excludeTv->removals, 0);
check('4 the failing-pass run names the failure', count(array_filter($m->logs, fn($l) => str_contains($l[1], 'could not be migrated'))), 1);

// a broken ap_resource creation keeps the template variables
$m = makeEnv();
$m->pdo = new FakePdo([]);
$m->manager->fails = true;
seedTv($m, 'activitypubExclude', 10);
seedTv($m, 'activitypubAudience', 11);
seedTv($m, 'activitypubHashtags', 12);
check('4 a broken table creation completes', runScript($m, 1), true);
check('4 a broken table creation keeps the TVs', count($m->tvs), 3);
check('4 a broken table creation logs the error', count(array_filter($m->logs, fn($l) => $l[0] === modX::LOG_LEVEL_ERROR)), 1);
check('4 the table creation was attempted', $m->manager->created, [ResourceData::class]);

// a pass whose engine failed keeps the template variables
$m = makeEnv();
service($m)->ensureSiteActor();
$throwing = new class extends FakeResource {
    public bool $throwTvReads = true;
    public function getTVValue($pk) {
        throw new RuntimeException('the TV is unreadable');
    }
};
$throwing->data = ['id' => 1, 'createdby' => 1];
$m->resources = [$throwing];
$excludeTv = seedTv($m, 'activitypubExclude', 10);
seedTv($m, 'activitypubAudience', 11);
seedTv($m, 'activitypubHashtags', 12);
check('4 a failing engine pass completes', runScript($m, 1), true);
check('4 a failing engine pass keeps the TVs', count($m->tvs), 3);
check('4 a failing engine pass removes nothing', $excludeTv->removals, 0);
check('4 a failing engine pass logs the failure', count(array_filter($m->logs, fn($l) => str_contains($l[1], 'could not be migrated'))), 1);

// a script exception is caught and logged, the TVs are kept
$m = makeEnv();
$m->pdo = new FakePdo([]);
seedTv($m, 'activitypubExclude', 10);
seedTv($m, 'activitypubAudience', 11);
seedTv($m, 'activitypubHashtags', 12);
$m->manager->fails = true;
// the manager throws instead of failing
$m->manager = new class extends FakeManager {
    public function createObjectContainer($className) {
        throw new RuntimeException('the table cannot be created');
    }
};
check('4 a throwing script completes quietly', runScript($m, 1), true);
check('4 a throwing script keeps the TVs', count($m->tvs), 3);
check('4 a throwing script logs one error', count(array_filter($m->logs, fn($l) => str_contains($l[1], 'unable to migrate'))), 1);

echo $fail === 0 ? "\nALL CHECKS PASSED\n" : "\n{$fail} CHECK(S) FAILED\n";
exit($fail === 0 ? 0 : 1);

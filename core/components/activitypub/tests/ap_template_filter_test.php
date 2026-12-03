<?php
// Harness: the per-template publish filter (activitypub.templates).
// The Service gate (allowlist / exclusion / empty), its parsing and warnings,
// the plugin parity (Create/Update gated silently, retraction never) and the
// backfill parity (skipped_template, the identical-row proof). Patterns follow
// ap_phase65_test.php (the plugin events, the RecordingDelivery seam, the
// backfill fakes) and ap_phase3_test.php (the plugin rows).
require __DIR__ . '/../vendor/autoload.php';

use MatDave\ActivityPub\Model\Activity;
use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Utils\Backfill;
use MatDave\ActivityPub\Utils\Delivery;
use MODX\Revolution\modResource;
use MODX\Revolution\modUser;
use MODX\Revolution\modX;

const PLUGIN_PATH = __DIR__ . '/../elements/plugins/ActivityPub.php';
const OWNER = 'https://social.mysite.tld/activitypub/users/site-admin';

// ---------- fakes ----------

class FakeActor extends Actor
{
    public FakeModx $modx;
    public array $data = ['id' => null, 'type' => 'Person', 'user' => 0, 'manuallyApprovesFollowers' => 0, 'username' => '', 'fullname' => '', 'profile' => '', 'icon' => '', 'createdon' => 0, 'privatekey' => '', 'publickey' => ''];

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

class FakeActivity extends Activity
{
    public FakeModx $modx;
    public array $data = ['id' => null, 'action' => 'Create', 'type' => 'Note', 'resource' => 0, 'actor' => 0, 'sensitive' => 0, 'public' => 0, 'to' => null, 'cc' => null, 'inReplyTo' => null, 'createdon' => 0];

    public function __construct(array $data = []) { $this->data = $data + $this->data; }

    public function set($k, $v = null, $vType = '') { $this->data[$k] = $v; return $this; }

    public function get($k, $format = null, $formatTemplate = null) { return $this->data[$k] ?? null; }

    public function save($cacheFlag = null) {
        if ($this->data['id'] === null) {
            $this->data['id'] = 100 + count($this->modx->activities);
            $this->modx->activities[] = $this;
        }
        return true;
    }
}

class FakeUser extends modUser
{
    public array $data = ['id' => null, 'username' => ''];

    public function __construct(array $data = []) { $this->data = $data + $this->data; }

    public function get($k, $format = null, $formatTemplate = null) { return $this->data[$k] ?? null; }
}

class FakeResource extends modResource
{
    public $context_key = 'web';
    public array $data;
    public ?string $tv = null; // null = TV not attached at all

    public function __construct(array $data = []) {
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
            'template' => 0,
        ];
    }

    public function set($k, $v = null, $vType = '') { $this->data[$k] = $v; return $this; }

    public function get($k, $format = null, $formatTemplate = null) { return $this->data[$k] ?? null; }

    // the single value stands for the exclude TV only: the toggles of this
    // harness are always about the opt-out
    public function getTVValue($pk) {
        return $pk === 'activitypubExclude' ? $this->tv : null;
    }
}

class FakeResourceData extends \MatDave\ActivityPub\Model\ResourceData
{
    public FakeModx $modx;
    public array $data = ['id' => null, 'resource' => 0, 'exclude' => 0, 'audience' => 'public', 'hashtags' => '[]', 'createdon' => 0];

    public function __construct(array $data = []) { $this->data = $data + $this->data; }

    public function set($k, $v = null, $vType = '') { $this->data[$k] = $v; return $this; }

    public function get($k, $format = null, $formatTemplate = null) { return $this->data[$k] ?? null; }

    public function save($cacheFlag = null) {
        if ($this->data['id'] === null) {
            $this->data['id'] = 1 + count($this->modx->resourceData);
            $this->modx->resourceData[(int)$this->data['resource']] = $this;
        }
        return true;
    }

    public function remove($ancestors = []) {
        unset($this->modx->resourceData[(int)$this->data['resource']]);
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
    public array $loaded = [];
    public function load(...$args) { foreach ($args as $arg) $this->loaded[] = $arg; return true; }
    public function process($key, $params = [], $language = '') { return $key; }
}

class FakePdo
{
    public int $probes = 0;
    public function __construct(public array $tables = ['modx_ap_actor', 'modx_ap_activity', 'modx_ap_follower', 'modx_ap_resource']) {}
    public function query($sql) {
        $this->probes++;
        return preg_match('/FROM `([^`]+)`/', $sql, $m) && in_array($m[1], $this->tables, true)
            ? new \stdClass() : false;
    }
}

/** The query the backfill builds over the resources. */
class FakeQuery
{
    public array $conditions = [];
    public ?string $sortby = null;
    public string $sortdir = 'ASC';
    public int $limit = 0;
    public int $offset = 0;

    public function where($conditions, $conjunction = 'AND') { $this->conditions[] = (array)$conditions; return $this; }
    public function orCondition($conditions) { return $this->where($conditions, 'OR'); }
    public function sortby($column, $direction = 'ASC') { $this->sortby = $column; $this->sortdir = $direction; return $this; }
    public function limit($limit, $offset = 0) { $this->limit = (int)$limit; $this->offset = (int)$offset; return $this; }
    public function select($columns) { return $this; }
    public function groupby($column, $direction = '') { return $this; }
}

class FakeModx extends modX
{
    public array $actors = [];
    public array $activities = [];
    public array $resources = [];
    /** the ap_resource rows, keyed by resource id */
    public array $resourceData = [];
    public array $users = [];
    public array $logs = [];

    public function __construct() {
        $this->event = new stdClass();
        $this->event->name = '';
        $this->services = new FakeServices();
        $this->lexicon = new FakeLexicon();
        $this->config = [];
        $this->pdo = new FakePdo();
    }

    public function log($level, $msg, $target = '', $def = '', $file = '', $line = '') { $this->logs[] = [$level, $msg]; }

    public function getTableName($className, $includeDb = false) {
        $tables = [
            \MatDave\ActivityPub\Model\Actor::class => 'ap_actor',
            \MatDave\ActivityPub\Model\Activity::class => 'ap_activity',
            \MatDave\ActivityPub\Model\Follower::class => 'ap_follower',
            \MatDave\ActivityPub\Model\ResourceData::class => 'ap_resource',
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
            is_a((string)$className, Activity::class, true) => new FakeActivity(),
            is_a((string)$className, \MatDave\ActivityPub\Model\ResourceData::class, true) => new FakeResourceData(),
            is_a((string)$className, modUser::class, true) => new FakeUser(),
            default => new FakeActor(),
        };
        $obj->modx = $this;
        return $obj;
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

    public function newQuery($className, $criteria = null, $cacheFlag = true) {
        return new FakeQuery();
    }

    public function getIterator($className, $criteria = null, $cacheFlag = true) {
        if ($criteria instanceof FakeQuery) {
            return new ArrayIterator($this->queryRows($className, $criteria));
        }
        return new ArrayIterator($this->matchRows($this->rowsFor($className), $criteria));
    }

    public function rowsFor(string $className): array {
        return match (true) {
            is_a($className, Activity::class, true) => $this->activities,
            is_a($className, Actor::class, true) => $this->actors,
            is_a($className, \MatDave\ActivityPub\Model\ResourceData::class, true) => array_values($this->resourceData),
            is_a($className, modResource::class, true) => $this->resources,
            is_a($className, modUser::class, true) => $this->users,
            default => [],
        };
    }

    /** The rows a query of the backfill selects. */
    private function queryRows(string $className, FakeQuery $query): array {
        $rows = $this->rowsFor($className);
        foreach ($query->conditions as $conditions) {
            $rows = array_values(array_filter($rows, function ($row) use ($conditions) {
                foreach ($conditions as $key => $value) {
                    $operator = '=';
                    $column = (string)$key;
                    if (str_contains($column, ':')) {
                        [$column, $operator] = explode(':', $column, 2);
                    }
                    $actual = $row->get($column);
                    $ok = match ($operator) {
                        '>' => $actual > $value,
                        '>=' => $actual >= $value,
                        '<' => $actual < $value,
                        '<=' => $actual <= $value,
                        '!=' => $actual != $value,
                        default => (string)$actual === (string)$value,
                    };
                    if (!$ok) {
                        return false;
                    }
                }
                return true;
            }));
        }
        if ($query->sortby !== null) {
            $column = $query->sortby;
            usort($rows, function ($a, $b) use ($column, $query) {
                $left = $a->get($column);
                $right = $b->get($column);
                return $query->sortdir === 'DESC' ? $right <=> $left : $left <=> $right;
            });
        }
        if ($query->limit > 0) {
            $rows = array_slice($rows, $query->offset, $query->limit);
        }
        return $rows;
    }

    private function matchRows(array $rows, $criteria): array {
        if ($criteria instanceof FakeQuery) {
            return array_values($rows);
        }
        if (is_array($criteria)) {
            $rows = array_values(array_filter($rows, function ($row) use ($criteria) {
                foreach ($criteria as $key => $value) {
                    if ($row->get((string)$key) != $value) return false;
                }
                return true;
            }));
        }
        return array_values($rows);
    }
}

/** Delivery seam double: records the deliveries of the run. */
class RecordingDelivery extends Delivery
{
    public FakeModx $fake;
    public array $deliveries = [];

    public function __construct(FakeModx $modx) {
        parent::__construct($modx);
        $this->fake = $modx;
    }

    public function deliver(Activity $activity, Actor $actor, ?array $activityDoc = null, ?array $recipients = null): array {
        $this->deliveries[] = [
            'activity' => $activity->get('id'),
            'actor' => $actor->get('id'),
            'resource' => $activity->get('resource'),
        ];
        return [];
    }

    public function fetchActor(string $url): ?array { return null; }

    public function deliverToInbox(string $inbox, array $doc, Actor $actor): array {
        return ['ok' => true, 'status' => 202, 'error' => null];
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

/** @var RecordingDelivery|null the delivery seam injected into the service */
$recorder = null;

function makeEnv(string $templates = ''): FakeModx {
    global $recorder;
    $m = new FakeModx();
    $m->config = [
        'site_url' => 'https://social.mysite.tld/',
        'activitypub.attribution' => 'site',
        'activitypub.site_user' => 1,
        'activitypub.nodeName' => 'site admin',
        'activitypub.templates' => $templates,
    ];
    $m->users[] = new FakeUser(['id' => 1, 'username' => 'admin']);
    $svc = (new ReflectionClass(Service::class))->newInstanceWithoutConstructor();
    $svc->modx = $m;
    $recorder = new RecordingDelivery($m);
    $svc->setDelivery($recorder);
    $m->services->items['activitypub'] = $svc;
    return $m;
}

function service(FakeModx $m): Service {
    return $m->services->get('activitypub');
}

function runPluginEvent(FakeModx $modx, array $scriptProperties) {
    return include PLUGIN_PATH;
}

function backfill(FakeModx $m, array $options = []): array {
    return (new Backfill(service($m)))->run($options);
}

function addResource(FakeModx $m, int $id, array $data = []): FakeResource {
    $row = new FakeResource($data + ['id' => $id, 'pagetitle' => 'P' . $id]);
    $m->resources[] = $row;
    return $row;
}

function warns(FakeModx $m): array {
    return array_values(array_filter($m->logs, fn($l) => $l[0] === modX::LOG_LEVEL_WARN && str_contains($l[1], 'activitypub.templates')));
}

/** The memoized gate of the service, read through reflection. */
function gateMemo(Service $svc): array {
    $ref = new ReflectionClass($svc);
    return [
        'raw' => $ref->getProperty('templateGateRaw')->getValue($svc),
        'gate' => $ref->getProperty('templateGate')->getValue($svc),
    ];
}

/** The fields of an activity row, the comparable part of a row. */
function rowFields($row): array {
    return [
        'action' => $row->get('action'),
        'type' => $row->get('type'),
        'resource' => $row->get('resource'),
        'actor' => $row->get('actor'),
        'sensitive' => $row->get('sensitive'),
        'public' => $row->get('public'),
        'to' => json_decode((string)$row->get('to'), true),
        'cc' => json_decode((string)$row->get('cc'), true),
    ];
}

// =====================================================================
echo "--- 1. the gate: an empty setting publishes every template ---\n";

$svc = service(makeEnv(''));
check('1 unset publishes template 0', $svc->templateAllowed(0), true);
check('1 unset publishes template 1', $svc->templateAllowed(1), true);
check('1 unset publishes template 99', $svc->templateAllowed(99), true);

$svc = service(makeEnv('   '));
check('1 a whitespace-only setting publishes everything', $svc->templateAllowed(3), true);

echo "--- 2. the gate: a positive list is an allowlist ---\n";

$svc = service(makeEnv('1, 3, 4'));
check('2 template 1 publishes', $svc->templateAllowed(1), true);
check('2 template 3 publishes', $svc->templateAllowed(3), true);
check('2 template 4 publishes', $svc->templateAllowed(4), true);
check('2 template 0 is filtered', $svc->templateAllowed(0), false);
check('2 template 2 is filtered', $svc->templateAllowed(2), false);
check('2 template 5 is filtered', $svc->templateAllowed(5), false);

$svc = service(makeEnv("1,3\n\t4"));
check('2 commas and whitespace both separate', $svc->templateAllowed(1) && $svc->templateAllowed(3) && $svc->templateAllowed(4), true);
check('2 the unlisted template is filtered', $svc->templateAllowed(2), false);

$svc = service(makeEnv('1,1,3'));
check('2 a duplicate id stays in the list', $svc->templateAllowed(1) && $svc->templateAllowed(3), true);
check('2 a duplicate id adds nothing', $svc->templateAllowed(2), false);

echo "--- 3. the gate: any negative entry makes the list an exclusion ---\n";

$svc = service(makeEnv('-0,-2,-5'));
check('3 template 0 is excluded', $svc->templateAllowed(0), false);
check('3 template 2 is excluded', $svc->templateAllowed(2), false);
check('3 template 5 is excluded', $svc->templateAllowed(5), false);
check('3 template 1 publishes', $svc->templateAllowed(1), true);
check('3 template 3 publishes', $svc->templateAllowed(3), true);
check('3 template 99 publishes', $svc->templateAllowed(99), true);

$svc = service(makeEnv('-2'));
check('3 the single exclusion works', $svc->templateAllowed(2), false);
check('3 everything else publishes', $svc->templateAllowed(0) && $svc->templateAllowed(1), true);

$svc = service(makeEnv('-0'));
check('3 -0 excludes the templateless resources', $svc->templateAllowed(0), false);
check('3 -0 leaves the rest alone', $svc->templateAllowed(1), true);

$svc = service(makeEnv('-2,-2'));
check('3 a duplicate exclusion works', $svc->templateAllowed(2), false);
check('3 a duplicate exclusion adds nothing', $svc->templateAllowed(1), true);

echo "--- 4. the gate: warnings fire once per problem per run ---\n";

$svc = service(makeEnv('1, -2, 3'));
check('4 a mixed list still excludes the negated id', $svc->templateAllowed(2), false);
check('4 the ignored positives publish again', $svc->templateAllowed(1) && $svc->templateAllowed(3), true);
check('4 exactly one mixed-list warning', count(warns($m = $svc->modx)), 1);
check('4 the warning names the ignored positives', str_contains(warns($m)[0][1] ?? '', "'1', '3'"), true);

$svc = service(makeEnv('1, x, 3'));
check('4 the valid remainder still applies', $svc->templateAllowed(1) && $svc->templateAllowed(3), true);
check('4 the invalid entry filters nothing', $svc->templateAllowed(2), false);
check('4 exactly one invalid-entry warning', count(warns($m = $svc->modx)), 1);
check('4 the warning names the invalid entry', str_contains(warns($m)[0][1] ?? '', "'x'"), true);

$svc = service(makeEnv('x, y'));
check('4 a list with no usable entry filters nothing', $svc->templateAllowed(0) && $svc->templateAllowed(1) && $svc->templateAllowed(2), true);
check('4 one warning for it', count(warns($m = $svc->modx)), 1);

$svc = service(makeEnv('1, x, -2'));
check('4 the two problems of one list', $svc->templateAllowed(2), false);
check('4 two warnings, one per problem', count(warns($m = $svc->modx)), 2);
check('4 the invalid warning', (bool)array_filter(warns($m), fn($l) => str_contains($l[1], "'x'")), true);
check('4 the mixed warning', (bool)array_filter(warns($m), fn($l) => str_contains($l[1], "'1'")), true);

// the same problems again and again are not warned again
$svc = service(makeEnv('1, x, -2'));
$svc->templateAllowed(0);
$svc->templateAllowed(1);
$svc->templateAllowed(2);
$svc->templateAllowed(3);
$svc->templateAllowed(4);
check('4 five calls, still two warnings', count(warns($svc->modx)), 2);

// a re-parse of a changed raw value does not warn again either
$svc->modx->config['activitypub.templates'] = '5, y, -7';
check('4 the changed list still excludes its id', $svc->templateAllowed(7), false);
check('4 the ignored positive of the new list publishes', $svc->templateAllowed(5), true);
check('4 the re-parse warns nothing', count(warns($svc->modx)), 2);

echo "--- 5. the gate: the parse is memoized per request ---\n";

$svc = service(makeEnv('1, 3, 4'));
$svc->templateAllowed(1);
check('5 the memo holds the raw value', gateMemo($svc)['raw'], '1, 3, 4');
check('5 the memo holds the parsed allowlist', gateMemo($svc)['gate'], ['mode' => 'allow', 'ids' => [1, 3, 4]]);
$svc->templateAllowed(2);
$svc->templateAllowed(3);
check('5 repeated calls keep the memo', gateMemo($svc)['raw'], '1, 3, 4');

$svc->modx->config['activitypub.templates'] = '-2';
$svc->templateAllowed(2);
check('5 a changed value is re-parsed', gateMemo($svc), ['raw' => '-2', 'gate' => ['mode' => 'exclude', 'ids' => [2]]]);

echo "--- 6. the plugin: the filter gates Create and Update ---\n";

$m = makeEnv('1');
service($m)->ensureSiteActor();
$m->event->name = 'OnDocFormSave';
runPluginEvent($m, ['mode' => 'new', 'id' => 42, 'resource' => new FakeResource(['id' => 42, 'template' => 2, 'createdby' => 1])]);
check('6 the filtered template saves no row', count($m->activities), 0);
check('6 the filtered template skips silently', count($m->logs), 0);
check('6 the filtered template delivers nothing', count($recorder->deliveries), 0);

runPluginEvent($m, ['mode' => 'new', 'id' => 43, 'resource' => new FakeResource(['id' => 43, 'template' => 1, 'createdby' => 1])]);
check('6 the allowed template saves a Create row', count($m->activities), 1);
check('6 the row is a Create', $m->activities[0]->get('action'), 'Create');
check('6 the row is delivered', count($recorder->deliveries), 1);

runPluginEvent($m, ['mode' => 'upd', 'id' => 43, 'resource' => new FakeResource(['id' => 43, 'template' => 1, 'createdby' => 1])]);
check('6 the allowed template saves an Update row', count($m->activities), 2);
check('6 the row is an Update', $m->activities[1]->get('action'), 'Update');

$m = makeEnv('');
service($m)->ensureSiteActor();
$m->event->name = 'OnDocFormSave';
runPluginEvent($m, ['mode' => 'new', 'id' => 42, 'resource' => new FakeResource(['id' => 42, 'template' => 2, 'createdby' => 1])]);
check('6 an empty setting leaves the plugin unchanged', count($m->activities), 1);

echo "--- 7. the plugin: a retraction is never gated ---\n";

$m = makeEnv('');
service($m)->ensureSiteActor();
$m->event->name = 'OnDocFormSave';
$resource = new FakeResource(['id' => 42, 'template' => 2, 'createdby' => 1]);
runPluginEvent($m, ['mode' => 'new', 'id' => 42, 'resource' => $resource]);
check('7 the pre-filter post exists', count($m->activities), 1);

$m->config['activitypub.templates'] = '-2';
$resource->set('published', 0);
$m->event->name = 'OnDocUnPublished';
runPluginEvent($m, ['id' => 42, 'resource' => $resource]);
check('7 the unpublish still records the Delete', $m->activities[1]->get('action'), 'Delete');
check('7 the Delete carries a Tombstone', $m->activities[1]->get('type'), 'Tombstone');
check('7 the unpublish skips silently', count($m->logs), 0);
check('7 the Delete is delivered', count($recorder->deliveries), 2);

$m = makeEnv('-2');
service($m)->ensureSiteActor();
$m->activities[] = new FakeActivity(['resource' => 42, 'action' => 'Create']); // a pre-filter row
$m->event->name = 'OnDocFormDelete';
runPluginEvent($m, ['id' => 42, 'resource' => new FakeResource(['id' => 42, 'template' => 2, 'deleted' => 1, 'createdby' => 1])]);
check('7 the delete of a filtered template still retracts', $m->activities[1]->get('action'), 'Delete');

$m = makeEnv('-2');
service($m)->ensureSiteActor();
$m->event->name = 'OnDocUnPublished';
runPluginEvent($m, ['id' => 42, 'resource' => new FakeResource(['id' => 42, 'template' => 2, 'published' => 0, 'createdby' => 1])]);
check('7 a never published filtered resource retracts nothing', count($m->activities), 0);

echo "--- 8. the plugin: template 0 ---\n";

$m = makeEnv('-0');
service($m)->ensureSiteActor();
$m->event->name = 'OnDocFormSave';
runPluginEvent($m, ['mode' => 'new', 'id' => 42, 'resource' => new FakeResource(['id' => 42, 'createdby' => 1])]);
check('8 a templateless resource is filtered', count($m->activities), 0);
check('8 the filter skips silently', count($m->logs), 0);

runPluginEvent($m, ['mode' => 'new', 'id' => 43, 'resource' => new FakeResource(['id' => 43, 'template' => 1, 'createdby' => 1])]);
check('8 a templated resource publishes', count($m->activities), 1);

$m = makeEnv('');
service($m)->ensureSiteActor();
$m->event->name = 'OnDocFormSave';
$resource = new FakeResource(['id' => 42, 'createdby' => 1]);
runPluginEvent($m, ['mode' => 'new', 'id' => 42, 'resource' => $resource]);
$m->config['activitypub.templates'] = '-0';
$resource->set('published', 0);
$m->event->name = 'OnDocUnPublished';
runPluginEvent($m, ['id' => 42, 'resource' => $resource]);
check('8 a templateless post still retracts', $m->activities[1]->get('action'), 'Delete');

echo "--- 9. the backfill: skipped_template ---\n";

$m = makeEnv('1, 3');
service($m)->ensureSiteActor();
addResource($m, 1, ['template' => 1]);
addResource($m, 2, ['template' => 2]);
addResource($m, 3, ['template' => 3]);
$summary = backfill($m);
check('9 created', $summary['created'], 2);
check('9 skipped_template', $summary['skipped_template'], 1);
check('9 the filtered resource has no row', array_map(fn($r) => $r->get('resource'), $m->activities), [1, 3]);
check('9 the filter skips silently', count(warns($m)), 0);
check('9 the summary line counts the filter', str_contains(Backfill::summaryLine($summary), 'skipped_template 1'), true);

$m = makeEnv('1, 3');
service($m)->ensureSiteActor();
addResource($m, 1, ['template' => 1]);
addResource($m, 2, ['template' => 2]);
addResource($m, 3, ['template' => 3]);
$summary = backfill($m, ['dry_run' => true]);
check('9 the dry run counts the filter', $summary['skipped_template'], 1);
check('9 the dry run would create the allowed ones', $summary['would_create'], 2);
check('9 the dry run writes nothing', count($m->activities), 0);

echo "--- 10. the backfill: exclusion mode, template 0, the TV stays TV-only ---\n";

$m = makeEnv('-2');
service($m)->ensureSiteActor();
addResource($m, 1, ['template' => 1]);
addResource($m, 2, ['template' => 2]);
$summary = backfill($m);
check('10 the excluded template is skipped', $summary['skipped_template'], 1);
check('10 the rest is created', $summary['created'], 1);

$m = makeEnv('-0');
service($m)->ensureSiteActor();
addResource($m, 1, ['template' => 0]);
addResource($m, 2, ['template' => 1]);
$summary = backfill($m);
check('10 the templateless resource is skipped', $summary['skipped_template'], 1);
check('10 the templated resource is created', array_map(fn($r) => $r->get('resource'), $m->activities), [2]);

$m = makeEnv('-2');
service($m)->ensureSiteActor();
$tvExcluded = addResource($m, 1, ['template' => 2]);
$tvExcluded->tv = '1';
addResource($m, 2, ['template' => 1]);
$summary = backfill($m);
check('10 the TV check runs first', $summary['skipped_excluded'], 1);
check('10 the TV skip is not a template skip', $summary['skipped_template'], 0);
check('10 the TV skips the row too', array_map(fn($r) => $r->get('resource'), $m->activities), [2]);

$summary = backfill($m, ['include_excluded' => true]);
check('10 include_excluded frees the TV, never the template', $summary['skipped_template'], 1);
check('10 include_excluded counts no TV skip', $summary['skipped_excluded'], 0);

$m = makeEnv('x');
service($m)->ensureSiteActor();
addResource($m, 1);
addResource($m, 2);
addResource($m, 3);
$summary = backfill($m);
check('10 an unusable setting backfills everything', $summary['created'], 3);
check('10 one warning for the whole run', count(warns($m)), 1);

echo "--- 11. the plugin and the backfill write the same row for an allowed template ---\n";

$pluginEnv = makeEnv('1');
$pluginEnv->services->get('activitypub')->ensureSiteActor();
$pluginEnv->event->name = 'OnDocPublished';
runPluginEvent($pluginEnv, ['id' => 42, 'docid' => 42, 'resource' => new FakeResource(['id' => 42, 'template' => 1, 'createdby' => 1])]);
check('11 the plugin wrote a row', count($pluginEnv->activities), 1);

$backfillEnv = makeEnv('1');
$backfillEnv->services->get('activitypub')->ensureSiteActor();
addResource($backfillEnv, 42, ['template' => 1, 'createdby' => 1]);
backfill($backfillEnv);
check('11 the backfill wrote a row', count($backfillEnv->activities), 1);

check('11 the rows are identical', rowFields($backfillEnv->activities[0]), rowFields($pluginEnv->activities[0]));

echo "--- 12. the filter over an idempotent re-run ---\n";

$m = makeEnv('-2');
service($m)->ensureSiteActor();
addResource($m, 1, ['template' => 1]);
addResource($m, 2, ['template' => 2]);
$summary = backfill($m);
check('12 the first run creates one row', $summary['created'], 1);
$summary = backfill($m);
check('12 the re-run skips the existing row', $summary['skipped_existing'], 1);
check('12 the re-run still counts the filter', $summary['skipped_template'], 1);
check('12 the re-run reads both resources', $summary['scanned'], 2);
check('12 the cursor advances past the filtered resource', $summary['last_id'], 2);

echo $fail === 0 ? "\nALL CHECKS PASSED\n" : "\n{$fail} CHECK(S) FAILED\n";
exit($fail === 0 ? 0 : 1);

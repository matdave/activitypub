<?php
// Hotfix harness: Service::tableExists() pre-flight so ensureSiteActor() and the
// publish plugin no-op quietly while the install resolver has not created the
// tables yet (xPDO runs PDO in ERRMODE_SILENT, so pre-install queries only
// surfaced as per-request xPDO error log noise).
// Pattern follows ap_phase2_test.php (stubbed xPDO/modX).
require __DIR__ . '/../vendor/autoload.php';

use MatDave\ActivityPub\Model\Activity;
use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Utils\Delivery;
use MODX\Revolution\modResource;
use MODX\Revolution\modUser;
use MODX\Revolution\modX;

const PLUGIN_PATH = __DIR__ . '/../elements/plugins/ActivityPub.php';

// ---------- fakes ----------

/**
 * Stands in for the real PDO: ERRMODE_SILENT semantics, so query() returns a
 * truthy statement for an existing table and false for a missing one. Reads
 * the owner's table list, so a harness can flip it like the install resolver
 * creating the tables mid-test.
 */
class FakePdo
{
    public int $probes = 0;
    public function __construct(private FakeModx $modx) {}
    public function query($sql) {
        $this->probes++;
        return preg_match('/FROM `([^`]+)`/', $sql, $m) && in_array($m[1], $this->modx->existingTables, true)
            ? new \stdClass() : false;
    }
}

class FakeServices
{
    public array $items = [];
    public function get($id) { return $this->items[$id] ?? null; }
    public function has($id) { return isset($this->items[$id]); }
}

class FakeActor extends Actor
{
    public array $data = ['fullname' => '', 'privatekey' => '', 'publickey' => '', 'profile' => '', 'icon' => '', 'manuallyApprovesFollowers' => 0];
    public int $saved = 0;
    public FakeModx $modx;
    public function __construct(array $data = []) { $this->data = $data + $this->data; }
    public function set($k, $v = null, $vType = '') { $this->data[$k] = $v; return $this; }
    public function get($k, $format = null, $formatTemplate = null) { return $this->data[$k] ?? null; }
    public function save($cacheFlag = null) {
        $this->saved++;
        if (!isset($this->data['id'])) $this->data['id'] = 100 + count($this->modx->actors);
        $this->modx->actors[] = $this;
        return true;
    }
}

class FakeActivity extends Activity
{
    public FakeModx $modx;
    public array $data = ['sensitive' => 0, 'public' => 0, 'to' => null, 'cc' => null, 'inReplyTo' => null, 'action' => null, 'type' => null, 'resource' => 0, 'actor' => 0, 'createdon' => 0];
    public function __construct(array $data = []) { $this->data = $data + $this->data; }
    public function set($k, $v = null, $vType = '') { $this->data[$k] = $v; return $this; }
    public function get($k, $format = null, $formatTemplate = null) { return $this->data[$k] ?? null; }
    public function save($cacheFlag = null) {
        if (!isset($this->data['id'])) $this->data['id'] = 200 + count($this->modx->activities);
        $this->modx->activities[] = $this;
        return true;
    }
}

class FakeResource extends modResource
{
    public array $data;
    public function __construct(array $data = []) { $this->data = $data; }
    public function set($k, $v = null, $vType = '') { $this->data[$k] = $v; return $this; }
    public function get($k, $format = null, $formatTemplate = null) { return $this->data[$k] ?? null; }
    public function getTVValue($pk) { return null; }
}

/** Records delivery attempts; never touches the network. */
class RecordingDelivery extends Delivery
{
    public int $calls = 0;
    public function deliver($activity, $actor, $activityDoc = null, $recipients = null): array {
        $this->calls++;
        return [];
    }
}

class FakeModx extends modX
{
    public array $actors = [];
    public array $activities = [];
    public array $users = [];
    public array $logs = [];
    public array $activitypub_handled = [];
    public array $existingTables = ['modx_ap_actor', 'modx_ap_activity'];

    public function __construct() {
        $this->event = new stdClass();
        $this->event->name = '';
        $this->services = new FakeServices();
        $this->config = [];
    }
    // tableExists() connects lazily like the real modX does before any query
    public function connect($driverOptions = [], array $options = []) { $this->pdo ??= new FakePdo($this); return true; }
    public function log($level, $msg, $target = '', $def = '', $file = '', $line = '') { $this->logs[] = [$level, $msg]; }
    public function getOption($key, $options = null, $default = null, $skipEmpty = false) {
        if ($options !== null && array_key_exists($key, $options)) return $options[$key];
        return $this->config[$key] ?? $default;
    }
    public function getTableName($className, $includeDb = false) {
        $tables = [
            Actor::class => 'ap_actor',
            Activity::class => 'ap_activity',
        ];
        $table = $tables[$className] ?? null;
        return $table === null ? null : '`modx_' . $table . '`';
    }
    public function getCount($className, $criteria = null) {
        if (is_a((string)$className, Activity::class, true)) {
            return count(array_filter($this->activities, fn($a) => $a->get('resource') == ($criteria['resource'] ?? null)));
        }
        if (str_ends_with((string)$className, 'modUser')) {
            return count(array_filter($this->users, fn($u) => $u['id'] == ($criteria['id'] ?? null)));
        }
        return count(array_filter($this->actors, fn($a) => $a->get('username') == ($criteria['username'] ?? null)));
    }
    public function getObject($className, $criteria = null, $cacheFlag = true) {
        if (str_ends_with((string)$className, 'modUser')) {
            return null; // actor lookups only need the actor store here
        }
        foreach ($this->actors as $a) {
            if (isset($criteria['user']) && $a->get('user') == $criteria['user']) return $a;
            if (isset($criteria['username']) && $a->get('username') == $criteria['username']) return $a;
        }
        return null;
    }
    public function newObject($className, $fields = []) {
        $obj = is_a((string)$className, Activity::class, true) ? new FakeActivity() : new FakeActor();
        $obj->modx = $this;
        return $obj;
    }
    public function getIterator($className, $criteria = null, $cacheFlag = true) {
        return new \ArrayIterator([]); // delivery runs through the recording seam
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

function makeService(FakeModx $modx): Service {
    $svc = (new ReflectionClass(Service::class))->newInstanceWithoutConstructor();
    $svc->modx = $modx;
    return $svc;
}

function makeUser(int $id, string $username) {
    return new class($id, $username) extends modUser {
        public function __construct(public int $uid, public string $uname) {}
        public function get($k, $format = null, $formatTemplate = null) {
            return $k === 'id' ? $this->uid : $this->uname;
        }
    };
}

function makeResource(array $data = []): FakeResource {
    return new FakeResource($data + ['id' => 42, 'createdby' => 2, 'published' => 1, 'deleted' => 0]);
}

function runPluginEvent(FakeModx $modx, array $scriptProperties) {
    return include PLUGIN_PATH;
}

$installedConfig = ['activitypub.nodeName' => 'Pre Install'];

echo "--- 1. install window: Actor table ABSENT -> ensureSiteActor no-ops silently ---\n";

$m = new FakeModx();
$m->existingTables = []; // nothing installed yet
$m->config = $installedConfig;
$m->users = [['id' => 1]];
$svc = makeService($m);
check('1a null returned', $svc->ensureSiteActor(), null);
check('1b ZERO log calls', count($m->logs), 0);
check('1c no actor objects created', count($m->actors), 0);
check('1d save() never attempted', array_sum(array_map(fn($a) => $a->saved, $m->actors)), 0);
check('1e one PDO probe (lazy connect)', $m->pdo->probes, 1);

echo "--- 2. same request: repeated calls stay silent and probe nothing ---\n";

check('2a repeated ensure still null', $svc->ensureSiteActor(), null);
check('2b ensureUserActor null too', $svc->ensureUserActor(makeUser(2, 'jane')), null);
check('2c still ZERO log calls', count($m->logs), 0);
check('2d memoized: still one probe', $m->pdo->probes, 1);
check('2e still no actors', count($m->actors), 0);

echo "--- 3. resolver ran: next request (fresh service) boots the actor ---\n";

$m->existingTables = ['modx_ap_actor', 'modx_ap_activity'];
$svc2 = makeService($m);
$actor = $svc2->ensureSiteActor();
check('3a actor created after install', $actor?->get('username'), 'pre-install');
check('3b fullname from nodeName', $actor?->get('fullname'), 'Pre Install');
check('3c zero log calls', count($m->logs), 0);
check('3d one probe for this request', $m->pdo->probes, 2); // 1 (svc) + 1 (svc2)
$svc2->ensureSiteActor();
$svc2->tableExists(Actor::class);
check('3e memoized per request: no extra probes', $m->pdo->probes, 2);
check('3f idempotent, saved once', $actor->saved, 1);

echo "--- 4. tableExists/tablesReady semantics ---\n";

$m = new FakeModx();
$m->existingTables = ['modx_ap_actor']; // resolver half-way: actor only
$m->users = [['id' => 1]];
$svc = makeService($m);
check('4a actor table exists', $svc->tableExists(Actor::class), true);
check('4b activity table missing', $svc->tableExists(Activity::class), false);
check('4c tablesReady false (both needed)', $svc->tablesReady(), false);
check('4d two probes (one per class)', $m->pdo->probes, 2);
$svc->tablesReady();
$svc->tableExists(Activity::class);
check('4e memoized: no extra probes', $m->pdo->probes, 2);
$m->existingTables = [];
$svc->tableExists(Actor::class);
check('4f memoized result survives table changes within a request', $svc->tableExists(Actor::class), true);

echo "--- 5. install window: publish plugin skips silently ---\n";

$m = new FakeModx();
$m->existingTables = []; // nothing installed yet
$m->config = $installedConfig;
$m->users = [['id' => 1]];
$svc = makeService($m);
$delivery = new RecordingDelivery($m);
$svc->setDelivery($delivery);
$m->services->items['activitypub'] = $svc;

$m->event->name = 'OnDocFormSave';
runPluginEvent($m, ['mode' => 'new', 'resource' => makeResource()]);
check('5a no activity row', count($m->activities), 0);
check('5b no delivery attempt', $delivery->calls, 0);
check('5c ZERO log calls', count($m->logs), 0);
check('5d no actor created either', count($m->actors), 0);

$m->event->name = 'OnDocPublished';
runPluginEvent($m, ['resource' => makeResource()]);
check('5e tree publish also silent', count($m->activities) + count($m->logs) + $delivery->calls, 0);

echo "--- 6. tables PRESENT: plugin behaves exactly as before the hotfix ---\n";

$m = new FakeModx(); // tables present by default
$m->config = $installedConfig + ['site_url' => 'https://social.mysite.tld/'];
$m->users = [['id' => 1]];
$svc = makeService($m);
$delivery = new RecordingDelivery($m);
$svc->setDelivery($delivery);
$m->services->items['activitypub'] = $svc;

$m->event->name = 'OnDocFormSave';
runPluginEvent($m, ['mode' => 'new', 'resource' => makeResource()]);
check('6a row recorded', count($m->activities), 1);
check('6b attributed to the site actor', $m->activities[0]?->get('actor'), $m->actors[0]?->get('id'));
check('6c delivered', $delivery->calls, 1);
check('6d Create action', $m->activities[0]?->get('action'), 'Create');
$m->event->name = 'OnDocPublished';
runPluginEvent($m, ['resource' => makeResource(['pagetitle' => 'tree event'])]);
check('6e dedupe: same resource+state in one request handled once', count($m->activities), 1);

echo "--- 7. tables PRESENT: ensureSiteActor unchanged (phase2 covers the matrix) ---\n";

$m = new FakeModx();
$m->config = ['activitypub.nodeName' => 'My Cool Site!'];
$m->users = [['id' => 1], ['id' => 2]];
$svc = makeService($m);
$a1 = $svc->ensureSiteActor();
check('7a username slug', $a1?->get('username'), 'my-cool-site');
check('7b type Person', $a1?->get('type'), 'Person');
check('7c saved once', $a1->saved, 1);
check('7d idempotent same instance', $svc->ensureSiteActor() === $a1, true);
check('7e ensureUserActor still works', $svc->ensureUserActor(makeUser(2, 'Jane.Doe!!'))?->get('username'), 'jane-doe');

echo $fail === 0 ? "\nALL CHECKS PASSED\n" : "\n{$fail} CHECK(S) FAILED\n";
exit($fail === 0 ? 0 : 1);

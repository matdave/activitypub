<?php
// Phase 6.5 harness: the backfill engine (Utils/Backfill.php) over a seeded
// set of resources, and the proof that the publish plugin and the backfill
// write the same row. Patterns follow ap_phase6a_test.php (the plugin events
// and the RecordingDelivery seam) and ap_phase3_test.php (the plugin rows).
require __DIR__ . '/../vendor/autoload.php';

use MatDave\ActivityPub\Model\Activity;
use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Model\Follower;
use MatDave\ActivityPub\Model\ResourceData;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Utils\Backfill;
use MatDave\ActivityPub\Utils\Delivery;
use MODX\Revolution\modResource;
use MODX\Revolution\modUser;
use MODX\Revolution\modX;

const PLUGIN_PATH = __DIR__ . '/../elements/plugins/ActivityPub.php';
const SNIPPET_PATH = __DIR__ . '/../elements/snippets/backfill.php';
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

class FakeFollower extends Follower
{
    public FakeModx $modx;
    public array $data = ['id' => null, 'actor' => 0, 'user' => '', 'approved' => 0, 'createdon' => 0];

    public function __construct(array $data = []) { $this->data = $data + $this->data; }

    public function set($k, $v = null, $vType = '') { $this->data[$k] = $v; return $this; }

    public function get($k, $format = null, $formatTemplate = null) { return $this->data[$k] ?? null; }

    public function save($cacheFlag = null) {
        if ($this->data['id'] === null) {
            $this->data['id'] = 100 + count($this->modx->followers);
            $this->modx->followers[] = $this;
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
        // the resources listed in unsaveable fail to store their row
        if (in_array((int)$this->data['resource'], $this->modx->unsaveable, true)) {
            return false;
        }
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
        ];
    }

    public function set($k, $v = null, $vType = '') { $this->data[$k] = $v; return $this; }

    public function get($k, $format = null, $formatTemplate = null) { return $this->data[$k] ?? null; }

    // the single value stands for the exclude TV only: the old toggles were
    // always about the opt-out, and '0' as a hashtags value is a legitimate
    // tag in the new storage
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
    public array $followers = [];
    public array $resources = [];
    /** the ap_resource rows, keyed by resource id */
    public array $resourceData = [];
    public array $users = [];
    public array $logs = [];
    /** the resources whose activity row cannot be stored */
    public array $unsaveable = [];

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
            is_a((string)$className, Follower::class, true) => new FakeFollower(),
            is_a((string)$className, ResourceData::class, true) => new FakeResourceData(),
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
        $rows = $this->rowsFor($className);
        if (!is_array($criteria)) {
            foreach ($rows as $row) {
                if ($criteria !== null && $row->get('id') == $criteria) {
                    return $row;
                }
            }
            return null;
        }
        foreach ($this->matchRows($rows, $criteria) as $row) {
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
            is_a($className, Follower::class, true) => $this->followers,
            is_a($className, Activity::class, true) => $this->activities,
            is_a($className, Actor::class, true) => $this->actors,
            is_a($className, ResourceData::class, true) => array_values($this->resourceData),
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
    public array $inboxPosts = [];
    public array $fetched = [];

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

    public function fetchActor(string $url): ?array {
        $this->fetched[] = $url;
        return null;
    }

    public function deliverToInbox(string $inbox, array $doc, Actor $actor): array {
        $this->inboxPosts[] = ['inbox' => $inbox, 'doc' => $doc, 'actor' => $actor->get('id')];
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

function makeEnv(string $attribution = 'site'): FakeModx {
    global $recorder;
    $m = new FakeModx();
    $m->config = [
        'site_url' => 'https://social.mysite.tld/',
        'activitypub.attribution' => $attribution,
        'activitypub.site_user' => 1,
        'activitypub.nodeName' => 'site admin',
    ];
    $m->users[] = new FakeUser(['id' => 1, 'username' => 'admin']);
    $m->users[] = new FakeUser(['id' => 2, 'username' => 'jane']);
    $svc = (new ReflectionClass(Service::class))->newInstanceWithoutConstructor();
    $svc->modx = $m;
    $recorder = new RecordingDelivery($m);
    $svc->setDelivery($recorder);
    $m->services->items['activitypub'] = $svc;
    return $m;
}

function addResource(FakeModx $m, int $id, array $data = []): FakeResource {
    $row = new FakeResource($data + ['id' => $id, 'pagetitle' => 'P' . $id]);
    $m->resources[] = $row;
    return $row;
}

function runPluginEvent(FakeModx $modx, array $scriptProperties) {
    return include PLUGIN_PATH;
}

/** The snippet element, run the way MODX runs it. */
function runSnippet(FakeModx $modx, array $scriptProperties = []) {
    return include SNIPPET_PATH;
}

function backfill(FakeModx $m, array $options = []): array {
    return (new Backfill($m->services->get('activitypub')))->run($options);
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
echo "--- 1. the selection: published, not deleted ---\n";

$m = makeEnv();
$m->services->get('activitypub')->ensureSiteActor();
addResource($m, 1, ['published' => 1, 'deleted' => 0]);
addResource($m, 2, ['published' => 0, 'deleted' => 0]); // unpublished
addResource($m, 3, ['published' => 1, 'deleted' => 1]); // deleted
addResource($m, 4, ['published' => 1, 'deleted' => 0]);
$summary = backfill($m);
check('1 the unpublished resource is not read', $summary['scanned'], 2);
check('1 the deleted resource is not read', count($m->activities), 2);
check('1 the published resources are read', array_map(fn($r) => $r->get('resource'), $m->activities), [1, 4]);
check('1 created', $summary['created'], 2);
check('1 skipped_existing', $summary['skipped_existing'], 0);
check('1 skipped_excluded', $summary['skipped_excluded'], 0);
check('1 skipped_no_actor', $summary['skipped_no_actor'], 0);
check('1 failed', $summary['failed'], 0);
check('1 the cursor is the last id', $summary['last_id'], 4);
check('1 the rows are Create rows', $m->activities[0]->get('action'), 'Create');
check('1 the rows are Note objects', $m->activities[0]->get('type'), 'Note');
check('1 the rows are public', $m->activities[0]->get('public'), 1);
check('1 the rows are not sensitive', $m->activities[0]->get('sensitive'), 0);
check('1 the audience is public', json_decode($m->activities[0]->get('to'), true), ['https://www.w3.org/ns/activitystreams#Public']);
check('1 the followers are cc', json_decode($m->activities[0]->get('cc'), true), [OWNER . '/followers']);
check('1 the createdon is set', (int)$m->activities[0]->get('createdon') > 0, true);

echo "--- 2. the context filter ---\n";

$m = makeEnv();
$m->services->get('activitypub')->ensureSiteActor();
addResource($m, 1, ['context_key' => 'web']);
addResource($m, 2, ['context_key' => 'api']);
addResource($m, 3, ['context_key' => 'web']);
$summary = backfill($m, ['context' => 'web']);
check('2 only the web context is read', $summary['scanned'], 2);
check('2 only the web resources get a row', array_map(fn($r) => $r->get('resource'), $m->activities), [1, 3]);
check('2 created', $summary['created'], 2);

$m = makeEnv();
$m->services->get('activitypub')->ensureSiteActor();
addResource($m, 1, ['context_key' => 'web']);
addResource($m, 2, ['context_key' => 'api']);
$summary = backfill($m);
check('2 an empty context reads every context', $summary['scanned'], 2);
check('2 every context got a row', count($m->activities), 2);

echo "--- 3. start_id, limit and the cursor ---\n";

$m = makeEnv();
$m->services->get('activitypub')->ensureSiteActor();
foreach ([1, 2, 3, 4, 5] as $id) {
    addResource($m, $id);
}
$summary = backfill($m, ['limit' => 2]);
check('3 the limit caps the run', $summary['scanned'], 2);
check('3 the limit caps the rows', count($m->activities), 2);
check('3 the cursor is the last read id', $summary['last_id'], 2);
check('3 the first rows are read', array_map(fn($r) => $r->get('resource'), $m->activities), [1, 2]);

// the run resumes at the cursor
$summary = backfill($m, ['limit' => 2, 'start_id' => $summary['last_id']]);
check('3 the resumed run continues after the cursor', array_map(fn($r) => $r->get('resource'), $m->activities), [1, 2, 3, 4]);
check('3 the resumed cursor', $summary['last_id'], 4);

$summary = backfill($m, ['limit' => 2, 'start_id' => $summary['last_id']]);
check('3 the last batch completes the set', count($m->activities), 5);
check('3 the last cursor', $summary['last_id'], 5);
check('3 the finished run read one resource', $summary['scanned'], 1);
check('3 the finished run created the last resource', $summary['created'], 1);
check('3 the finished run skipped nothing', $summary['skipped_existing'], 0);

echo "--- 4. the TV opt-out ---\n";

$m = makeEnv();
$m->services->get('activitypub')->ensureSiteActor();
addResource($m, 1);
$excluded = addResource($m, 2);
$excluded->tv = '1';
$unchecked = addResource($m, 3);
$unchecked->tv = '0';
$off = addResource($m, 4);
$off->tv = '';
$summary = backfill($m);
check('4 the excluded resource is skipped', $summary['skipped_excluded'], 1);
check('4 the excluded resource has no row', array_map(fn($r) => $r->get('resource'), $m->activities), [1, 3, 4]);
check('4 the run continues', $summary['created'], 3);
// the excluded TV migrated into ap_resource on the pass over it
check('4 the exclusion is stored in ap_resource', (int)($m->resourceData[2]->get('exclude') ?? 0), 1);
check('4 the other resources need no row', count($m->resourceData), 1);

// include_excluded ignores the TV
$m = makeEnv();
$m->services->get('activitypub')->ensureSiteActor();
addResource($m, 1);
$excluded = addResource($m, 2);
$excluded->tv = '1';
$summary = backfill($m, ['include_excluded' => true]);
check('4 include_excluded skips nothing', $summary['skipped_excluded'], 0);
check('4 include_excluded creates the row', count($m->activities), 2);

echo "--- 5. an idempotent re-run ---\n";

$m = makeEnv();
$m->services->get('activitypub')->ensureSiteActor();
addResource($m, 1);
addResource($m, 2);
$summary = backfill($m);
check('5 the first run creates the rows', count($m->activities), 2);
$summary = backfill($m);
check('5 the second run creates nothing', $summary['created'], 0);
check('5 the second run skips the existing rows', $summary['skipped_existing'], 2);
check('5 the second run reads the resources', $summary['scanned'], 2);
check('5 no duplicate rows', count($m->activities), 2);
check('5 the cursor still advances', $summary['last_id'], 2);

echo "--- 6. the dry run ---\n";

$m = makeEnv();
$m->services->get('activitypub')->ensureSiteActor();
addResource($m, 1);
addResource($m, 2);
$summary = backfill($m, ['dry_run' => true]);
check('6 the dry run writes nothing', count($m->activities), 0);
check('6 the dry run creates nothing', $summary['created'], 0);
check('6 the dry run reports what it would create', $summary['would_create'], 2);
check('6 the dry run flag', $summary['dry_run'], true);
check('6 the dry run reads the resources', $summary['scanned'], 2);
check('6 the dry run names the resources', $summary['details'], [
    ['id' => 1, 'pagetitle' => 'P1'],
    ['id' => 2, 'pagetitle' => 'P2'],
]);
check('6 the dry run delivers nothing', count($recorder->deliveries), 0);

// a dry run after a real run skips the existing rows
backfill($m);
check('6 the real run created the rows', count($m->activities), 2);
$summary = backfill($m, ['dry_run' => true]);
check('6 the dry run skips the existing rows', $summary['skipped_existing'], 2);
check('6 the dry run would create nothing', $summary['would_create'], 0);

echo "--- 7. the attribution branches ---\n";

// site
$m = makeEnv('site');
$siteActor = $m->services->get('activitypub')->ensureSiteActor();
addResource($m, 1, ['createdby' => 2]);
$summary = backfill($m);
check('7 site owns the row', $m->activities[0]->get('actor'), $siteActor->get('id'));
check('7 site creates the row', $summary['created'], 1);

// author
$m = makeEnv('author');
$authorActor = $m->services->get('activitypub')->ensureUserActor($m->users[1]);
addResource($m, 1, ['createdby' => 2]);
$summary = backfill($m);
check('7 the author owns the row', $m->activities[0]->get('actor'), $authorActor->get('id'));
check('7 the author username', $authorActor->get('username'), 'jane');

// author without an author
$m = makeEnv('author');
addResource($m, 1, ['createdby' => 999]);
$summary = backfill($m);
check('7 a missing author skips the resource', $summary['skipped_no_actor'], 1);
check('7 a missing author creates no row', count($m->activities), 0);
check('7 a missing author is counted', $summary['created'], 0);

// author_with_fallback
$m = makeEnv('author_with_fallback');
$authorActor = $m->services->get('activitypub')->ensureUserActor($m->users[1]);
addResource($m, 1, ['createdby' => 2]);
$summary = backfill($m);
check('7 the fallback uses the author', $m->activities[0]->get('actor'), $authorActor->get('id'));

$m = makeEnv('author_with_fallback');
$siteActor = $m->services->get('activitypub')->ensureSiteActor();
addResource($m, 1, ['createdby' => 999]);
$summary = backfill($m);
check('7 the fallback uses the site actor', $m->activities[0]->get('actor'), $siteActor->get('id'));
check('7 the fallback creates the row', $summary['created'], 1);

// the actor option overrides the attribution
$m = makeEnv('site');
$siteActor = $m->services->get('activitypub')->ensureSiteActor();
$otherActor = $m->services->get('activitypub')->ensureUserActor($m->users[1]);
addResource($m, 1, ['createdby' => 2]);
$summary = backfill($m, ['actor' => $otherActor->get('id')]);
check('7 the actor option wins', $m->activities[0]->get('actor'), $otherActor->get('id'));

// an unknown actor id is reported
$m = makeEnv('site');
$m->services->get('activitypub')->ensureSiteActor();
addResource($m, 1);
$summary = backfill($m, ['actor' => 4242]);
check('7 an unknown actor creates nothing', $summary['created'], 0);
check('7 an unknown actor is reported', count($summary['errors']), 1);

echo "--- 8. the delivery ---\n";

$m = makeEnv();
$m->services->get('activitypub')->ensureSiteActor();
addResource($m, 1);
addResource($m, 2);
$summary = backfill($m);
check('8 no delivery without the option', count($recorder->deliveries), 0);
check('8 the rows are created anyway', $summary['created'], 2);

$m = makeEnv();
$m->services->get('activitypub')->ensureSiteActor();
addResource($m, 1);
addResource($m, 2);
$summary = backfill($m, ['deliver' => true]);
check('8 one delivery per created row', count($recorder->deliveries), 2);
check('8 the deliveries carry the resources', array_map(fn($d) => $d['resource'], $recorder->deliveries), [1, 2]);
check('8 the run still creates the rows', $summary['created'], 2);

// the skipped rows are not delivered
$m = makeEnv();
$m->services->get('activitypub')->ensureSiteActor();
addResource($m, 1);
$excluded = addResource($m, 2);
$excluded->tv = '1';
$summary = backfill($m, ['deliver' => true]);
check('8 the excluded resource is not delivered', count($recorder->deliveries), 1);

echo "--- 9. a failing resource ---\n";

$m = makeEnv();
$m->services->get('activitypub')->ensureSiteActor();
addResource($m, 1);
addResource($m, 2);
addResource($m, 3);
$m->unsaveable = [2];
$summary = backfill($m);
check('9 the failing resource is counted', $summary['failed'], 1);
check('9 the other resources are created', $summary['created'], 2);
check('9 the run continues after the failure', count($m->activities), 2);
check('9 the failure is reported', count($summary['errors']), 1);
check('9 the cursor is the last id', $summary['last_id'], 3);

echo "--- 10. the plugin and the backfill write the same row ---\n";

$pluginEnv = makeEnv();
$pluginEnv->services->get('activitypub')->ensureSiteActor();
$pluginEnv->event->name = 'OnDocPublished';
runPluginEvent($pluginEnv, ['id' => 42, 'docid' => 42, 'resource' => new FakeResource(['id' => 42, 'createdby' => 1])]);
check('10 the plugin wrote a row', count($pluginEnv->activities), 1);

$backfillEnv = makeEnv();
$backfillEnv->services->get('activitypub')->ensureSiteActor();
addResource($backfillEnv, 42, ['createdby' => 1]);
backfill($backfillEnv);
check('10 the backfill wrote a row', count($backfillEnv->activities), 1);

check('10 the rows are identical', rowFields($backfillEnv->activities[0]), rowFields($pluginEnv->activities[0]));
check('10 the owners are identical', json_decode($backfillEnv->activities[0]->get('cc'), true), json_decode($pluginEnv->activities[0]->get('cc'), true));

// the base_path setting builds the same owner in both
$pluginEnv = makeEnv();
$pluginEnv->config['activitypub.base_path'] = 'fed';
$pluginEnv->services->get('activitypub')->ensureSiteActor();
$pluginEnv->event->name = 'OnDocPublished';
runPluginEvent($pluginEnv, ['id' => 42, 'docid' => 42, 'resource' => new FakeResource(['id' => 42, 'createdby' => 1])]);

$backfillEnv = makeEnv();
$backfillEnv->config['activitypub.base_path'] = 'fed';
$backfillEnv->services->get('activitypub')->ensureSiteActor();
addResource($backfillEnv, 42, ['createdby' => 1]);
backfill($backfillEnv);
check('10 the base path owner is identical', json_decode($backfillEnv->activities[0]->get('cc'), true), json_decode($pluginEnv->activities[0]->get('cc'), true));
check('10 the base path owner', json_decode($backfillEnv->activities[0]->get('cc'), true), ['https://social.mysite.tld/fed/users/site-admin/followers']);

echo "--- 11. the summary line and the table guard ---\n";

$m = makeEnv();
$m->services->get('activitypub')->ensureSiteActor();
addResource($m, 1);
$summary = backfill($m, ['dry_run' => true]);
check('11 the summary line of a dry run', Backfill::summaryLine($summary), 'Dry run · site_url: https://social.mysite.tld · Scanned 1 · created 0 · would create 1 · skipped_existing 0 · skipped_excluded 0 · skipped_template 0 · skipped_no_actor 0 · failed 0 · next cursor: 1');

$m = makeEnv();
$m->services->get('activitypub')->ensureSiteActor();
addResource($m, 1);
addResource($m, 2);
$summary = backfill($m);
check('11 the summary line', Backfill::summaryLine($summary), 'site_url: https://social.mysite.tld · Scanned 2 · created 2 · skipped_existing 0 · skipped_excluded 0 · skipped_template 0 · skipped_no_actor 0 · failed 0 · next cursor: 2');

// the tables do not exist yet: the run is a no-op
$m = makeEnv();
$m->services->get('activitypub')->ensureSiteActor();
addResource($m, 1);
$m->pdo = new FakePdo([]);
$summary = backfill($m);
check('11 without the tables nothing is read', $summary['scanned'], 0);
check('11 without the tables nothing is created', $summary['created'], 0);
check('11 without the tables the run is reported', count($summary['errors']), 1);

echo "--- 12. the snippet ---\n";

$m = makeEnv();
$m->services->get('activitypub')->ensureSiteActor();
addResource($m, 1);
addResource($m, 2);
$out = runSnippet($m, ['dry_run' => 1]);
check('12 the snippet reports the dry run', $out, 'Dry run · site_url: https://social.mysite.tld · Scanned 2 · created 0 · would create 2 · skipped_existing 0 · skipped_excluded 0 · skipped_template 0 · skipped_no_actor 0 · failed 0 · next cursor: 2');
check('12 the snippet writes nothing', count($m->activities), 0);

$m = makeEnv();
$m->services->get('activitypub')->ensureSiteActor();
addResource($m, 1);
addResource($m, 2);
$out = runSnippet($m, ['dry_run' => 0, 'limit' => 1]);
check('12 the snippet honours the limit', $out, 'site_url: https://social.mysite.tld · Scanned 1 · created 1 · skipped_existing 0 · skipped_excluded 0 · skipped_template 0 · skipped_no_actor 0 · failed 0 · next cursor: 1');
check('12 the snippet writes the row', count($m->activities), 1);

// the dry run is the default of the snippet
$m = makeEnv();
$m->services->get('activitypub')->ensureSiteActor();
addResource($m, 1);
runSnippet($m);
check('12 the snippet defaults to a dry run', count($m->activities), 0);

echo $fail === 0 ? "\nALL CHECKS PASSED\n" : "\n{$fail} CHECK(S) FAILED\n";
exit($fail === 0 ? 0 : 1);

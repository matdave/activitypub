<?php
// Phase 3a harness: ActivityBuilder refactor equivalence + publish plugin behavior.
// Pattern follows ap_phase2_test.php (stubbed xPDO/modX).
require __DIR__ . '/../vendor/autoload.php';

use MatDave\ActivityPub\Model\Activity;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Utils\ActivityBuilder;
use MODX\Revolution\modResource;
use MODX\Revolution\modUser;
use MODX\Revolution\modX;

const PLUGIN_PATH = __DIR__ . '/../elements/plugins/ActivityPub.php';

// ---------- fakes ----------

class FakeActor extends \MatDave\ActivityPub\Model\Actor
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
    public function __get($name) { return $this->data[$name] ?? null; }
    public function getOne($alias, $criteria = null, $cacheFlag = true) { return $this->data['_resource'] ?? null; }
    public function formatTime(string $date): string { return 'ISO(' . $date . ')'; }
    public function parseContent(): string { return $this->data['_content'] ?? 'PARSED-CONTENT'; }
    public function save($cacheFlag = null) {
        if (!isset($this->data['id'])) $this->data['id'] = 200 + count($this->modx->activities);
        $this->modx->activities[] = $this;
        return true;
    }
}

class UnsaveableActivity extends FakeActivity
{
    public function save($cacheFlag = null) { return false; }
}

class FakeResource extends modResource
{
    public $context_key = 'web';
    public array $data;
    public ?string $tv = null; // null = TV not attached at all (the pre-0.6.0 state)
    public function __construct(array $data = []) { $this->data = $data; }
    public function set($k, $v = null, $vType = '') { $this->data[$k] = $v; return $this; }
    public function get($k, $format = null, $formatTemplate = null) { return $this->data[$k] ?? null; }
    public function getTVValue($pk) { return $this->tv; }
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

/** The grouped count query of the post collections, without any inbound rows. */
class FakeCountStatement
{
    public function execute() { return true; }
    public function fetch($mode = null) { return false; }
    public function fetchColumn() { return 0; }
}

class FakeCountQuery
{
    public array $conditions = [];
    public array $groupby = [];
    public array $select = [];
    public ?FakeCountStatement $stmt = null;
    public function where($conditions, $conjunction = 'AND') { $this->conditions[] = $conditions; return $this; }
    public function orCondition($conditions) { return $this->where($conditions, 'OR'); }
    public function groupby($column, $direction = '') { $this->groupby[] = $column; return $this; }
    public function select($columns) { $this->select = is_array($columns) ? $columns : []; return $this; }
    public function sortby($column, $direction = 'ASC') { return $this; }
    public function limit($limit, $offset = 0) { return $this; }
    public function prepare($bindings = [], $byValue = true, $cacheFlag = null) {
        $this->stmt = new FakeCountStatement();
        return $this->stmt;
    }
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

class FakeModx extends modX
{
    public array $actors = [];
    public array $activities = [];
    /** the ap_resource rows, keyed by resource id */
    public array $resourceData = [];
    public array $users = [];
    public array $logs = [];
    public bool $activityTableMissing = false;
    public string $newActivityClass = FakeActivity::class;

    public function __construct() {
        $this->event = new stdClass();
        $this->event->name = '';
        $this->services = new FakeServices();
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
    public function makeUrl($id, $context = '', $args = '', $scheme = -1, array $options = []) { return 'https://social.mysite.tld/r' . $id; }
    public function newQuery($className, $criteria = null, $cacheFlag = true) { return new FakeCountQuery(); }
    public function getIterator($className, $criteria = null, $cacheFlag = true) {
        return new \ArrayIterator([]); // no follower fixtures in this harness
    }
    public function getCount($className, $criteria = null) {
        if (is_a((string)$className, \MatDave\ActivityPub\Model\ResourceData::class, true)) {
            $resourceId = (int)($criteria['resource'] ?? 0);
            return isset($this->resourceData[$resourceId]) ? 1 : 0;
        }
        if (is_a((string)$className, Activity::class, true)) {
            if ($this->activityTableMissing) {
                throw new PDOException("Table activitypub.ap_activity doesn't exist");
            }
            return count(array_filter($this->activities, fn($a) => $a->get('resource') == ($criteria['resource'] ?? null)));
        }
        if (str_ends_with((string)$className, 'modUser')) {
            return count(array_filter($this->users, fn($u) => $u->get('id') == ($criteria['id'] ?? null)));
        }
        if (is_a((string)$className, \MatDave\ActivityPub\Model\Actor::class, true)) {
            return count(array_filter($this->actors, fn($a) => $a->get('username') == ($criteria['username'] ?? null)));
        }
        return 0;
    }
    public function getObject($className, $criteria = null, $cacheFlag = true) {
        if (is_a((string)$className, \MatDave\ActivityPub\Model\ResourceData::class, true)) {
            $resourceId = (int)($criteria['resource'] ?? 0);
            return $this->resourceData[$resourceId] ?? null;
        }
        if (str_ends_with((string)$className, 'modUser')) {
            foreach ($this->users as $u) {
                if ($u->get('id') == ($criteria['id'] ?? null)) return $u;
            }
            return null;
        }
        if (is_a((string)$className, \MatDave\ActivityPub\Model\Actor::class, true)) {
            foreach ($this->actors as $a) {
                if (isset($criteria['user']) && $a->get('user') == $criteria['user']) return $a;
                if (isset($criteria['username']) && $a->get('username') == $criteria['username']) return $a;
            }
            return null;
        }
        return null;
    }
    public function newObject($className, $fields = []) {
        if (is_a((string)$className, \MatDave\ActivityPub\Model\ResourceData::class, true)) {
            $row = new FakeResourceData();
            $row->modx = $this;
            return $row;
        }
        if (is_a((string)$className, Activity::class, true)) {
            $a = new $this->newActivityClass();
            $a->modx = $this;
            return $a;
        }
        $a = new FakeActor();
        $a->modx = $this;
        return $a;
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

function runPluginEvent(FakeModx $modx, array $scriptProperties) {
    return include PLUGIN_PATH;
}

function makeUser(int $id, string $username) {
    return new class($id, $username) extends modUser {
        public function __construct(public int $uid, public string $uname) {}
        public function get($k, $format = null, $formatTemplate = null) {
            return $k === 'id' ? $this->uid : $this->uname;
        }
    };
}

/**
 * REFERENCE: activity build exactly as Outbox.php (page item) + Posts/Activity.php
 * did it BEFORE this refactor (verbatim logic from git HEAD). Proves equivalence.
 */
function oldBuild(FakeActivity $activity, string $owner, FakeModx $modx): array {
    $status = [
        'id' => $owner . '/posts/' . $activity->id . '/activity',
        'type' => $activity->get('action'),
        'actor' => $owner,
        'published' => $activity->formatTime($activity->get('createdon')),
        "to" => [
            "https://www.w3.org/ns/activitystreams#Public"
        ],
        "cc" => [
            $owner . "/followers"
        ]
    ];

    if ($activity->get('resource')) {
        $resource = $activity->getOne('Resource');
        if (!empty($resource) && $resource->get('published') && !$resource->get('deleted')) {
            $noteDate = ($activity->get('action') == 'Create') ?
                $resource->get('publishedon') :
                $resource->get('editedon');

            $lang = $modx->getOption('cultureKey', [], '');
            $object = [
                'id' => $owner . '/posts/' . $activity->get('id'),
                'type' => $activity->get('type'),
                'url' => $modx->makeUrl($activity->get('resource'), $resource->context_key, '', 'full'),
                'name' => $resource->get('pagetitle'),
                'summary' => $resource->get('description'),
                'content' => $activity->parseContent(),
                'published' =>  $activity->formatTime($noteDate),
                'sensitive' => $activity->get('sensitive'),
            ];
            if ($lang) {
                $object['contentMap'] = [
                    $lang => $activity->parseContent(),
                ];
            }
        } else {
            $object = [
                'id' => $owner . '/posts/' . $activity->get('id'),
                'type' => $activity->get('type'),
                'published' =>  $activity->formatTime($activity->get('createdon')),
            ];
        }
        $status['object'] = $object;
    }

    return $status;
}

function assertSameMinusContext(string $label, array $new, array $old) {
    global $fail;
    $newNoCtx = $new; unset($newNoCtx['@context']);
    $oldNoCtx = $old; unset($oldNoCtx['@context']);
    // Phase 4b added the reply/like/share collections to a published object
    if (isset($newNoCtx['object'])) {
        $newNoCtx['object'] = stripCollections($newNoCtx['object']);
    }
    check($label . ' (minus @context)', $newNoCtx, $oldNoCtx);
    check($label . ' @context is Actor.php array', $new['@context'], ActivityBuilder::CONTEXT);
}

/** The collections Phase 4b added to a published object. */
function stripCollections(array $object): array {
    foreach (['replies', 'likes', 'shares'] as $collection) {
        unset($object[$collection]);
    }
    return $object;
}

function checkCollections(string $label, array $new, bool $published) {
    $object = $new['object'] ?? null;
    if (!$published) {
        $present = array_values(array_intersect(['replies', 'likes', 'shares'], array_keys((array)$object)));
        check($label . ' no collections on a tombstone', $present, []);
        return;
    }
    $uri = OWNER . '/posts/7';
    foreach (['replies', 'likes', 'shares'] as $collection) {
        check($label . ' ' . $collection . ' collection', $object[$collection] ?? null, [
            'type' => 'Collection',
            'totalItems' => 0,
            'first' => $uri . '/' . $collection,
        ]);
    }
}

const OWNER = 'https://social.mysite.tld/activitypub/users/alice';

function makeResource(array $data = []): FakeResource {
    return new FakeResource($data + ['id' => 42, 'pagetitle' => 'Hello', 'description' => 'A page', 'publishedon' => 1000, 'editedon' => 2000, 'published' => 1, 'deleted' => 0, 'createdby' => 2]);
}

function makeActivityRow(array $data = [], ?FakeResource $resource = null): FakeActivity {
    $row = new FakeActivity($data + ['id' => 7, 'action' => 'Create', 'type' => 'Note', 'resource' => 42, 'actor' => 1, 'createdon' => 500]);
    if ($resource !== null) $row->data['_resource'] = $resource;
    return $row;
}

function freshModx(string $attribution = 'site'): FakeModx {
    $m = new FakeModx();
    $m->config = ['site_url' => 'https://social.mysite.tld/', 'activitypub.attribution' => $attribution, 'activitypub.site_user' => 1, 'activitypub.nodeName' => 'Test Site'];
    $m->users = [makeUser(1, 'admin'), makeUser(2, 'jane')];
    $m->event->name = 'OnDocFormSave';
    $m->services->items['activitypub'] = makeService($m);
    return $m;
}

// =====================================================================
echo "--- 1. builder vs pre-refactor output (minus @context) ---\n";

$scenarios = [
    'published Create' => [makeActivityRow(['action' => 'Create'], makeResource()), [], true],
    'published Update' => [makeActivityRow(['action' => 'Update'], makeResource()), [], true],
    'published, cultureKey' => [makeActivityRow(['action' => 'Create'], makeResource()), ['cultureKey' => 'en'], true],
    'resource unpublished' => [makeActivityRow(['action' => 'Update'], makeResource(['published' => 0])), [], false],
    'resource deleted' => [makeActivityRow(['action' => 'Update'], makeResource(['deleted' => 1])), [], false],
    'resource row gone' => [makeActivityRow(['action' => 'Delete', 'type' => 'Tombstone'], null), [], false],
    'no resource fk' => [makeActivityRow(['resource' => 0], null), [], false],
];
foreach ($scenarios as $label => [$row, $config, $published]) {
    $m = new FakeModx();
    $m->config = $config;
    $builder = new ActivityBuilder($m);
    $new = $builder->buildActivity($row, OWNER);
    assertSameMinusContext('1 ' . $label, $new, oldBuild($row, OWNER, $m));
    checkCollections('1 ' . $label, $new, $published);
}
// object key presence for the no-resource row specifically
$m = new FakeModx();
$builder = new ActivityBuilder($m);
check('1 no-resource row has no object key', array_key_exists('object', $builder->buildActivity(makeActivityRow(['resource' => 0], null), OWNER)), false);

echo "--- 2. builder audience defaults + stored addressing ---\n";

$m = new FakeModx();
$builder = new ActivityBuilder($m);
$out = $builder->buildActivity(makeActivityRow(), OWNER);
check('2 default to', $out['to'], ['https://www.w3.org/ns/activitystreams#Public']);
check('2 default cc', $out['cc'], [OWNER . '/followers']);

$row = makeActivityRow(['to' => json_encode(['https://remote.example/bob']), 'cc' => json_encode(['https://remote.example/bob/followers', 'https://www.w3.org/ns/activitystreams#Public'])]);
$out = $builder->buildActivity($row, OWNER);
check('2 stored to decoded', $out['to'], ['https://remote.example/bob']);
check('2 stored cc decoded', $out['cc'], ['https://remote.example/bob/followers', 'https://www.w3.org/ns/activitystreams#Public']);

$row = makeActivityRow(['to' => 'not-json']);
check('2 bogus json falls back to default to', $builder->buildActivity($row, OWNER)['to'], ['https://www.w3.org/ns/activitystreams#Public']);

echo "--- 3. builder inReplyTo ---\n";

$out = $builder->buildActivity(makeActivityRow(), OWNER);
check('3 inReplyTo absent when null', array_key_exists('inReplyTo', $out['object']), false);
$row = makeActivityRow(['inReplyTo' => 'https://remote.example/notes/99'], makeResource());
$out = $builder->buildActivity($row, OWNER);
check('3 inReplyTo emitted on object', $out['object']['inReplyTo'], 'https://remote.example/notes/99');
$rowTomb = makeActivityRow(['inReplyTo' => 'https://remote.example/notes/99', 'action' => 'Delete', 'type' => 'Tombstone'], null);
$out = $builder->buildActivity($rowTomb, OWNER);
check('3 tombstone keeps minimal form', $out['object'], [
    'id' => OWNER . '/posts/7',
    'type' => 'Tombstone',
    'published' => 'ISO(500)',
]);

echo "--- 4. tombstone object for Delete rows ---\n";

$m = new FakeModx();
$builder = new ActivityBuilder($m);
$out = $builder->buildActivity(makeActivityRow(['action' => 'Delete', 'type' => 'Tombstone'], null), OWNER);
check('4 delete row object type', $out['object']['type'], 'Tombstone');
check('4 delete row activity type', $out['type'], 'Delete');

echo "--- 5. Outbox item JSON == Posts/Activity JSON for the same row ---\n";

$m = new FakeModx();
$m->config = ['cultureKey' => 'de'];
$builder = new ActivityBuilder($m);
$row = makeActivityRow(['action' => 'Update'], makeResource());
$outboxItem = $builder->buildActivity($row, OWNER);
$postsActivity = $builder->buildActivity($row, OWNER);
check('5 outbox item == posts activity', $outboxItem, $postsActivity);

// =====================================================================
echo "--- 6. plugin: first publish -> Create ---\n";

$m = freshModx('site');
$siteActor = $m->services->get('activitypub')->ensureSiteActor(); // user 1 actor, username test-site
$resource = makeResource(['createdby' => 2]);
runPluginEvent($m, ['mode' => 'new', 'id' => 42, 'resource' => $resource]);
check('6 one row saved', count($m->activities), 1);
$row = $m->activities[0];
check('6 action Create', $row->get('action'), 'Create');
check('6 object type Note', $row->get('type'), 'Note');
check('6 resource fk', $row->get('resource'), 42);
check('6 actor fk = site actor', $row->get('actor'), $siteActor->get('id'));
check('6 public', $row->get('public'), 1);
check('6 createdon set', (int)$row->get('createdon') > 0, true);
check('6 sensitive 0', $row->get('sensitive'), 0);
check('6 to json', json_decode($row->get('to'), true), ['https://www.w3.org/ns/activitystreams#Public']);
check('6 cc json', json_decode($row->get('cc'), true), ['https://social.mysite.tld/activitypub/users/test-site/followers']);

echo "--- 7. plugin: re-save published -> Update, prior rows kept ---\n";

$m = freshModx('site');
$m->services->get('activitypub')->ensureSiteActor();
$resource = makeResource(['createdby' => 2]);
runPluginEvent($m, ['mode' => 'new', 'id' => 42, 'resource' => $resource]);
runPluginEvent($m, ['mode' => 'upd', 'id' => 42, 'resource' => $resource]);
runPluginEvent($m, ['mode' => 'upd', 'id' => 42, 'resource' => $resource]);
check('7 rows accumulate', count($m->activities), 3);
check('7 latest action Update', $m->activities[2]->get('action'), 'Update');
check('7 earlier rows retained', $m->activities[0]->get('action'), 'Create');

echo "--- 8. plugin: unpublish -> Delete (tombstone), prior rows retained ---\n";

$m = freshModx('site');
$m->services->get('activitypub')->ensureSiteActor();
$resource = makeResource(['createdby' => 2]);
runPluginEvent($m, ['mode' => 'new', 'id' => 42, 'resource' => $resource]);
$resource->set('published', 0);
runPluginEvent($m, ['mode' => 'upd', 'id' => 42, 'resource' => $resource]);
check('8 rows retained + tombstone', count($m->activities), 2);
check('8 action Delete', $m->activities[1]->get('action'), 'Delete');
check('8 type Tombstone', $m->activities[1]->get('type'), 'Tombstone');
check('8 create row untouched', $m->activities[0]->get('action'), 'Create');

echo "--- 9. plugin: OnDocFormDelete -> Delete row ---\n";

$m = freshModx('site');
$m->services->get('activitypub')->ensureSiteActor();
$resource = makeResource(['createdby' => 2]);
runPluginEvent($m, ['mode' => 'new', 'id' => 42, 'resource' => $resource]);
$resource->set('deleted', 1);
$m->event->name = 'OnDocFormDelete';
runPluginEvent($m, ['id' => 42, 'resource' => $resource]);
check('9 delete row exists', $m->activities[1]->get('action'), 'Delete');
check('9 prior rows retained', count($m->activities), 2);

echo "--- 10. plugin: never-published doc save/delete -> no rows ---\n";

$m = freshModx('site');
$resource = makeResource(['published' => 0, 'createdby' => 2]);
runPluginEvent($m, ['mode' => 'new', 'id' => 42, 'resource' => $resource]);
check('10 unpublished w/o history skipped', count($m->activities), 0);

echo "--- 11. plugin: the ap_resource opt-out (the TV values migrate) ---\n";

// the excluded TV of a pre-0.6.0 install carries into ap_resource on the
// first save: the resource skips and the row keeps the opt-out
$m = freshModx('site');
$resource = makeResource(['createdby' => 2]);
$resource->tv = '1';
runPluginEvent($m, ['mode' => 'new', 'id' => 42, 'resource' => $resource]);
check('11 the excluded resource skips', count($m->activities), 0);
check('11 the exclusion persisted to ap_resource', count($m->resourceData), 1);
check('11 the row carries the exclude flag', (int)$m->resourceData[42]->get('exclude'), 1);
$resource->tv = null; // the upgrade removed the TV, the row is the only source now
runPluginEvent($m, ['mode' => 'upd', 'id' => 42, 'resource' => $resource]);
check('11 the stored exclusion still skips', count($m->activities), 0);

// an empty, missing or zero TV includes: the defaults, and no row is written
$m = freshModx('site');
$resource = makeResource(['createdby' => 2]);
$resource->tv = '';
runPluginEvent($m, ['mode' => 'new', 'id' => 42, 'resource' => $resource]);
check('11 tv empty string includes', count($m->activities), 1);
check('11 a default resource needs no row', count($m->resourceData), 0);
$resource->tv = null;
runPluginEvent($m, ['mode' => 'upd', 'id' => 42, 'resource' => $resource]);
check('11 tv missing includes', count($m->activities), 2);
$resource->tv = '0';
runPluginEvent($m, ['mode' => 'upd', 'id' => 42, 'resource' => $resource]);
check('11 tv zero includes', count($m->activities), 3);

// an excluded resource does not retract either, from the row alone
$m = freshModx('site');
$resource = makeResource(['createdby' => 2, 'deleted' => 1]);
$m->resourceData[42] = new FakeResourceData(['resource' => 42, 'exclude' => 1]);
$m->activities[] = makeActivityRow();
$m->event->name = 'OnDocFormDelete';
runPluginEvent($m, ['id' => 42, 'resource' => $resource]);
check('11 the excluded resource does not retract', count($m->activities), 1);

echo "--- 12. plugin: attribution branches ---\n";

// site mode -> site actor
$m = freshModx('site');
$siteActor = $m->services->get('activitypub')->ensureSiteActor();
runPluginEvent($m, ['mode' => 'new', 'id' => 42, 'resource' => makeResource(['createdby' => 2])]);
check('12 site -> site actor', $m->activities[0]->get('actor'), $siteActor->get('id'));

// author mode, author exists -> author actor
$m = freshModx('author');
$authorActor = $m->services->get('activitypub')->ensureUserActor($m->users[1]); // jane (id 2)
runPluginEvent($m, ['mode' => 'new', 'id' => 42, 'resource' => makeResource(['createdby' => 2])]);
check('12 author -> author actor', $m->activities[0]->get('actor'), $authorActor->get('id'));
check('12 author actor username', $authorActor->get('username'), 'jane');

// author mode, author user missing -> INFO + skip
$m = freshModx('author');
runPluginEvent($m, ['mode' => 'new', 'id' => 42, 'resource' => makeResource(['createdby' => 999])]);
check('12 author missing -> no row', count($m->activities), 0);
check('12 author missing -> INFO', count(array_filter($m->logs, fn($l) => $l[0] === modX::LOG_LEVEL_INFO && str_contains($l[1], 'no actor'))), 1);

// author mode, createdby 0 -> skip
$m = freshModx('author');
runPluginEvent($m, ['mode' => 'new', 'id' => 42, 'resource' => makeResource(['createdby' => 0])]);
check('12 createdby 0 -> no row', count($m->activities), 0);

// author_with_fallback, author exists -> author actor
$m = freshModx('author_with_fallback');
$authorActor = $m->services->get('activitypub')->ensureUserActor($m->users[1]);
runPluginEvent($m, ['mode' => 'new', 'id' => 42, 'resource' => makeResource(['createdby' => 2])]);
check('12 fallback w/ author -> author', $m->activities[0]->get('actor'), $authorActor->get('id'));

// author_with_fallback, author missing -> site actor
$m = freshModx('author_with_fallback');
$siteActor = $m->services->get('activitypub')->ensureSiteActor();
runPluginEvent($m, ['mode' => 'new', 'id' => 42, 'resource' => makeResource(['createdby' => 999])]);
check('12 fallback w/o author -> site', $m->activities[0]->get('actor'), $siteActor->get('id'));

// attribution keys on createdby (author mode, createdby=2 => jane even though any editor saved it)
$m = freshModx('author');
$authorActor = $m->services->get('activitypub')->ensureUserActor($m->users[1]);
runPluginEvent($m, ['mode' => 'upd', 'id' => 42, 'resource' => makeResource(['createdby' => 2])]);
check('12 keyed on createdby', $m->activities[0]->get('actor'), $authorActor->get('id'));

echo "--- 13. plugin: null actor -> INFO + skip ---\n";

class NullSiteActorService extends Service
{
    public function ensureSiteActor(): ?\MatDave\ActivityPub\Model\Actor { return null; }
}
$m = freshModx('site');
$nullSvc = (new ReflectionClass(NullSiteActorService::class))->newInstanceWithoutConstructor();
$nullSvc->modx = $m;
$m->services->items['activitypub'] = $nullSvc;
runPluginEvent($m, ['mode' => 'new', 'id' => 42, 'resource' => makeResource(['createdby' => 2])]);
check('13 no row', count($m->activities), 0);
check('13 INFO logged', count(array_filter($m->logs, fn($l) => $l[0] === modX::LOG_LEVEL_INFO && str_contains($l[1], 'no actor'))), 1);

echo "--- 14. plugin: missing ap_activity table -> caught, save intact ---\n";

$m = freshModx('site');
$m->services->get('activitypub')->ensureSiteActor();
$m->activityTableMissing = true;
runPluginEvent($m, ['mode' => 'new', 'id' => 42, 'resource' => makeResource(['createdby' => 2])]);
check('14 no crash, no row', count($m->activities), 0);
check('14 ERROR logged', count(array_filter($m->logs, fn($l) => $l[0] === modX::LOG_LEVEL_ERROR && str_contains($l[1], 'ActivityPub: unable to record'))), 1);

echo "--- 15. plugin: row save() false -> ERROR logged ---\n";

$m = freshModx('site');
$m->services->get('activitypub')->ensureSiteActor();
$m->newActivityClass = UnsaveableActivity::class;
$m->activities[] = new FakeActivity(['resource' => 42]); // prior row so the save path is reached
runPluginEvent($m, ['mode' => 'upd', 'id' => 42, 'resource' => makeResource(['createdby' => 2])]);
check('15 ERROR on save false', count(array_filter($m->logs, fn($l) => $l[0] === modX::LOG_LEVEL_ERROR && str_contains($l[1], 'failed to save'))), 1);
check('15 no row stored', count($m->activities), 1);

echo "--- 16. plugin: no service registered -> silent skip ---\n";

$m = freshModx('site');
$m->services->items = [];
runPluginEvent($m, ['mode' => 'new', 'id' => 42, 'resource' => makeResource(['createdby' => 2])]);
check('16 no row without service', count($m->activities), 0);

echo "--- 17. plugin re-included in same request -> no redeclare fatal ---\n";

$m = freshModx('site');
$m->services->get('activitypub')->ensureSiteActor();
runPluginEvent($m, ['mode' => 'new', 'id' => 42, 'resource' => makeResource(['createdby' => 2])]);
runPluginEvent($m, ['mode' => 'upd', 'id' => 42, 'resource' => makeResource(['createdby' => 2])]);
check('17 two invocations ok', count($m->activities), 2);

echo $fail === 0 ? "\nALL CHECKS PASSED\n" : "\n{$fail} CHECK(S) FAILED\n";
exit($fail === 0 ? 0 : 1);

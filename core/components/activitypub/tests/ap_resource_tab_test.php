<?php
// Harness: the ActivityPub resource tab (part 1 of the tab feature).
//
// Covers the OnDocFormPrerender injection of the tab — the gating matrix
// (new resource, missing resource, no service, tables not ready, TV
// excluded, template filtered) and the artifacts the allowed case injects
// (the manager scripts with the ?lit cache buster, the config JSON, the tab
// skeleton) — plus the save side: the audience/hashtags persistence of the
// tab POST, the audience fallback chain (post > TV > public), the
// TV-missing install (one warning, the save proceeds), and the audience
// addressing matrix of Service::audienceFor()/createActivityRow() with the
// placeholder-base branches. The backfill keeps the public default, the
// builder merges the hashtags TV with the content-parsed tags (byte
// identical when the TV is empty), the Outbox excludes followers-only rows
// and _build/gpm.yaml carries conforming unattached TVs.
//
// Patterns follow ap_template_filter_test.php (the plugin events, the
// RecordingDelivery seam, the fakes), ap_phase3b_test.php (the builder
// fakes) and ap_element_naming_test.php (the YAML subset reader).
require __DIR__ . '/../vendor/autoload.php';

use MatDave\ActivityPub\Api\Configuration;
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Outbox;
use MatDave\ActivityPub\Model\Activity;
use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Utils\ActivityBuilder;
use MatDave\ActivityPub\Utils\Backfill;
use MatDave\ActivityPub\Utils\Delivery;
use MODX\Revolution\modResource;
use MODX\Revolution\modSystemEvent;
use MODX\Revolution\modUser;
use MODX\Revolution\modX;

const PLUGIN_PATH = __DIR__ . '/../elements/plugins/ActivityPub.php';
const OWNER = 'https://social.mysite.tld/activitypub/users/site-admin';
const FOLLOWERS = OWNER . '/followers';
const PUBLIC_AUDIENCE = 'https://www.w3.org/ns/activitystreams#Public';
const SITE = 'https://social.mysite.tld';
/** The actor id ensureSiteActor() assigns in this harness (the first actor) */
const ACTOR_ID = 100;

// ---------- fakes ----------

class FakeActor extends Actor
{
    public FakeModx $modx;
    public array $data = ['id' => null, 'type' => 'Person', 'user' => 0, 'manuallyApprovesFollowers' => 0, 'username' => '', 'fullname' => '', 'profile' => '', 'icon' => '', 'createdon' => 0, 'privatekey' => '', 'publickey' => ''];

    public function __construct(array $data = []) { $this->data = $data + $this->data; }

    public function set($k, $v = null, $vType = '') { $this->data[$k] = $v; return $this; }

    public function get($k, $format = null, $formatTemplate = null) { return $this->data[$k] ?? null; }

    public function __get($name) { return $this->data[$name] ?? null; }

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
    public array $data = ['id' => null, 'action' => 'Create', 'type' => 'Note', 'resource' => 0, 'actor' => 0, 'sensitive' => 0, 'public' => 1, 'to' => null, 'cc' => null, 'inReplyTo' => null, 'createdon' => 0];

    public function __construct(array $data = []) { $this->data = $data + $this->data; }

    public function set($k, $v = null, $vType = '') { $this->data[$k] = $v; return $this; }

    public function get($k, $format = null, $formatTemplate = null) { return $this->data[$k] ?? null; }

    public function getOne($alias, $criteria = null, $cacheFlag = true) { return $this->data['_resource'] ?? null; }

    public function formatTime(string $date): string { return 'ISO(' . $date . ')'; }

    public function parseContent(): string { return $this->data['_content'] ?? 'PARSED-CONTENT'; }

    public function save($cacheFlag = null) {
        if ($this->data['id'] === null) {
            $this->data['id'] = 200 + count($this->modx->activities);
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
    /** TV values by name; a missing name is a TV that does not exist */
    public array $tvs;
    /** every setTVValue call, [name => value] */
    public array $tvWrites = [];
    /** setTVValue fails (a missing TV returns false) */
    public bool $failTvs = false;
    /** setTVValue throws (a database error) */
    public bool $throwTvWrites = false;
    /** the TV reads throw (the builder guard against a broken store) */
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

    public function setTVValue($pk, $value) {
        $this->tvWrites[$pk] = $value;
        if ($this->throwTvWrites) {
            throw new RuntimeException('the TV is unwritable');
        }
        if ($this->failTvs) {
            return false;
        }
        $this->tvs[$pk] = $value;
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

class FakeController
{
    public array $topics = [];
    public function addLexiconTopic($topic) { $this->topics[] = $topic; return true; }
}

class FakePdo
{
    public int $probes = 0;
    public function __construct(public array $tables = ['modx_ap_actor', 'modx_ap_activity', 'modx_ap_follower']) {}
    public function query($sql) {
        $this->probes++;
        return preg_match('/FROM `([^`]+)`/', $sql, $m) && in_array($m[1], $this->tables, true)
            ? new \stdClass() : false;
    }
}

/** One query, with the conditions captured for the Outbox assertions. */
class FakeQuery
{
    public array $conditions = [];
    public ?string $sortby = null;
    public string $sortdir = 'ASC';
    public int $limit = 0;
    public int $offset = 0;
    public array $groupby = [];
    public array $select = [];
    public ?object $stmt = null;

    public function where($conditions, $conjunction = 'AND') { $this->conditions[] = (array)$conditions; return $this; }
    public function orCondition($conditions) { return $this->where($conditions, 'OR'); }
    public function sortby($column, $direction = 'ASC') { $this->sortby = $column; $this->sortdir = $direction; return $this; }
    public function limit($limit, $offset = 0) { $this->limit = (int)$limit; $this->offset = (int)$offset; return $this; }
    public function select($columns) { $this->select = is_array($columns) ? $columns : []; return $this; }
    public function groupby($column, $direction = '') { $this->groupby[] = $column; return $this; }
    public function prepare($bindings = [], $byValue = true, $cacheFlag = null) {
        $this->stmt = new class {
            public function execute() { return true; }
            public function fetch($mode = null) { return false; }
            public function fetchColumn() { return 0; }
        };
        return $this->stmt;
    }
}

class FakeModx extends modX
{
    public array $actors = [];
    public array $activities = [];
    public array $resources = [];
    public array $users = [];
    public array $logs = [];
    /** the regClientStartupScript paths, in call order */
    public array $clientScripts = [];
    /** the regClientCSS paths */
    public array $cssBlocks = [];
    /** the regClientStartupHTMLBlock blocks, in call order */
    public array $htmlBlocks = [];
    public $controller;
    public FakeQuery $lastQuery;

    public function __construct() {
        $this->event = new stdClass();
        $this->event->name = '';
        $this->services = new FakeServices();
        $this->lexicon = new FakeLexicon();
        $this->controller = new FakeController();
        $this->config = [];
        $this->pdo = new FakePdo();
    }

    public function log($level, $msg, $target = '', $def = '', $file = '', $line = '') { $this->logs[] = [$level, $msg]; }

    public function getTableName($className, $includeDb = false) {
        $tables = [
            \MatDave\ActivityPub\Model\Actor::class => 'ap_actor',
            \MatDave\ActivityPub\Model\Activity::class => 'ap_activity',
            \MatDave\ActivityPub\Model\Follower::class => 'ap_follower',
            \MatDave\ActivityPub\Model\Inbound::class => 'ap_inbound',
        ];
        $table = $tables[$className] ?? null;
        return $table === null ? null : '`modx_' . $table . '`';
    }

    public function getOption($key, $options = null, $default = null, $skipEmpty = false) {
        if ($options !== null && array_key_exists($key, $options)) return $options[$key];
        return $this->config[$key] ?? $default;
    }

    public function makeUrl($id, $context = '', $args = '', $scheme = -1, array $options = []) { return SITE . '/r' . $id; }

    public function newObject($className, $fields = []) {
        $obj = match (true) {
            is_a((string)$className, Activity::class, true) => new FakeActivity(),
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
        $this->lastQuery = new FakeQuery();
        return $this->lastQuery;
    }

    public function getIterator($className, $criteria = null, $cacheFlag = true) {
        if ($criteria instanceof FakeQuery) {
            return new ArrayIterator($this->queryRows($this->rowsFor($className), $criteria));
        }
        return new ArrayIterator($this->matchRows($this->rowsFor($className), $criteria));
    }

    public function regClientStartupScript($script, $startupOffset = false) { $this->clientScripts[] = $script; return $script; }

    public function regClientStartupHTMLBlock($html, $startupOffset = false) { $this->htmlBlocks[] = $html; return $html; }

    public function regClientCSS($path, $media = '') { $this->cssBlocks[] = $path; return $path; }

    public function rowsFor(string $className): array {
        return match (true) {
            is_a($className, Activity::class, true) => $this->activities,
            is_a($className, Actor::class, true) => $this->actors,
            is_a($className, modResource::class, true) => $this->resources,
            is_a($className, modUser::class, true) => $this->users,
            default => [],
        };
    }

    /** The rows a FakeQuery selects, conditions + sort + limit evaluated. */
    private function queryRows(array $rows, FakeQuery $query): array {
        foreach ($query->conditions as $conditions) {
            $rows = array_values(array_filter($rows, function ($row) use ($conditions) {
                foreach ($conditions as $key => $value) {
                    if (is_int($key)) {
                        // a nested group of the counts query; no inbound rows exist here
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
            return $this->queryRows($rows, $criteria);
        }
        if (is_array($criteria)) {
            $rows = array_values(array_filter($rows, function ($row) use ($criteria) {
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
        return $rows;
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

class FakeFactory implements \DI\FactoryInterface
{
    public function make(string $name, array $parameters = []): mixed { return new $name(); }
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

function makeEnv(array $options = []): FakeModx {
    global $recorder;
    $m = new FakeModx();
    $m->config = array_merge([
        'site_url' => SITE . '/',
        'activitypub.attribution' => 'site',
        'activitypub.site_user' => 1,
        'activitypub.nodeName' => 'site admin',
        'activitypub.templates' => $options['templates'] ?? '',
        'activitypub.lit' => 1730000000,
        'activitypub.jsUrl' => '/assets/components/activitypub/js/',
        'activitypub.connectorUrl' => SITE . '/connectors/index.php',
    ], $options['config'] ?? []);
    if (array_key_exists('pdo_tables', $options)) {
        $m->pdo = new FakePdo($options['pdo_tables']);
    }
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

/** A save/delete/publish event with the form POST the tab would send. */
function runEvent(FakeModx $m, string $event, array $properties, array $post = []) {
    $_POST = $post;
    $m->event->name = $event;
    try {
        return runPluginEvent($m, $properties);
    } finally {
        $_POST = [];
    }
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

function tabBlock(FakeModx $m): ?string {
    foreach ($m->htmlBlocks as $html) {
        if (str_contains($html, 'modx-resource-tabs')) {
            return $html;
        }
    }
    return null;
}

function configBlock(FakeModx $m): ?array {
    foreach ($m->htmlBlocks as $html) {
        if (!str_contains($html, 'activitypub.config')) {
            continue;
        }
        if (preg_match('~activitypub\.config = (\{.*?\});~s', $html, $matches)) {
            $decoded = json_decode($matches[1], true);
            return is_array($decoded) ? $decoded : null;
        }
    }
    return null;
}

function warns(FakeModx $m): array {
    return array_values(array_filter($m->logs, fn($l) => $l[0] === modX::LOG_LEVEL_WARN));
}

// =====================================================================
echo "--- 1. the prerender: the gating matrix ---\n";

$m = makeEnv();
$m->event->name = 'OnDocFormPrerender';
runPluginEvent($m, ['mode' => modSystemEvent::MODE_NEW, 'id' => 0, 'resource' => new FakeResource(['id' => 0])]);
check('1 a new resource injects nothing', [$m->htmlBlocks, $m->clientScripts, $m->cssBlocks], [[], [], []]);

$m = makeEnv();
$m->event->name = 'OnDocFormPrerender';
runPluginEvent($m, ['mode' => modSystemEvent::MODE_UPD, 'id' => 42]);
check('1 a missing resource injects nothing', [$m->htmlBlocks, $m->clientScripts], [[], []]);

$m = makeEnv(['pdo_tables' => []]);
$m->event->name = 'OnDocFormPrerender';
runPluginEvent($m, ['mode' => modSystemEvent::MODE_UPD, 'id' => 42, 'resource' => new FakeResource()]);
check('1 an install without tables injects nothing', [$m->htmlBlocks, $m->clientScripts], [[], []]);

$m = makeEnv();
$m->event->name = 'OnDocFormPrerender';
runPluginEvent($m, ['mode' => modSystemEvent::MODE_UPD, 'id' => 42, 'resource' => new FakeResource([], ['activitypubExclude' => '1'])]);
check('1 a TV-excluded resource injects nothing', [$m->htmlBlocks, $m->clientScripts], [[], []]);

$m = makeEnv(['templates' => '1']);
$m->event->name = 'OnDocFormPrerender';
runPluginEvent($m, ['mode' => modSystemEvent::MODE_UPD, 'id' => 42, 'resource' => new FakeResource(['template' => 2])]);
check('1 a filtered template injects nothing', [$m->htmlBlocks, $m->clientScripts], [[], []]);

$m = makeEnv();
$m->event->name = 'OnDocFormPrerender';
runPluginEvent($m, ['mode' => 'not-new', 'id' => 42, 'resource' => new FakeResource()]);
check('1 an allowed resource injects two blocks', count($m->htmlBlocks), 2);
check('1 two scripts registered with the lit buster', $m->clientScripts, [
    '/assets/components/activitypub/js/mgr/activitypub.js?lit=1730000000',
    '/assets/components/activitypub/js/mgr/widgets/resource/tab.js?lit=1730000000',
]);
check('1 no CSS is registered', $m->cssBlocks, []);
check('1 the lexicon topic loads', $m->controller->topics, ['activitypub:default']);
check('1 an error is never logged', count($m->logs), 0);

// =====================================================================
echo "--- 2. the prerender: the config blob and the tab skeleton ---\n";

$resource = new FakeResource([], ['activitypubAudience' => 'followers', 'activitypubHashtags' => 'modx, web']);
$m = makeEnv();
$m->event->name = 'OnDocFormPrerender';
runPluginEvent($m, ['mode' => modSystemEvent::MODE_UPD, 'id' => 42, 'resource' => $resource]);
$config = configBlock($m);
check('2 the config carries the resource', $config['resource'] ?? null, ['id' => 42, 'audience' => 'followers', 'hashtags' => 'modx, web']);
check('2 the config carries the connector', $config['connectorUrl'] ?? null, SITE . '/connectors/index.php');
check('2 the config carries the actions', $config['actions'] ?? null, ['inbound' => 'MatDave\\ActivityPub\\Processors\\Inbound\\GetList']);

$invalidTv = new FakeResource([], ['activitypubAudience' => 'bogus']);
$m = makeEnv();
$m->event->name = 'OnDocFormPrerender';
runPluginEvent($m, ['mode' => modSystemEvent::MODE_UPD, 'id' => 42, 'resource' => $invalidTv]);
check('2 an invalid TV audience falls back to public', configBlock($m)['resource']['audience'], 'public');

$missingTv = new FakeResource();
$m = makeEnv();
$m->event->name = 'OnDocFormPrerender';
runPluginEvent($m, ['mode' => modSystemEvent::MODE_UPD, 'id' => 42, 'resource' => $missingTv]);
check('2 a missing TV audience falls back to public', configBlock($m)['resource']['audience'], 'public');
check('2 a missing hashtags TV reads empty', configBlock($m)['resource']['hashtags'], '');

$tab = tabBlock($m);
check('2 the tab block exists', is_string($tab), true);
check('2 the tab targets the resource tabs', $tab !== null && str_contains($tab, 'Ext.getCmp("modx-resource-tabs")'), true);
check('2 the tab carries the lexicon title', $tab !== null && str_contains($tab, '_("activitypub")'), true);
check('2 the tab carries the tab widget', $tab !== null && str_contains($tab, 'xtype: "activitypub-resource-tab"'), true);
check('2 the tab wires the resource of the config', $tab !== null && str_contains($tab, 'activitypub.config.resource.id'), true);
check('2 the tab wires the audience of the config', $tab !== null && str_contains($tab, 'activitypub.config.resource.audience'), true);
check('2 the tab wires the hashtags of the config', $tab !== null && str_contains($tab, 'activitypub.config.resource.hashtags'), true);
check('2 the tab carries the description key', $tab !== null && str_contains($tab, 'activitypub.resource.tab_desc'), true);
check('2 the config block precedes the tab block', [
    (bool)str_contains($m->htmlBlocks[0] ?? '', 'activitypub.config'),
    (bool)str_contains($m->htmlBlocks[1] ?? '', 'modx-resource-tabs'),
], [true, true]);

$tabJs = file_get_contents(dirname(__DIR__, 4) . '/assets/components/activitypub/js/mgr/widgets/resource/tab.js');
check('2 the tab asset defines the resource activity grid', str_contains($tabJs, 'activitypub-grid-resource-activity'), true);
check('2 the tab asset calls Inbound GetList', str_contains($tabJs, 'MatDave\\\\ActivityPub\\\\Processors\\\\Inbound\\\\GetList'), true);
check('2 the tab asset registers the type filter combo', str_contains($tabJs, 'activitypub-combo-resource-activity-type'), true);
check('2 the tab asset handles no_activity emptyText', str_contains($tabJs, 'activitypub.resource.no_activity'), true);
$inboundGetList = new \MatDave\ActivityPub\Processors\Inbound\GetList($m);
check('2 Inbound GetList dynamicFilter supports resource', $inboundGetList->dynamicFilter['resource'] ?? null, 'resource');

// =====================================================================
echo "--- 3. the save side: the audience resolution and persistence ---\n";

$m = makeEnv();
service($m)->ensureSiteActor();
$resource = new FakeResource([], ['activitypubAudience' => 'public', 'activitypubHashtags' => '']);
runEvent($m, 'OnDocFormSave', ['mode' => modSystemEvent::MODE_UPD, 'id' => 42, 'resource' => $resource], [
    'activitypub_audience' => 'followers',
    'activitypub_hashtags' => '#ModX, webdev, #modx, , sp ace, #' . str_repeat('x', 150),
]);
check('3 the audience TV keeps the posted level', $resource->tvs['activitypubAudience'], 'followers');
check('3 the hashtags TV keeps the sanitized list', $resource->tvs['activitypubHashtags'],
    'ModX,webdev,' . str_repeat('x', 100));
check('3 the row is a Create', $m->activities[0]->get('action'), 'Create');
check('3 the row is addressed followers', rowFields($m->activities[0]), [
    'action' => 'Create', 'type' => 'Note', 'resource' => 42, 'actor' => ACTOR_ID,
    'sensitive' => 0, 'public' => 0, 'to' => [FOLLOWERS], 'cc' => [],
]);
check('3 the row is delivered', count($recorder->deliveries), 1);

// an invalid posted audience falls back to the stored TV, the row follows it
$m = makeEnv();
service($m)->ensureSiteActor();
$resource = new FakeResource([], ['activitypubAudience' => 'unlisted']);
runEvent($m, 'OnDocFormSave', ['mode' => modSystemEvent::MODE_UPD, 'id' => 42, 'resource' => $resource], [
    'activitypub_audience' => 'everyone',
    'activitypub_hashtags' => 'web',
]);
check('3 an invalid post falls back to the TV value', $resource->tvs['activitypubAudience'], 'unlisted');
check('3 the row follows the TV value', $m->activities[0]->get('public'), 1);
check('3 the unlisted cc is the Public audience', json_decode((string)$m->activities[0]->get('cc'), true), [PUBLIC_AUDIENCE]);
check('3 the unlisted to is the followers', json_decode((string)$m->activities[0]->get('to'), true), [FOLLOWERS]);

// no posted audience: the stored TV drives the addressing, nothing persists
$m = makeEnv();
service($m)->ensureSiteActor();
$resource = new FakeResource([], ['activitypubAudience' => 'followers']);
runEvent($m, 'OnDocPublished', ['id' => 42, 'resource' => $resource]);
check('3 a tree event writes no TV', $resource->tvWrites, []);
check('3 a tree event keeps the TV value', $resource->tvs['activitypubAudience'], 'followers');
check('3 the tree event row is followers-only', $m->activities[0]->get('public'), 0);
check('3 the tree event row has no Public to', json_decode((string)$m->activities[0]->get('to'), true), [FOLLOWERS]);

// an unset TV resolves to public
$m = makeEnv();
service($m)->ensureSiteActor();
$resource = new FakeResource();
runEvent($m, 'OnDocPublished', ['id' => 42, 'resource' => $resource]);
check('3 a missing TV addresses public', rowFields($m->activities[0])['public'], 1);
check('3 a missing TV keeps the default to', json_decode((string)$m->activities[0]->get('to'), true), [PUBLIC_AUDIENCE]);

// =====================================================================
echo "--- 4. the save side: the TV-missing install and the drafts ---\n";

$m = makeEnv();
service($m)->ensureSiteActor();
$resource = new FakeResource();
$resource->failTvs = true;
runEvent($m, 'OnDocFormSave', ['mode' => modSystemEvent::MODE_UPD, 'id' => 42, 'resource' => $resource], [
    'activitypub_audience' => 'followers',
    'activitypub_hashtags' => 'web',
]);
check('4 the unwritable TV still saves the resource', count($m->activities), 1);
check('4 the row keeps the posted audience', $m->activities[0]->get('public'), 0);
check('4 exactly one warning', count(array_filter(warns($m), fn($l) => str_contains($l[1], 'template variables'))), 1);

// the second event of the same request warns nothing again
runEvent($m, 'OnDocPublished', ['id' => 42, 'resource' => $resource], [
    'activitypub_audience' => 'followers',
    'activitypub_hashtags' => 'web',
]);
check('4 the warn is once per request', count(array_filter(warns($m), fn($l) => str_contains($l[1], 'template variables'))), 1);

// a throwing TV write (a database error) must not fatal either
$m = makeEnv();
service($m)->ensureSiteActor();
$resource = new FakeResource();
$resource->throwTvWrites = true;
runEvent($m, 'OnDocFormSave', ['mode' => modSystemEvent::MODE_UPD, 'id' => 42, 'resource' => $resource], [
    'activitypub_audience' => 'unlisted',
    'activitypub_hashtags' => 'web',
]);
check('4 a throwing TV write still saves', count($m->activities), 1);
check('4 the throwing TV row follows the posted audience', $m->activities[0]->get('public'), 1);
check('4 the throwing TV to is the followers', json_decode((string)$m->activities[0]->get('to'), true), [FOLLOWERS]);
check('4 the throwing TV warns', count(array_filter(warns($m), fn($l) => str_contains($l[1], 'template variables'))), 1);

// a draft (never published, no row) persists the tab values without a row
$m = makeEnv();
service($m)->ensureSiteActor();
$resource = new FakeResource(['published' => 0]);
runEvent($m, 'OnDocFormSave', ['mode' => modSystemEvent::MODE_UPD, 'id' => 42, 'resource' => $resource], [
    'activitypub_audience' => 'unlisted',
    'activitypub_hashtags' => 'web',
]);
check('4 a draft persists the audience TV', $resource->tvs['activitypubAudience'], 'unlisted');
check('4 a draft persists the hashtags TV', $resource->tvs['activitypubHashtags'], 'web');
check('4 a draft records no row', count($m->activities), 0);

// a TV-excluded resource neither persists nor federates, even with a POST
$m = makeEnv();
service($m)->ensureSiteActor();
$resource = new FakeResource([], ['activitypubExclude' => '1']);
runEvent($m, 'OnDocFormSave', ['mode' => modSystemEvent::MODE_UPD, 'id' => 42, 'resource' => $resource], [
    'activitypub_audience' => 'unlisted',
    'activitypub_hashtags' => 'web',
]);
check('4 a TV-excluded resource persists nothing', $resource->tvWrites, []);
check('4 a TV-excluded resource records no row', count($m->activities), 0);

// =====================================================================
echo "--- 5. the addressing: audienceFor ---\n";

$svc = service(makeEnv());
check('5 public to', $svc->audienceFor('public', OWNER)['to'], [PUBLIC_AUDIENCE]);
check('5 public cc', $svc->audienceFor('public', OWNER)['cc'], [FOLLOWERS]);
check('5 public flag', $svc->audienceFor('public', OWNER)['public'], 1);
check('5 unlisted to', $svc->audienceFor('unlisted', OWNER)['to'], [FOLLOWERS]);
check('5 unlisted cc', $svc->audienceFor('unlisted', OWNER)['cc'], [PUBLIC_AUDIENCE]);
check('5 unlisted flag', $svc->audienceFor('unlisted', OWNER)['public'], 1);
check('5 followers to', $svc->audienceFor('followers', OWNER)['to'], [FOLLOWERS]);
check('5 followers cc', $svc->audienceFor('followers', OWNER)['cc'], []);
check('5 followers flag', $svc->audienceFor('followers', OWNER)['public'], 0);
check('5 an invalid level falls back to public', $svc->audienceFor('bogus', OWNER), [
    'to' => [PUBLIC_AUDIENCE], 'cc' => [FOLLOWERS], 'public' => 1,
]);

// the placeholder base never carries a followers URL, on every branch
$m = makeEnv(['config' => ['site_url' => 'http://localhost/']]);
$svc = service($m);
check('5 the placeholder public cc is empty', $svc->audienceFor('public', OWNER)['cc'], []);
check('5 the placeholder public to is Public', $svc->audienceFor('public', OWNER)['to'], [PUBLIC_AUDIENCE]);
check('5 the placeholder unlisted to is empty', $svc->audienceFor('unlisted', OWNER)['to'], []);
check('5 the placeholder unlisted cc is Public', $svc->audienceFor('unlisted', OWNER)['cc'], [PUBLIC_AUDIENCE]);
check('5 the placeholder followers to is empty', $svc->audienceFor('followers', OWNER)['to'], []);
check('5 the placeholder followers cc is empty', $svc->audienceFor('followers', OWNER)['cc'], []);
check('5 the placeholder followers flag is 0', $svc->audienceFor('followers', OWNER)['public'], 0);
check('5 exactly one placeholder warning', count(array_filter(warns($m), fn($l) => str_contains($l[1], 'placeholder'))), 1);

// =====================================================================
echo "--- 6. the addressing: createActivityRow ---\n";

$m = makeEnv();
service($m)->ensureSiteActor();
$actor = $m->actors[0];
$row = service($m)->createActivityRow(42, $actor, ActivityBuilder::ACTION_CREATE, ActivityBuilder::OBJECT_TYPE, 'followers');
check('6 the followers row is public 0', $row->get('public'), 0);
check('6 the followers row to', json_decode((string)$row->get('to'), true), [FOLLOWERS]);
check('6 the followers row cc', json_decode((string)$row->get('cc'), true), []);

$row = service($m)->createActivityRow(43, $actor, ActivityBuilder::ACTION_UPDATE, ActivityBuilder::OBJECT_TYPE, 'unlisted');
check('6 the unlisted row is public 1', $row->get('public'), 1);
check('6 the unlisted row to', json_decode((string)$row->get('to'), true), [FOLLOWERS]);
check('6 the unlisted row cc', json_decode((string)$row->get('cc'), true), [PUBLIC_AUDIENCE]);

$row = service($m)->createActivityRow(44, $actor);
check('6 the default row is the historical public shape', rowFields($row), [
    'action' => 'Create', 'type' => 'Note', 'resource' => 44, 'actor' => ACTOR_ID,
    'sensitive' => 0, 'public' => 1, 'to' => [PUBLIC_AUDIENCE], 'cc' => [FOLLOWERS],
]);

$row = service($m)->createActivityRow(45, $actor, ActivityBuilder::ACTION_CREATE, ActivityBuilder::OBJECT_TYPE, 'nonsense');
check('6 an invalid level writes the public shape', rowFields($row)['public'], 1);
check('6 an invalid level writes the public to', json_decode((string)$row->get('to'), true), [PUBLIC_AUDIENCE]);

// the placeholder branches of a row: no bogus followers URL anywhere
$m = makeEnv(['config' => ['site_url' => 'http://localhost/']]);
service($m)->ensureSiteActor();
$actor = $m->actors[0];
$row = service($m)->createActivityRow(42, $actor, ActivityBuilder::ACTION_CREATE, ActivityBuilder::OBJECT_TYPE, 'followers');
check('6 the placeholder followers row addresses nothing', [$row->get('public'), $row->get('to'), $row->get('cc')], [0, '[]', '[]']);
$row = service($m)->createActivityRow(43, $actor, ActivityBuilder::ACTION_CREATE, ActivityBuilder::OBJECT_TYPE, 'unlisted');
check('6 the placeholder unlisted row keeps Public in cc', [$row->get('public'), $row->get('to'), $row->get('cc')], [1, '[]', json_encode([PUBLIC_AUDIENCE])]);
$row = service($m)->createActivityRow(44, $actor);
check('6 the placeholder public row keeps an empty cc', [$row->get('public'), $row->get('to'), $row->get('cc')], [1, json_encode([PUBLIC_AUDIENCE]), '[]']);

// =====================================================================
echo "--- 7. the backfill keeps the public default ---\n";

$m = makeEnv();
service($m)->ensureSiteActor();
$resource = new FakeResource([], ['activitypubAudience' => 'followers']);
$m->resources[] = $resource;
$summary = (new Backfill(service($m)))->run();
check('7 the backfill creates one row', $summary['created'], 1);
check('7 the backfilled row is the public shape', rowFields($m->activities[0]), [
    'action' => 'Create', 'type' => 'Note', 'resource' => 42, 'actor' => ACTOR_ID,
    'sensitive' => 0, 'public' => 1, 'to' => [PUBLIC_AUDIENCE], 'cc' => [FOLLOWERS],
]);

// the plugin with a default TV and the backfill write identical rows
$m = makeEnv();
service($m)->ensureSiteActor();
$resource = new FakeResource();
runEvent($m, 'OnDocPublished', ['id' => 42, 'resource' => $resource]);
$pluginRow = rowFields($m->activities[0]);
$m2 = makeEnv();
service($m2)->ensureSiteActor();
$m2->resources[] = new FakeResource();
(new Backfill(service($m2)))->run();
check('7 the plugin and the backfill rows are identical', $pluginRow, rowFields($m2->activities[0]));

// =====================================================================
echo "--- 8. the builder: the hashtags TV merge ---\n";

function mergeRow(FakeModx $m, FakeResource $resource, array $data = [], string $content = 'Hello'): FakeActivity {
    $row = new FakeActivity($data + ['id' => 7, 'action' => 'Create', 'type' => 'Note', 'resource' => 42, 'actor' => 101, 'createdon' => 500]);
    $row->modx = $m;
    $row->data['_resource'] = $resource;
    $row->data['_content'] = $content;
    return $row;
}

// a TV-only hashtag set, mention-free content
$m = makeEnv();
$resource = new FakeResource([], ['activitypubHashtags' => 'ModX, web, #web']);
$object = (new ActivityBuilder($m))->buildObject(mergeRow($m, $resource), OWNER);
check('8 the TV tags merge into the tag array', $object['tag'] ?? null, [
    ['type' => 'Hashtag', 'name' => '#ModX', 'href' => SITE . '?tag=ModX'],
    ['type' => 'Hashtag', 'name' => '#web', 'href' => SITE . '?tag=web'],
]);

// a content-parsed hashtag wins over the same TV tag, different ones append
$m = makeEnv();
$resource = new FakeResource([], ['activitypubHashtags' => 'foo, Bar']);
$object = (new ActivityBuilder($m))->buildObject(mergeRow($m, $resource, [], 'About #Foo here'), OWNER);
check('8 the parsed tag keeps its place', $object['tag'][0] ?? null, ['type' => 'Hashtag', 'name' => '#Foo', 'href' => SITE . '?tag=Foo']);
check('8 the TV tags dedupe by the lowercased tag', count($object['tag']), 2);
check('8 the new TV tag appends', $object['tag'][1] ?? null, ['type' => 'Hashtag', 'name' => '#Bar', 'href' => SITE . '?tag=Bar']);

// an empty (and a missing) TV keeps the output byte-identical to today
$m = makeEnv();
$resource = new FakeResource();
$object = (new ActivityBuilder($m))->buildObject(mergeRow($m, $resource), OWNER);
check('8 the empty TV keeps no tag key', array_key_exists('tag', $object), false);
check('8 the empty TV object is byte-identical', $object, [
    'id' => OWNER . '/posts/7',
    'type' => 'Note',
    'url' => SITE . '/r42',
    'name' => 'Hello',
    'summary' => 'A page',
    'content' => 'Hello',
    'published' => 'ISO(1000)',
    'sensitive' => 0,
    'replies' => ['type' => 'Collection', 'totalItems' => 0, 'first' => OWNER . '/posts/7/replies'],
    'likes' => ['type' => 'Collection', 'totalItems' => 0, 'first' => OWNER . '/posts/7/likes'],
    'shares' => ['type' => 'Collection', 'totalItems' => 0, 'first' => OWNER . '/posts/7/shares'],
]);

$m = makeEnv();
$resource = new FakeResource([], ['activitypubHashtags' => '']);
$object = (new ActivityBuilder($m))->buildObject(mergeRow($m, $resource, [], 'About #Foo here'), OWNER);
check('8 an empty TV keeps the parsed tags only', $object['tag'], [['type' => 'Hashtag', 'name' => '#Foo', 'href' => SITE . '?tag=Foo']]);

// a TV read that throws must never break the post
$m = makeEnv();
$resource = new FakeResource();
$resource->throwTvReads = true;
$object = (new ActivityBuilder($m))->buildObject(mergeRow($m, $resource), OWNER);
check('8 an unreadable TV keeps the post intact', array_key_exists('tag', $object), false);

// =====================================================================
echo "--- 9. the outbox excludes followers-only rows ---\n";

$m = makeEnv();
$m->actors[] = new FakeActor(['id' => 1, 'user' => 1, 'username' => 'site-admin']);
$m->activities[] = new FakeActivity(['id' => 7, 'action' => 'Create', 'type' => 'Note', 'resource' => 42, 'actor' => 1, 'public' => 1, 'createdon' => 500]);
$m->activities[] = new FakeActivity(['id' => 8, 'action' => 'Create', 'type' => 'Note', 'resource' => 43, 'actor' => 1, 'public' => 0, 'createdon' => 600]);
$m->resources[42] = new FakeResource(['id' => 42]);
$m->resources[43] = new FakeResource(['id' => 43]);
$outbox = new Outbox($m, new FakeFactory(), new Configuration(['base_path_manage' => '/activitypub']));
$request = (new \GuzzleHttp\Psr7\ServerRequest('GET', SITE . '/activitypub/users/site-admin/outbox'))
    ->withAttribute('alias', 'site-admin');
$response = $outbox->get($request);
$body = json_decode((string)$response->getBody(), true);
check('9 the public envelope counts one row', $body['totalItems'] ?? null, 1);
check('9 the outbox query filters public', in_array('public', array_keys($m->lastQuery->conditions[0] ?? []), true), true);
check('9 the outbox query wants public true', $m->lastQuery->conditions[0]['public'] ?? null, true);

// =====================================================================
echo "--- 10. the build config: the TVs, the event and the version ---\n";

/** The YAML subset reader of ap_element_naming_test.php. */
function readYaml(string $file): array {
    $lines = [];
    foreach (file($file, FILE_IGNORE_NEW_LINES) as $raw) {
        $text = stripComment(rtrim($raw));
        if (trim($text) === '') {
            continue;
        }
        $lines[] = ['indent' => strlen($text) - strlen(ltrim($text, ' ')), 'text' => trim($text)];
    }
    $i = 0;
    $data = parseBlock($lines, $i, 0);
    return is_array($data) ? $data : [];
}

function stripComment(string $line): string {
    $quote = null;
    for ($i = 0, $len = strlen($line); $i < $len; $i++) {
        $char = $line[$i];
        if ($quote !== null) {
            if ($char === $quote) {
                $quote = null;
            }
            continue;
        }
        if ($char === "'" || $char === '"') {
            $quote = $char;
            continue;
        }
        if ($char === '#' && ($i === 0 || $line[$i - 1] === ' ')) {
            return substr($line, 0, $i);
        }
    }
    return $line;
}

function parseBlock(array $lines, int &$i, int $indent) {
    if (!isset($lines[$i])) {
        return null;
    }
    return str_starts_with($lines[$i]['text'], '-')
        ? parseSequence($lines, $i, $indent)
        : parseMapping($lines, $i, $indent);
}

function parseMapping(array $lines, int &$i, int $indent): array {
    $map = [];
    while (isset($lines[$i]) && $lines[$i]['indent'] === $indent && !str_starts_with($lines[$i]['text'], '-')) {
        [$key, $value] = splitKey($lines[$i]['text']);
        $i++;
        if ($value === '') {
            $map[$key] = isset($lines[$i]) && $lines[$i]['indent'] > $indent
                ? parseBlock($lines, $i, $lines[$i]['indent'])
                : null;
        } else {
            $map[$key] = scalar($value);
        }
    }
    return $map;
}

function parseSequence(array $lines, int &$i, int $indent): array {
    $items = [];
    while (isset($lines[$i]) && $lines[$i]['indent'] === $indent && str_starts_with($lines[$i]['text'], '-')) {
        $after = substr($lines[$i]['text'], 1);
        $rest = ltrim($after);
        if ($rest === '') {
            $i++;
            $items[] = isset($lines[$i]) && $lines[$i]['indent'] > $indent
                ? parseBlock($lines, $i, $lines[$i]['indent'])
                : null;
            continue;
        }
        if (isKeyLine($rest)) {
            $lines[$i] = ['indent' => $indent + 1 + (strlen($after) - strlen($rest)), 'text' => $rest];
            $items[] = parseMapping($lines, $i, $lines[$i]['indent']);
            continue;
        }
        $i++;
        $items[] = scalar($rest);
    }
    return $items;
}

function isKeyLine(string $text): bool {
    return (bool)preg_match('/^[^:#]+:( |$)/', $text);
}

function splitKey(string $text): array {
    if (!preg_match('/^([^:#]+):(.*)$/s', $text, $matches)) {
        return [$text, ''];
    }
    return [trim($matches[1]), trim($matches[2])];
}

function scalar(string $value) {
    $value = trim($value);
    if (strlen($value) >= 2) {
        $first = $value[0];
        if (($first === "'" || $first === '"') && str_ends_with($value, $first)) {
            return substr($value, 1, -1);
        }
    }
    return $value;
}

$repoRoot = dirname(__DIR__, 4);
$gpmFile = $repoRoot . '/_build/gpm.yaml';
$gpmConfig = readYaml($gpmFile);
$tvs = $gpmConfig['tvs'] ?? [];
$events = $gpmConfig['plugins'][0]['events'] ?? [];

check('10 three TVs ship', array_map(fn($t) => $t['name'] ?? null, $tvs), ['activitypubExclude', 'activitypubAudience', 'activitypubHashtags']);
check('10 the audience TV is a public listbox', ['type' => $tvs[1]['type'] ?? null, 'defaultValue' => $tvs[1]['defaultValue'] ?? null], ['type' => 'listbox', 'defaultValue' => 'public']);
check('10 the audience TV options', $tvs[1]['inputOptionValues'] ?? null, 'Public==public||Unlisted==unlisted||Followers==followers');
check('10 the audience TV caption', $tvs[1]['caption'] ?? null, 'ActivityPub audience');
check('10 the hashtags TV is an empty textfield', ['type' => $tvs[2]['type'] ?? null, 'defaultValue' => $tvs[2]['defaultValue'] ?? null], ['type' => 'textfield', 'defaultValue' => '']);
check('10 the hashtags TV caption', $tvs[2]['caption'] ?? null, 'ActivityPub hashtags');
check('10 no TV ships attached or as a file', array_map(fn($t) => array_key_exists('templates', $t) || array_key_exists('file', $t), $tvs), [false, false, false]);
check('10 the plugin carries the prerender event', in_array('OnDocFormPrerender', $events, true), true);
check('10 the plugin carries all six events', $events, ['OnPageNotFound', 'OnDocFormSave', 'OnDocFormDelete', 'OnDocPublished', 'OnDocUnPublished', 'OnDocFormPrerender']);

$yamlVersion = $gpmConfig['version'] ?? null;
$php = (string)file_get_contents(__DIR__ . '/../src/Service.php');
preg_match("~const VERSION = '([^']+)';~", $php, $mVersion);
check('10 the yaml version is 0.4.0', $yamlVersion, '0.4.0');
check('10 the service version matches the yaml', $mVersion[1] ?? null, $yamlVersion);

echo $fail === 0 ? "\nALL CHECKS PASSED\n" : "\n{$fail} CHECK(S) FAILED\n";
exit($fail === 0 ? 0 : 1);

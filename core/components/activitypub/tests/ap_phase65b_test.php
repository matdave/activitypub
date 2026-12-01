<?php
// Phase 6.5b harness: the base URL of the site.
//
// The live-install feedback: the CLI backfill cc'd the followers of
// http://localhost, because MODX derives the site_url from the incoming
// request (core/docs/config.inc.tpl:66-80) and a command line run has no
// request to derive it from. The harness covers the three pieces of the fix:
//
//  - the --site-url= override: an in-memory option (xPDO::setOption()) that
//    drives the cc, the owner URI and the URL of the post, and never touches
//    the site_url system setting in the database,
//  - the placeholder guard: a base URL that cannot be reached (localhost, an
//    IP address, a reserved example domain) is never advertised as a
//    followers collection, in the backfill and in the publish plugin alike,
//  - the cc repair: the rows of an earlier backfill are rewritten without a
//    second pass over the resources.
//
// Pattern follows ap_phase65_test.php (the fake modX, the delivery seam and
// the snippet element).
require __DIR__ . '/../vendor/autoload.php';

use MatDave\ActivityPub\Model\Activity;
use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Utils\ActivityBuilder;
use MatDave\ActivityPub\Utils\Backfill;
use MatDave\ActivityPub\Utils\Delivery;
use MODX\Revolution\modResource;
use MODX\Revolution\modUser;
use MODX\Revolution\modX;

const PLUGIN_PATH = __DIR__ . '/../elements/plugins/ActivityPub.php';
const SNIPPET_PATH = __DIR__ . '/../elements/snippets/backfill.php';
const CLI_PATH = __DIR__ . '/../cli/backfill.php';

/** the site_url the install carries (the modx_system_settings row) */
const DB_SITE_URL = 'https://social.mysite.tld';
/** the base URL the operator names on the command line */
const OVERRIDE_SITE_URL = 'https://other-domain.tld';
/** the base URL of a command line install without a site_url of its own */
const PLACEHOLDER_SITE_URL = 'http://localhost';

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

    public function getOne($alias, $criteria = null, $cacheFlag = true) { return $this->data['_resource'] ?? null; }

    public function formatTime(string $date): string { return 'ISO(' . $date . ')'; }

    public function parseContent(): string { return $this->data['_content'] ?? 'PARSED-CONTENT'; }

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
        ];
    }

    public function set($k, $v = null, $vType = '') { $this->data[$k] = $v; return $this; }
    public function get($k, $format = null, $formatTemplate = null) { return $this->data[$k] ?? null; }
    public function getTVValue($pk) { return $this->tv; }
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
    public function __construct(public array $tables = ['modx_ap_actor', 'modx_ap_activity', 'modx_ap_follower']) {}
    public function query($sql) {
        $this->probes++;
        return preg_match('/FROM `([^`]+)`/', $sql, $m) && in_array($m[1], $this->tables, true)
            ? new \stdClass() : false;
    }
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
    public function where($conditions, $conjunction = 'AND') { $this->conditions[] = (array)$conditions; return $this; }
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
    public array $users = [];
    public array $logs = [];

    /** the modx_system_settings rows: the database side of the options */
    public array $systemSettings = [];

    /** the in-memory option writes of xPDO::setOption() */
    public array $setOptionCalls = [];

    public function __construct(array $systemSettings = []) {
        $this->event = new stdClass();
        $this->event->name = '';
        $this->services = new FakeServices();
        $this->lexicon = new FakeLexicon();
        $this->systemSettings = $systemSettings;
        // modX::_loadConfig() merges the system settings into the config
        $this->config = $systemSettings;
        $this->pdo = new FakePdo();
    }

    public function log($level, $msg, $target = '', $def = '', $file = '', $line = '') { $this->logs[] = [$level, $msg]; }

    /**
     * xPDO::setOption(): the in-memory config only. The system settings in
     * the database are never written (vendor/xpdo/xpdo/src/xPDO/xPDO.php:749).
     */
    public function setOption($key, $value) {
        $this->setOptionCalls[] = $key;
        $this->config[$key] = $value;
    }

    public function getTableName($className, $includeDb = false) {
        $tables = [
            \MatDave\ActivityPub\Model\Actor::class => 'ap_actor',
            \MatDave\ActivityPub\Model\Activity::class => 'ap_activity',
            \MatDave\ActivityPub\Model\Follower::class => 'ap_follower',
        ];
        $table = $tables[$className] ?? null;
        return $table === null ? null : '`modx_' . $table . '`';
    }

    public function getOption($key, $options = null, $default = null, $skipEmpty = false) {
        if ($options !== null && array_key_exists($key, $options)) return $options[$key];
        return $this->config[$key] ?? $default;
    }

    /**
     * The 'full' scheme of modContext::makeUrl(): the site_url of the config
     * plus the path of the resource (core/src/Revolution/modContext.php:351).
     */
    public function makeUrl($id, $context = '', $args = '', $scheme = -1, array $options = []) {
        $base = '';
        if ($scheme === 'full' || $scheme === -1 || $scheme === '') {
            $base = rtrim((string)($this->config['site_url'] ?? ''), '/');
        }
        return $base . '/r' . (int)$id;
    }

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
        // the backfill reads the resources; the builder reads the canonical
        // ids and the counts with queries of their own
        return is_a((string)$className, modResource::class, true)
            ? new FakeQuery()
            : new FakeCountQuery();
    }

    public function getIterator($className, $criteria = null, $cacheFlag = true) {
        if ($criteria instanceof FakeQuery) {
            return new ArrayIterator($this->queryRows($className, $criteria));
        }
        if ($criteria instanceof FakeCountQuery) {
            return new ArrayIterator([]);
        }
        return new ArrayIterator($this->matchRows($this->rowsFor($className), $criteria));
    }

    public function rowsFor(string $className): array {
        return match (true) {
            is_a($className, Actor::class, true) => $this->actors,
            is_a($className, Activity::class, true) => $this->activities,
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

/**
 * A fake install: the site_url system setting of the database, the service
 * and the delivery seam.
 */
function makeEnv(string $siteUrl = DB_SITE_URL): FakeModx {
    global $recorder;
    $m = new FakeModx([
        'site_url' => $siteUrl,
        'activitypub.attribution' => 'site',
        'activitypub.site_user' => 1,
        'activitypub.nodeName' => 'site admin',
    ]);
    $m->users[] = new FakeUser(['id' => 1, 'username' => 'admin']);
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

/** The cc of a row, decoded. */
function ccOf($row): array {
    return json_decode((string)$row->get('cc'), true);
}

/** The warning messages of a run that mention the placeholder. */
function placeholderWarnings(FakeModx $m): array {
    $messages = [];
    foreach ($m->logs as [$level, $msg]) {
        if ($level === modX::LOG_LEVEL_WARN && str_contains($msg, 'placeholder')) {
            $messages[] = $msg;
        }
    }
    return $messages;
}

// =====================================================================
echo "--- 1. the placeholder matrix ---\n";

$matrix = [
    ['http://localhost', true],
    ['https://127.0.0.1:8080', true],
    ['http://192.168.1.10', true],
    ['http://[::1]:8080', true],
    ['http://0.0.0.0', true],
    ['http://example.com', true],
    ['https://example.org', true],
    ['https://example.net', true],
    ['https://foo.local', true],
    ['https://foo.test', true],
    ['https://foo.invalid', true],
    ['', true],
    ['https://social.mysite.tld', false],
    ['https://other-domain.tld/activitypub', false],
    ['https://mastodon.social', false],
];
foreach ($matrix as [$url, $expected]) {
    check(
        '1 ' . ($url === '' ? '(empty)' : $url) . ' is ' . ($expected ? 'a placeholder' : 'a real base'),
        Service::isPlaceholderUrl($url),
        $expected
    );
}
check('1 the host of a URL with a port', Service::hostOf('https://social.mysite.tld:8443'), 'social.mysite.tld');
check('1 the host of a URL without a scheme', Service::hostOf('social.mysite.tld'), 'social.mysite.tld');
check('1 the host of an empty URL', Service::hostOf(''), '');

echo "--- 2. the effective base of a run ---\n";

$m = makeEnv();
$m->services->get('activitypub')->ensureSiteActor();
addResource($m, 1);
$summary = backfill($m);
check('2 the summary reports the configured base', $summary['site_url'], DB_SITE_URL);
check('2 the base is not an override', $summary['site_url_override'], false);
check('2 the base is not a placeholder', $summary['site_url_placeholder'], false);
check('2 the summary line names the base', str_contains(Backfill::summaryLine($summary), 'site_url: ' . DB_SITE_URL), true);
check('2 the run is not refused', $summary['refused'], false);
check('2 the row is created', count($m->activities), 1);
check('2 the cc is the followers collection', ccOf($m->activities[0]), [DB_SITE_URL . '/activitypub/users/site-admin/followers']);

echo "--- 3. the override drives the cc, the owner URI and the object url ---\n";

$m = makeEnv();
$m->services->get('activitypub')->ensureSiteActor();
addResource($m, 1);
$summary = backfill($m, ['site_url' => OVERRIDE_SITE_URL]);
check('3 the summary reports the override', $summary['site_url'], OVERRIDE_SITE_URL);
check('3 the summary marks the override', $summary['site_url_override'], true);
check('3 the summary line marks the override', str_contains(Backfill::summaryLine($summary), 'site_url: ' . OVERRIDE_SITE_URL . ' (override)'), true);
check('3 the cc uses the override', ccOf($m->activities[0]), [OVERRIDE_SITE_URL . '/activitypub/users/site-admin/followers']);
check('3 the owner URI uses the override', $m->services->get('activitypub')->ownerUri($m->actors[0]), OVERRIDE_SITE_URL . '/activitypub/users/site-admin');

// the document of the row: the actor, the cc and the url of the object
$row = $m->activities[0];
$row->data['_resource'] = new FakeResource(['id' => 1, 'pagetitle' => 'P1']);
$doc = (new ActivityBuilder($m))->buildActivity($row, $m->services->get('activitypub')->ownerUri($m->actors[0]));
check('3 the activity actor uses the override', $doc['actor'], OVERRIDE_SITE_URL . '/activitypub/users/site-admin');
check('3 the activity cc uses the override', $doc['cc'], [OVERRIDE_SITE_URL . '/activitypub/users/site-admin/followers']);
check('3 the object url uses the override', $doc['object']['url'], OVERRIDE_SITE_URL . '/r1');
check('3 the audience stays public', $doc['to'], ['https://www.w3.org/ns/activitystreams#Public']);

echo "--- 4. the override never reaches the database ---\n";

$m = makeEnv();
$m->services->get('activitypub')->ensureSiteActor();
addResource($m, 1);
backfill($m, ['site_url' => OVERRIDE_SITE_URL]);
check('4 the site_url system setting is unchanged', $m->systemSettings['site_url'], DB_SITE_URL);
check('4 the override went through the in-memory option', in_array('site_url', $m->setOptionCalls, true), true);
check('4 the in-memory config carries the override', $m->config['site_url'], OVERRIDE_SITE_URL);
check('4 the rows use the override', ccOf($m->activities[0]), [OVERRIDE_SITE_URL . '/activitypub/users/site-admin/followers']);

echo "--- 5. a placeholder base is never advertised ---\n";

$m = makeEnv(PLACEHOLDER_SITE_URL);
$m->services->get('activitypub')->ensureSiteActor();
addResource($m, 1);
addResource($m, 2);
$summary = backfill($m, ['allow_placeholder' => true]);
check('5 the rows are created', count($m->activities), 2);
check('5 the cc is empty', ccOf($m->activities[0]), []);
check('5 the cc of every row is empty', ccOf($m->activities[1]), []);
check('5 the audience stays public', json_decode($m->activities[0]->get('to'), true), ['https://www.w3.org/ns/activitystreams#Public']);
check('5 the placeholder is reported', $summary['site_url_placeholder'], true);
check('5 the warning is logged once', count(placeholderWarnings($m)), 1);
check('5 nothing is federated', count($recorder->deliveries), 0);
check('5 the delivery is not skipped without a request', $summary['delivery_skipped'], '');

$m = makeEnv(PLACEHOLDER_SITE_URL);
$m->services->get('activitypub')->ensureSiteActor();
addResource($m, 1);
$summary = backfill($m, ['allow_placeholder' => true, 'deliver' => true]);
check('5 the delivery is skipped', $summary['delivery_skipped'], 'placeholder site_url');
check('5 the skipped delivery sends nothing', count($recorder->deliveries), 0);
check('5 the summary line names the skipped delivery', str_contains(Backfill::summaryLine($summary), 'delivery_skipped: placeholder site_url'), true);

echo "--- 6. a placeholder base refuses the run ---\n";

$m = makeEnv(PLACEHOLDER_SITE_URL);
$m->services->get('activitypub')->ensureSiteActor();
addResource($m, 1);
$summary = backfill($m);
check('6 the run is refused', $summary['refused'], true);
check('6 the refusal names the reason', $summary['refused_reason'], 'placeholder site_url');
check('6 no row is written', count($m->activities), 0);
check('6 no resource is read', $summary['scanned'], 0);
check('6 the summary line names the refusal', str_contains(Backfill::summaryLine($summary), 'refused: placeholder site_url'), true);
check('6 the refusal is logged once', count(placeholderWarnings($m)), 1);

// the dry run reports what would happen
$m = makeEnv(PLACEHOLDER_SITE_URL);
$m->services->get('activitypub')->ensureSiteActor();
addResource($m, 1);
$summary = backfill($m, ['dry_run' => true]);
check('6 the dry run reports what it would create', $summary['would_create'], 1);
check('6 the dry run writes nothing', count($m->activities), 0);
check('6 the dry run names the refusal', $summary['refused_reason'], 'placeholder site_url');

echo "--- 7. the repair of the rows of an earlier backfill ---\n";

$m = makeEnv(PLACEHOLDER_SITE_URL);
$actor = $m->services->get('activitypub')->ensureSiteActor();
$m->activities[] = new FakeActivity([
    'id' => 7,
    'action' => 'Create',
    'type' => 'Note',
    'resource' => 42,
    'actor' => $actor->get('id'),
    'sensitive' => 0,
    'public' => 1,
    'to' => json_encode(['https://www.w3.org/ns/activitystreams#Public']),
    'cc' => json_encode([PLACEHOLDER_SITE_URL . '/activitypub/users/site-admin/followers']),
    'createdon' => 500,
]);
$m->activities[0]->modx = $m;
$before = $m->activities[0]->data;
$summary = backfill($m, ['site_url' => OVERRIDE_SITE_URL, 'repair_cc' => true]);
check('7 the row is repaired', $summary['repaired'], 1);
check('7 no row is emptied', $summary['repaired_to_empty'], 0);
check('7 the cc carries the override', ccOf($m->activities[0]), [OVERRIDE_SITE_URL . '/activitypub/users/site-admin/followers']);
check('7 the action is untouched', $m->activities[0]->get('action'), 'Create');
check('7 the type is untouched', $m->activities[0]->get('type'), 'Note');
check('7 the actor is untouched', $m->activities[0]->get('actor'), $actor->get('id'));
check('7 the resource is untouched', $m->activities[0]->get('resource'), 42);
check('7 the audience is untouched', json_decode($m->activities[0]->get('to'), true), ['https://www.w3.org/ns/activitystreams#Public']);
check('7 the createdon is untouched', $m->activities[0]->get('createdon'), 500);
check('7 no row is created', count($m->activities), 1);
check('7 no resource is read', $summary['scanned'], 0);
check('7 the system setting is unchanged', $m->systemSettings['site_url'], PLACEHOLDER_SITE_URL);

// the repair is idempotent
$summary = backfill($m, ['site_url' => OVERRIDE_SITE_URL, 'repair_cc' => true]);
check('7 the second repair changes nothing', $summary['repaired'], 0);
check('7 the second repair scans the row', $summary['repair_scanned'], 1);

// the dry run of the repair reports the rows and writes nothing
$m = makeEnv(PLACEHOLDER_SITE_URL);
$actor = $m->services->get('activitypub')->ensureSiteActor();
$row = new FakeActivity([
    'id' => 7,
    'action' => 'Create',
    'type' => 'Note',
    'resource' => 42,
    'actor' => $actor->get('id'),
    'to' => json_encode(['https://www.w3.org/ns/activitystreams#Public']),
    'cc' => json_encode([PLACEHOLDER_SITE_URL . '/activitypub/users/site-admin/followers']),
]);
$row->modx = $m;
$m->activities[] = $row;
$summary = backfill($m, ['site_url' => OVERRIDE_SITE_URL, 'repair_cc' => true, 'dry_run' => true]);
check('7 the dry run of the repair writes nothing', ccOf($m->activities[0]), [PLACEHOLDER_SITE_URL . '/activitypub/users/site-admin/followers']);
check('7 the dry run of the repair reports the row', $summary['would_repair'], 1);
check('7 the dry run of the repair repairs nothing', $summary['repaired'], 0);
check('7 the summary line names the dry repair', str_contains(Backfill::summaryLine($summary), 'would repair 1'), true);

// the repair on a placeholder base empties the cc
$m = makeEnv(PLACEHOLDER_SITE_URL);
$actor = $m->services->get('activitypub')->ensureSiteActor();
$row = new FakeActivity([
    'id' => 7,
    'action' => 'Create',
    'type' => 'Note',
    'resource' => 42,
    'actor' => $actor->get('id'),
    'to' => json_encode(['https://www.w3.org/ns/activitystreams#Public']),
    'cc' => json_encode([PLACEHOLDER_SITE_URL . '/activitypub/users/site-admin/followers']),
    'createdon' => 500,
]);
$row->modx = $m;
$m->activities[] = $row;
$summary = backfill($m, ['repair_cc' => true, 'allow_placeholder' => true]);
check('7 the placeholder repair empties the cc', $summary['repaired_to_empty'], 1);
check('7 the placeholder repair repairs nothing', $summary['repaired'], 0);
check('7 the cc is empty', ccOf($m->activities[0]), []);
check('7 the audience is untouched', json_decode($m->activities[0]->get('to'), true), ['https://www.w3.org/ns/activitystreams#Public']);
check('7 the action is untouched', $m->activities[0]->get('action'), 'Create');

echo "--- 8. the publish plugin on a placeholder base ---\n";

$m = makeEnv(PLACEHOLDER_SITE_URL);
$m->services->get('activitypub')->ensureSiteActor();
$m->event->name = 'OnDocPublished';
runPluginEvent($m, ['id' => 42, 'docid' => 42, 'resource' => new FakeResource(['id' => 42, 'createdby' => 1])]);
check('8 the plugin wrote a row', count($m->activities), 1);
check('8 the plugin omits the cc', ccOf($m->activities[0]), []);
check('8 the plugin keeps the audience', json_decode($m->activities[0]->get('to'), true), ['https://www.w3.org/ns/activitystreams#Public']);
check('8 the plugin warns once', count(placeholderWarnings($m)), 1);

$m = makeEnv(PLACEHOLDER_SITE_URL);
$m->services->get('activitypub')->ensureSiteActor();
$m->services->get('activitypub')->overrideSiteUrl(OVERRIDE_SITE_URL);
$m->event->name = 'OnDocPublished';
runPluginEvent($m, ['id' => 42, 'docid' => 42, 'resource' => new FakeResource(['id' => 42, 'createdby' => 1])]);
check('8 the plugin uses the override', ccOf($m->activities[0]), [OVERRIDE_SITE_URL . '/activitypub/users/site-admin/followers']);
check('8 the plugin does not warn', count(placeholderWarnings($m)), 0);

echo "--- 9. the snippet and the command line ---\n";

$m = makeEnv(PLACEHOLDER_SITE_URL);
$m->services->get('activitypub')->ensureSiteActor();
addResource($m, 1);
$out = runSnippet($m, ['dry_run' => 1]);
check('9 the snippet reports the placeholder base', str_contains($out, 'site_url: ' . PLACEHOLDER_SITE_URL . ' (placeholder — followers cc omitted)'), true);
check('9 the snippet names the refusal', str_contains($out, 'refused:'), true);
check('9 the snippet writes nothing', count($m->activities), 0);

$m = makeEnv(PLACEHOLDER_SITE_URL);
$m->services->get('activitypub')->ensureSiteActor();
addResource($m, 1);
$out = runSnippet($m, ['dry_run' => 0, 'site_url' => OVERRIDE_SITE_URL]);
check('9 the snippet honours the site_url property', str_contains($out, 'site_url: ' . OVERRIDE_SITE_URL . ' (override)'), true);
check('9 the snippet writes the row', count($m->activities), 1);
check('9 the snippet writes the followers cc', ccOf($m->activities[0]), [OVERRIDE_SITE_URL . '/activitypub/users/site-admin/followers']);
check('9 the system setting is unchanged', $m->systemSettings['site_url'], PLACEHOLDER_SITE_URL);

$m = makeEnv(PLACEHOLDER_SITE_URL);
$m->services->get('activitypub')->ensureSiteActor();
addResource($m, 1);
$out = runSnippet($m, ['dry_run' => 0, 'allow_placeholder' => 1]);
check('9 the snippet honours allow_placeholder', count($m->activities), 1);
check('9 the snippet writes no cc', ccOf($m->activities[0]), []);

$m = makeEnv(PLACEHOLDER_SITE_URL);
$actor = $m->services->get('activitypub')->ensureSiteActor();
$row = new FakeActivity([
    'id' => 7,
    'action' => 'Create',
    'type' => 'Note',
    'resource' => 42,
    'actor' => $actor->get('id'),
    'to' => json_encode(['https://www.w3.org/ns/activitystreams#Public']),
    'cc' => json_encode([PLACEHOLDER_SITE_URL . '/activitypub/users/site-admin/followers']),
]);
$row->modx = $m;
$m->activities[] = $row;
$out = runSnippet($m, ['dry_run' => 0, 'repair_cc' => 1, 'site_url' => OVERRIDE_SITE_URL]);
check('9 the snippet repairs the cc', ccOf($m->activities[0]), [OVERRIDE_SITE_URL . '/activitypub/users/site-admin/followers']);
check('9 the snippet reports the repair', str_contains($out, 'repaired 1'), true);

// the command line script: the flags and the help text
$cli = (string)file_get_contents(CLI_PATH);
check('9 the CLI knows the site-url flag', str_contains($cli, "case 'site-url':"), true);
check('9 the CLI knows the allow-placeholder flag', str_contains($cli, "'--allow-placeholder'"), true);
check('9 the CLI knows the repair-cc flag', str_contains($cli, "'--repair-cc'"), true);
check('9 the CLI help lists the site-url flag', str_contains($cli, '--site-url=URL'), true);
check('9 the CLI help lists the allow-placeholder flag', str_contains($cli, '--allow-placeholder'), true);
check('9 the CLI help lists the repair-cc flag', str_contains($cli, '--repair-cc'), true);
check('9 the CLI refuses a placeholder base', str_contains($cli, 'refusalMessage'), true);

echo $fail === 0 ? "\nALL CHECKS PASSED\n" : "\n{$fail} CHECK(S) FAILED\n";
exit($fail === 0 ? 0 : 1);

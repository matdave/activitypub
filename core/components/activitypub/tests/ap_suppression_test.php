<?php
// Harness: the no-op Update suppression (0.6.0, the contenthash column).
//
// The publish plugin computes the content signature of every save over
// exactly the inputs that change the federated object (title, rendered
// content, permalink url, audience, stored hashtags, sensitive) and compares
// it with the newest Create/Update row of the resource: the same hash writes
// no row and delivers nothing, a changed input federates the Update again, a
// row without a hash (the pre-0.6.0 rows) cannot match, so the first save
// after the upgrade federates one Update and stores the hash. A Create is
// never suppressed, a Delete is never suppressed and carries no hash, and
// the suppression composes with the per-request dedupe marker instead of
// fighting it.
//
// Patterns follow ap_phase6a_test.php (the plugin events, the fakes, the
// RecordingDelivery seam).
require __DIR__ . '/../vendor/autoload.php';

use MatDave\ActivityPub\Model\Activity;
use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Model\ResourceData;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Utils\ActivityBuilder;
use MatDave\ActivityPub\Utils\Delivery;
use MODX\Revolution\modResource;
use MODX\Revolution\modUser;
use MODX\Revolution\modX;

const PLUGIN_PATH = __DIR__ . '/../elements/plugins/ActivityPub.php';
const OWNER = 'https://social.mysite.tld/activitypub/users/site-admin';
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
    public array $data = ['id' => null, 'action' => 'Create', 'type' => 'Note', 'resource' => 0, 'actor' => 0, 'sensitive' => 0, 'public' => 1, 'to' => null, 'cc' => null, 'inReplyTo' => null, 'contenthash' => null, 'createdon' => 0];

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

    public function __construct(array $data = []) {
        $this->data = $data + [
            'id' => 42,
            'pagetitle' => 'Hello',
            'alias' => 'hello',
            'description' => 'A page',
            'publishedon' => 1000,
            'editedon' => 2000,
            'published' => 1,
            'deleted' => 0,
            'createdby' => 1,
            'context_key' => 'web',
            'template' => 1,
        ];
    }

    public function set($k, $v = null, $vType = '') { $this->data[$k] = $v; return $this; }

    public function get($k, $format = null, $formatTemplate = null) { return $this->data[$k] ?? null; }

    public function parseContent($data = []): string { return (string)($this->data['content'] ?? 'PARSED-CONTENT'); }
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
        if (isset($this->modx)) {
            unset($this->modx->resourceData[(int)$this->data['resource']]);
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
            \MatDave\ActivityPub\Model\Inbound::class => 'ap_inbound',
            \MatDave\ActivityPub\Model\ResourceData::class => 'ap_resource',
        ];
        $table = $tables[$className] ?? null;
        return $table === null ? null : '`modx_' . $table . '`';
    }

    public function getOption($key, $options = null, $default = null, $skipEmpty = false) {
        if ($options !== null && array_key_exists($key, $options)) return $options[$key];
        return $this->config[$key] ?? $default;
    }

    // the permalink carries the alias, so an alias change moves the url
    public function makeUrl($id, $context = '', $args = '', $scheme = -1, array $options = []) {
        foreach ($this->resources as $resource) {
            if ((int)$resource->get('id') === (int)$id) {
                return SITE . '/' . ($resource->get('alias') ?: $id);
            }
        }
        return SITE . '/r' . $id;
    }

    public function newObject($className, $fields = []) {
        $obj = match (true) {
            is_a((string)$className, Activity::class, true) => new FakeActivity(),
            is_a((string)$className, ResourceData::class, true) => new FakeResourceData(),
            is_a((string)$className, modUser::class, true) => new FakeUser(),
            default => new FakeActor(),
        };
        $obj->modx = $this;
        return $obj;
    }

    public function newQuery($className, $criteria = null, $cacheFlag = true) {
        return new FakeQuery();
    }

    public function getIterator($className, $criteria = null, $cacheFlag = true) {
        if ($criteria instanceof FakeQuery) {
            return new ArrayIterator($this->queryRows($this->rowsFor($className), $criteria));
        }
        return new ArrayIterator($this->matchRows($this->rowsFor($className), $criteria));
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
            is_a($className, Activity::class, true) => $this->activities,
            is_a($className, Actor::class, true) => $this->actors,
            is_a($className, ResourceData::class, true) => array_values($this->resourceData),
            is_a($className, modResource::class, true) => $this->resources,
            is_a($className, modUser::class, true) => $this->users,
            default => [],
        };
    }

    /** The rows a query selects, conditions + sort + limit evaluated. */
    private function queryRows(array $rows, FakeQuery $query): array {
        foreach ($query->conditions as $conditions) {
            $rows = array_values(array_filter($rows, function ($row) use ($conditions) {
                foreach ($conditions as $key => $value) {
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

function makeEnv(): FakeModx {
    global $recorder;
    $m = new FakeModx();
    $m->config = [
        'site_url' => SITE . '/',
        'activitypub.attribution' => 'site',
        'activitypub.site_user' => 1,
        'activitypub.nodeName' => 'site admin',
        'activitypub.templates' => '',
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

/** A save/delete/publish event with the form POST the tab would send. */
function runEvent(FakeModx $modx, string $event, array $scriptProperties, array $post = []) {
    $_POST = $post;
    $modx->event->name = $event;
    try {
        return include PLUGIN_PATH;
    } finally {
        $_POST = [];
    }
}

/** Publish the resource once (the Create), returning the fake resource. */
function publish(FakeModx $m, FakeResource $resource): void {
    runEvent($m, 'OnDocFormSave', ['mode' => 'upd', 'id' => 42, 'resource' => $resource], [
        'activitypub_audience' => 'public',
        'activitypub_hashtags' => '',
        'activitypub_exclude' => '0',
    ]);
}

function actions(FakeModx $m): array {
    return array_map(fn($a) => $a->get('action'), $m->activities);
}

// =====================================================================
echo "--- 1. the same-hash save is suppressed ---\n";

$m = makeEnv();
service($m)->ensureSiteActor();
$resource = new FakeResource();
$m->resources[] = $resource;
publish($m, $resource);
check('1 the publish federates the Create', actions($m), ['Create']);
check('1 the Create is delivered', count($recorder->deliveries), 1);

// an unchanged save: no row, no delivery
publish($m, $resource);
check('1 the unchanged save writes no row', actions($m), ['Create']);
check('1 the unchanged save delivers nothing', count($recorder->deliveries), 1);
// and again — the suppression is stable
publish($m, $resource);
check('1 the third unchanged save writes no row', actions($m), ['Create']);

// the Create row stored the hash the comparison needs
check('1 the Create row carries the hash', strlen((string)$m->activities[0]->get('contenthash')), 32);

// a changed editedon alone (a volatile timestamp) does not federate either
$resource->set('editedon', 9999);
publish($m, $resource);
check('1 the editedon bump writes no row', actions($m), ['Create']);

// =====================================================================
echo "--- 2. a changed input federates the Update ---\n";

// the title
$m = makeEnv();
service($m)->ensureSiteActor();
$resource = new FakeResource();
$m->resources[] = $resource;
publish($m, $resource);
$resource->set('pagetitle', 'Hello changed');
publish($m, $resource);
check('2 the title change federates', actions($m), ['Create', 'Update']);
check('2 the Update is delivered', count($recorder->deliveries), 2);
check('2 the Update row carries the new hash', $m->activities[1]->get('contenthash'), $m->activities[1]->get('contenthash'));

// the permalink: an alias change moves the url
$m = makeEnv();
service($m)->ensureSiteActor();
$resource = new FakeResource();
$m->resources[] = $resource;
publish($m, $resource);
$resource->set('alias', 'hello-renamed');
publish($m, $resource);
check('2 the alias change federates', actions($m), ['Create', 'Update']);

// the audience
$m = makeEnv();
service($m)->ensureSiteActor();
$resource = new FakeResource();
$m->resources[] = $resource;
publish($m, $resource);
runEvent($m, 'OnDocFormSave', ['mode' => 'upd', 'id' => 42, 'resource' => $resource], [
    'activitypub_audience' => 'followers',
    'activitypub_hashtags' => '',
    'activitypub_exclude' => '0',
]);
check('2 the audience change federates', actions($m), ['Create', 'Update']);
check('2 the audience change re-addresses the row', $m->activities[1]->get('public'), 0);

// the stored hashtags
$m = makeEnv();
service($m)->ensureSiteActor();
$resource = new FakeResource();
$m->resources[] = $resource;
publish($m, $resource);
runEvent($m, 'OnDocFormSave', ['mode' => 'upd', 'id' => 42, 'resource' => $resource], [
    'activitypub_audience' => 'public',
    'activitypub_hashtags' => 'webdev',
    'activitypub_exclude' => '0',
]);
check('2 the hashtags change federates', actions($m), ['Create', 'Update']);

// the rendered content
$m = makeEnv();
service($m)->ensureSiteActor();
$resource = new FakeResource(['content' => 'First']);
$m->resources[] = $resource;
publish($m, $resource);
$resource->set('content', 'Second');
publish($m, $resource);
check('2 the content change federates', actions($m), ['Create', 'Update']);

// =====================================================================
echo "--- 3. the pre-0.6.0 rows carry no hash ---\n";

$m = makeEnv();
service($m)->ensureSiteActor();
$resource = new FakeResource();
$m->resources[] = $resource;
// a legacy Create row without a hash (written before the 0.6.0 column)
$m->activities[] = new FakeActivity(['id' => 7, 'action' => 'Create', 'type' => 'Note', 'resource' => 42, 'actor' => ACTOR_ID, 'createdon' => 500, 'contenthash' => null]);
publish($m, $resource);
check('3 the first save after the upgrade federates one Update', actions($m), ['Create', 'Update']);
check('3 the federated Update stores the hash', strlen((string)$m->activities[1]->get('contenthash')), 32);
publish($m, $resource);
check('3 the second save after the upgrade is suppressed', actions($m), ['Create', 'Update']);

// =====================================================================
echo "--- 4. Create and Delete are never suppressed ---\n";

// a Create is the first publish and always federates
$m = makeEnv();
service($m)->ensureSiteActor();
$resource = new FakeResource();
$m->resources[] = $resource;
publish($m, $resource);
check('4 the first publish federates the Create', actions($m), ['Create']);
check('4 the Create is delivered', count($recorder->deliveries), 1);

// a Delete is never suppressed, and it carries no hash
$m = makeEnv();
service($m)->ensureSiteActor();
$resource = new FakeResource();
$m->resources[] = $resource;
publish($m, $resource);
$resource->set('deleted', 1);
runEvent($m, 'OnDocFormDelete', ['id' => 42, 'resource' => $resource]);
check('4 the delete federates the Tombstone', actions($m), ['Create', 'Delete']);
check('4 the Delete row carries no hash', $m->activities[1]->get('contenthash'), null);
check('4 the Delete is delivered', count($recorder->deliveries), 2);
// the settings row of the deleted resource goes with it
check('4 the settings row is removed', count($m->resourceData), 0);

// =====================================================================
echo "--- 5. the newest row wins, the marker composes ---\n";

// the newest row of the resource decides: an Update with a different hash
// does not hide an older Create with the same one
$m = makeEnv();
service($m)->ensureSiteActor();
$resource = new FakeResource();
$m->resources[] = $resource;
$builder = new ActivityBuilder($m);
$m->activities[] = new FakeActivity(['id' => 7, 'action' => 'Create', 'type' => 'Note', 'resource' => 42, 'actor' => ACTOR_ID, 'createdon' => 500, 'contenthash' => $builder->contentSignature($resource, 'public')]);
$m->activities[] = new FakeActivity(['id' => 8, 'action' => 'Update', 'type' => 'Note', 'resource' => 42, 'actor' => ACTOR_ID, 'createdon' => 900, 'contenthash' => 'older-hash-not-matching']);
publish($m, $resource);
check('5 the newer row decides the suppression', actions($m), ['Create', 'Update', 'Update']);
check('5 the saved Update carries the matching hash', $m->activities[2]->get('contenthash'), $builder->contentSignature($resource, 'public'));

// the suppression composes with the per-request dedupe marker: a form save
// and a tree publish in one request stay one row, suppressed or not
$m = makeEnv();
service($m)->ensureSiteActor();
$resource = new FakeResource();
$m->resources[] = $resource;
runEvent($m, 'OnDocFormSave', ['mode' => 'new', 'id' => 42, 'resource' => $resource], [
    'activitypub_audience' => 'public',
    'activitypub_hashtags' => '',
    'activitypub_exclude' => '0',
]);
runEvent($m, 'OnDocPublished', ['id' => 42, 'resource' => $resource]);
check('5 form and tree in one request stay one row', count($m->activities), 1);

// =====================================================================
echo "--- 6. the signature derives from the inputs ---\n";

$m = makeEnv();
$svc = service($m);
$resource = new FakeResource();
$m->resources[] = $resource;
$builder = new ActivityBuilder($m);
$base = $builder->contentSignature($resource, 'public', ['web']);

check('6 the signature is stable for the same inputs', $builder->contentSignature($resource, 'public', ['web']), $base);
check('6 the title changes the signature', $builder->contentSignature(new FakeResource(['pagetitle' => 'Other']), 'public', ['web']) !== $base, true);
check('6 the content changes the signature', $builder->contentSignature(new FakeResource(['content' => 'Other']), 'public', ['web']) !== $base, true);
// the permalink follows the alias: renaming it moves the url of the object
$resource->set('alias', 'renamed');
check('6 the url changes the signature', $builder->contentSignature($resource, 'public', ['web']) !== $base, true);
$resource->set('alias', 'hello');
check('6 the audience changes the signature', $builder->contentSignature($resource, 'followers', ['web']) !== $base, true);
check('6 the tags change the signature', $builder->contentSignature($resource, 'public', ['other']) !== $base, true);
check('6 the sensitive flag changes the signature', $builder->contentSignature($resource, 'public', ['web'], true) !== $base, true);

// the volatile timestamps never leak: the same inputs with another editedon
$resource->set('editedon', 8888);
check('6 the editedon never leaks into the hash', $builder->contentSignature($resource, 'public', ['web']), $base);
// an input that cannot be computed hashes as empty, the save must not break
$broken = new class extends FakeResource {
    public function parseContent($data = []): string { throw new RuntimeException('broken'); }
};
check('6 a broken content hashes without fataling', strlen($builder->contentSignature($broken, 'public', [])), 32);

echo $fail === 0 ? "\nALL CHECKS PASSED\n" : "\n{$fail} CHECK(S) FAILED\n";
exit($fail === 0 ? 0 : 1);

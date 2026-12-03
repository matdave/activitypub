<?php
// Phase 6a harness: the Accept federated when a follower is manually approved
// from the manager (real processor + real service over a recorded delivery
// seam), tree Publish/Unpublish federation with the per-request dedupe (real
// plugin file), and the activitypub.base_path normalization. Patterns follow
// ap_phase5a_test.php and ap_phase3_test.php.
require __DIR__ . '/../vendor/autoload.php';

use MatDave\ActivityPub\Model\Activity;
use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Model\Follower;
use MatDave\ActivityPub\Model\ResourceData;
use MatDave\ActivityPub\Processors\Follower\UpdateFromGrid;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Utils\ActivityBuilder;
use MatDave\ActivityPub\Utils\Delivery;
use MODX\Revolution\Error\modError;
use MODX\Revolution\modResource;
use MODX\Revolution\modUser;
use MODX\Revolution\modX;
use MODX\Revolution\Processors\ProcessorResponse;

const PLUGIN_PATH = __DIR__ . '/../elements/plugins/ActivityPub.php';
// same owner the 3b harness uses for the auto-approval Accept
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

    public function fromArray($fldarray, $keyPrefix = '', $setPrimaryKeys = false, $rawValues = false, $adhocValues = false) {
        foreach ((array)$fldarray as $k => $v) {
            $this->data[$k] = $v;
        }
        return $this;
    }

    public function validate(array $options = []) { return true; }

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
    public ?string $tv = null; // null = TV not attached at all (the pre-0.6.0 state)

    public function __construct(array $data = []) { $this->data = $data + ['id' => 42, 'pagetitle' => 'Hello', 'description' => 'A page', 'publishedon' => 1000, 'editedon' => 2000, 'published' => 1, 'deleted' => 0, 'createdby' => 2]; }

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

// The query of the suppression and tags lookups, conditions + sort + limit
// captured for the FakeModx::getIterator evaluation.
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

    public function __construct() {
        $this->event = new stdClass();
        $this->event->name = '';
        $this->services = new FakeServices();
        $this->lexicon = new FakeLexicon();
        $this->error = new modError($this);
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

    public function getIterator($className, $criteria = null, $cacheFlag = true) {
        if ($criteria instanceof FakeQuery) {
            return new ArrayIterator($this->queryRows($this->rowsFor($className), $criteria));
        }
        return new ArrayIterator($this->matchRows($this->rowsFor($className), $criteria));
    }

    public function newQuery($className, $criteria = null, $cacheFlag = true) {
        return new FakeQuery();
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

    private function matchRows(array $rows, $criteria): array {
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

/** Delivery seam double: records fetches, inbox posts and batch deliveries. */
class RecordingDelivery extends Delivery
{
    public FakeModx $fake;
    public array $fetched = [];
    public array $inboxPosts = [];
    public array $deliveries = [];
    /** document returned by the next fetchActor call */
    public ?array $nextFetch = null;
    public array $nextInboxResult = ['ok' => true, 'status' => 202, 'error' => null];

    public function __construct(FakeModx $modx) {
        parent::__construct($modx);
        $this->fake = $modx;
    }

    public function deliver(Activity $activity, Actor $actor, ?array $activityDoc = null, ?array $recipients = null): array {
        $this->deliveries[] = ['activity' => $activity->get('id'), 'actor' => $actor->get('id')];
        return [];
    }

    public function fetchActor(string $url): ?array {
        $this->fetched[] = $url;
        return $this->nextFetch;
    }

    public function deliverToInbox(string $inbox, array $doc, Actor $actor): array {
        $this->inboxPosts[] = ['inbox' => $inbox, 'doc' => $doc, 'actor' => $actor->get('id')];
        return $this->nextInboxResult;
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

function runP(string $class, FakeModx $m, array $props = []): ProcessorResponse {
    $m->error->reset();
    return $class::getInstance($m, $class, $props)->run();
}

function runPluginEvent(FakeModx $modx, array $scriptProperties) {
    return include PLUGIN_PATH;
}

/** @var RecordingDelivery|null the delivery seam injected into the service */
$recorder = null;

function makeEnv(string $attribution = 'site'): FakeModx {
    global $recorder;
    $m = new FakeModx();
    $m->config = ['site_url' => 'https://social.mysite.tld/', 'activitypub.attribution' => $attribution, 'activitypub.site_user' => 1, 'activitypub.nodeName' => 'site admin'];
    $m->users[] = new FakeUser(['id' => 1, 'username' => 'admin']);
    $m->users[] = new FakeUser(['id' => 2, 'username' => 'jane']);
    $svc = (new ReflectionClass(Service::class))->newInstanceWithoutConstructor();
    $svc->modx = $m;
    $recorder = new RecordingDelivery($m);
    $svc->setDelivery($recorder);
    $m->services->items['activitypub'] = $svc;
    return $m;
}

function makeLogin(FakeModx $m, int $id = 1) {
    $user = new FakeUser(['id' => $id, 'username' => 'manager']);
    $m->user = $user;
    return $user;
}

/** The exact Accept shape ap_phase3b_test.php asserts for auto-approved follows. */
function expectedAccept(string $followerUri, string $owner): array {
    return [
        '@context' => ActivityBuilder::CONTEXT,
        'id' => $owner . '#accepts/followers/' . md5($followerUri),
        'type' => 'Accept',
        'actor' => $owner,
        'object' => ['type' => 'Follow', 'actor' => $followerUri, 'object' => $owner],
        'to' => [$followerUri],
    ];
}

// =====================================================================
echo "--- 1. Service::normalizeBasePath ---\n";
check('1 null falls back', Service::normalizeBasePath(null), '/activitypub');
check('1 empty falls back', Service::normalizeBasePath(''), '/activitypub');
check('1 slash-only falls back', Service::normalizeBasePath('/'), '/activitypub');
check('1 missing leading slash', Service::normalizeBasePath('activitypub'), '/activitypub');
check('1 already normalized', Service::normalizeBasePath('/activitypub'), '/activitypub');
check('1 trailing slash removed', Service::normalizeBasePath('/activitypub/'), '/activitypub');
check('1 nested path kept', Service::normalizeBasePath('/api/base/'), '/api/base');
check('1 nested path without slashes', Service::normalizeBasePath('api/base'), '/api/base');
check('1 double slashes collapse', Service::normalizeBasePath('//fed//'), '/fed');
check('1 default constant', Service::DEFAULT_BASE_PATH, '/activitypub');

// =====================================================================
echo "--- 2. Accept federated on manual approval ---\n";
$m = makeEnv();
makeLogin($m);
$actor = $m->services->get('activitypub')->ensureSiteActor();
$follower = new FakeFollower(['actor' => $actor->get('id'), 'user' => 'https://remote.example/bob', 'approved' => 0, 'id' => 1]);
$follower->modx = $m;
$m->followers[] = $follower;
$recorder->nextFetch = ['id' => 'https://remote.example/bob', 'inbox' => 'https://remote.example/bob/inbox'];
$response = runP(UpdateFromGrid::class, $m, ['data' => json_encode(['id' => 1, 'approved' => true])])->response;
check('2 approve succeeds', $response['success'], true);
check('2 approved saved', $follower->get('approved'), 1);
check('2 the follower uri was fetched', $recorder->fetched, ['https://remote.example/bob']);
check('2 exactly one Accept posted', count($recorder->inboxPosts), 1);
check('2 Accept inbox', $recorder->inboxPosts[0]['inbox'] ?? null, 'https://remote.example/bob/inbox');
check('2 Accept actor fk', $recorder->inboxPosts[0]['actor'] ?? null, $actor->get('id'));
check('2 Accept byte-identical to the 3b shape', $recorder->inboxPosts[0]['doc'] ?? null, expectedAccept('https://remote.example/bob', OWNER));

// transition-only sending
$response = runP(UpdateFromGrid::class, $m, ['data' => json_encode(['id' => 1, 'approved' => true])])->response;
check('2 re-approve succeeds', $response['success'], true);
check('2 re-approve sends nothing', count($recorder->inboxPosts), 1);
$response = runP(UpdateFromGrid::class, $m, ['data' => json_encode(['id' => 1, 'approved' => '0'])])->response;
check('2 unapprove succeeds', $response['success'], true);
check('2 unapprove sends nothing', count($recorder->inboxPosts), 1);
$response = runP(UpdateFromGrid::class, $m, ['data' => json_encode(['id' => 1])])->response;
check('2 no approved field succeeds', $response['success'], true);
check('2 no transition sends nothing', count($recorder->inboxPosts), 1);
// 0 -> 1 again after an unapprove re-federates
$recorder->nextFetch = ['id' => 'https://remote.example/bob', 'inbox' => 'https://remote.example/bob/inbox'];
$response = runP(UpdateFromGrid::class, $m, ['data' => json_encode(['id' => 1, 'approved' => true])])->response;
check('2 re-approval after unapprove succeeds', $response['success'], true);
check('2 re-approval after unapprove sends again', count($recorder->inboxPosts), 2);

echo "--- 3. the base_path setting builds the Accept owner ---\n";
$m = makeEnv();
$m->config['activitypub.base_path'] = 'federation';
makeLogin($m);
$actor = $m->services->get('activitypub')->ensureSiteActor();
$follower = new FakeFollower(['actor' => $actor->get('id'), 'user' => 'https://remote.example/bob', 'approved' => 0, 'id' => 1]);
$follower->modx = $m;
$m->followers[] = $follower;
$recorder->nextFetch = ['id' => 'https://remote.example/bob', 'inbox' => 'https://remote.example/bob/inbox'];
$response = runP(UpdateFromGrid::class, $m, ['data' => json_encode(['id' => 1, 'approved' => true])])->response;
check('3 approve succeeds', $response['success'], true);
$owner = 'https://social.mysite.tld/federation/users/site-admin';
check('3 Accept carries the configured base path', $recorder->inboxPosts[0]['doc'] ?? null, expectedAccept('https://remote.example/bob', $owner));

echo "--- 4. approval tolerates delivery failures ---\n";
$m = makeEnv();
makeLogin($m);
$actor = $m->services->get('activitypub')->ensureSiteActor();
$follower = new FakeFollower(['actor' => $actor->get('id'), 'user' => 'https://remote.example/bob', 'approved' => 0, 'id' => 1]);
$follower->modx = $m;
$m->followers[] = $follower;
// unfetchable remote actor
$recorder->nextFetch = null;
$response = runP(UpdateFromGrid::class, $m, ['data' => json_encode(['id' => 1, 'approved' => true])])->response;
check('4 approve succeeds without a remote actor', $response['success'], true);
check('4 approved saved anyway', $follower->get('approved'), 1);
check('4 fetch warned', count(array_filter($m->logs, fn($log) => $log[0] === modX::LOG_LEVEL_WARN && str_contains($log[1], 'could not be fetched'))), 1);
check('4 nothing posted', count($recorder->inboxPosts), 0);
// remote actor without an inbox
$follower2 = new FakeFollower(['actor' => $actor->get('id'), 'user' => 'https://remote.example/carol', 'approved' => 0, 'id' => 2]);
$follower2->modx = $m;
$m->followers[] = $follower2;
$recorder->nextFetch = ['id' => 'https://remote.example/carol'];
$response = runP(UpdateFromGrid::class, $m, ['data' => json_encode(['id' => 2, 'approved' => true])])->response;
check('4 approve succeeds without an inbox', $response['success'], true);
check('4 no inbox warned', count(array_filter($m->logs, fn($log) => $log[0] === modX::LOG_LEVEL_WARN && str_contains($log[1], 'exposes no inbox'))), 1);
// transport failure on the POST itself
$follower3 = new FakeFollower(['actor' => $actor->get('id'), 'user' => 'https://remote.example/erin', 'approved' => 0, 'id' => 3]);
$follower3->modx = $m;
$m->followers[] = $follower3;
$recorder->nextFetch = ['id' => 'https://remote.example/erin', 'inbox' => 'https://remote.example/erin/inbox'];
$recorder->nextInboxResult = ['ok' => false, 'status' => 500, 'error' => 'HTTP status 500'];
$response = runP(UpdateFromGrid::class, $m, ['data' => json_encode(['id' => 3, 'approved' => true])])->response;
check('4 approve succeeds on a failed POST', $response['success'], true);
check('4 POST failure warned', count(array_filter($m->logs, fn($log) => $log[0] === modX::LOG_LEVEL_WARN && str_contains($log[1], 'was not accepted'))), 1);
// a follower row whose actor is gone
$follower4 = new FakeFollower(['actor' => 999, 'user' => 'https://remote.example/solo', 'approved' => 0, 'id' => 4]);
$follower4->modx = $m;
$m->followers[] = $follower4;
$response = runP(UpdateFromGrid::class, $m, ['data' => json_encode(['id' => 4, 'approved' => true])])->response;
check('4 approve succeeds with a missing actor', $response['success'], true);
check('4 missing actor warned', count(array_filter($m->logs, fn($log) => $log[0] === modX::LOG_LEVEL_WARN && str_contains($log[1], 'references a missing actor'))), 1);

echo "--- 5. the delivery seam reset goes back to lazy ---\n";
$m = makeEnv();
makeLogin($m);
$svc = $m->services->get('activitypub');
$first = $recorder;
$svc->setDelivery(null);
$second = new RecordingDelivery($m);
$svc->setDelivery($second);
$actor = $svc->ensureSiteActor();
$follower = new FakeFollower(['actor' => $actor->get('id'), 'user' => 'https://remote.example/bob', 'approved' => 0, 'id' => 1]);
$follower->modx = $m;
$m->followers[] = $follower;
$second->nextFetch = ['id' => 'https://remote.example/bob', 'inbox' => 'https://remote.example/bob/inbox'];
runP(UpdateFromGrid::class, $m, ['data' => json_encode(['id' => 1, 'approved' => true])]);
check('5 the new recorder received the Accept', count($second->inboxPosts), 1);
check('5 the old recorder stayed empty', $first->inboxPosts, []);

// =====================================================================
echo "--- 6. plugin: tree publish -> Create ---\n";
$m = makeEnv();
$svc = $m->services->get('activitypub');
$siteActor = $svc->ensureSiteActor();
$m->event->name = 'OnDocPublished';
runPluginEvent($m, ['id' => 42, 'docid' => 42, 'resource' => new FakeResource()]);
check('6 one row saved', count($m->activities), 1);
check('6 action Create', $m->activities[0]->get('action'), 'Create');
check('6 object type Note', $m->activities[0]->get('type'), 'Note');
check('6 resource fk', $m->activities[0]->get('resource'), 42);
check('6 actor fk = site actor', $m->activities[0]->get('actor'), $siteActor->get('id'));
check('6 to json', json_decode($m->activities[0]->get('to'), true), ['https://www.w3.org/ns/activitystreams#Public']);
check('6 cc json', json_decode($m->activities[0]->get('cc'), true), [OWNER . '/followers']);
check('6 one delivery', count($recorder->deliveries), 1);

echo "--- 7. plugin: form save + OnDocPublished in one request -> one row ---\n";
$m = makeEnv();
$svc = $m->services->get('activitypub');
$svc->ensureSiteActor();
$resource = new FakeResource();
$m->event->name = 'OnDocFormSave';
runPluginEvent($m, ['mode' => 'new', 'id' => 42, 'resource' => $resource]);
$m->event->name = 'OnDocPublished';
runPluginEvent($m, ['id' => 42, 'docid' => 42, 'resource' => $resource]);
check('7 exactly one activity row', count($m->activities), 1);
check('7 exactly one delivery', count($recorder->deliveries), 1);
check('7 the row is a Create', $m->activities[0]->get('action'), 'Create');
// the reverse order dedupes too
$m = makeEnv();
$m->services->get('activitypub')->ensureSiteActor();
$resource = new FakeResource();
$m->event->name = 'OnDocPublished';
runPluginEvent($m, ['id' => 42, 'docid' => 42, 'resource' => $resource]);
$m->event->name = 'OnDocFormSave';
runPluginEvent($m, ['mode' => 'new', 'id' => 42, 'resource' => $resource]);
check('7 reverse order one row', count($m->activities), 1);

echo "--- 8. plugin: unchanged saves federate nothing, a change does ---\n";
$m = makeEnv();
$m->services->get('activitypub')->ensureSiteActor();
$resource = new FakeResource();
$m->event->name = 'OnDocFormSave';
runPluginEvent($m, ['mode' => 'new', 'id' => 42, 'resource' => $resource]);
runPluginEvent($m, ['mode' => 'upd', 'id' => 42, 'resource' => $resource]);
runPluginEvent($m, ['mode' => 'upd', 'id' => 42, 'resource' => $resource]);
check('8 the unchanged saves stay at the Create row', count($m->activities), 1);
check('8 the stored row is the Create', $m->activities[0]->get('action'), 'Create');
$resource->set('pagetitle', 'Hello changed');
runPluginEvent($m, ['mode' => 'upd', 'id' => 42, 'resource' => $resource]);
check('8 the changed content records the Update', count($m->activities), 2);
check('8 latest action Update', $m->activities[1]->get('action'), 'Update');
// the content hash rides the rows so the next save can compare again
check('8 the Create row carries the hash', strlen((string)$m->activities[0]->get('contenthash')), 32);
check('8 the Update row carries the hash', strlen((string)$m->activities[1]->get('contenthash')), 32);

echo "--- 9. plugin: sequential saves with different states in one request both record ---\n";
$m = makeEnv();
$m->services->get('activitypub')->ensureSiteActor();
$resource = new FakeResource();
$m->event->name = 'OnDocFormSave';
runPluginEvent($m, ['mode' => 'new', 'id' => 42, 'resource' => $resource]);
$resource->set('deleted', 1);
$m->event->name = 'OnDocFormDelete';
runPluginEvent($m, ['id' => 42, 'resource' => $resource]);
check('9 live save and delete both recorded', count($m->activities), 2);
check('9 delete row action', $m->activities[1]->get('action'), 'Delete');
check('9 delete row type Tombstone', $m->activities[1]->get('type'), 'Tombstone');

echo "--- 10. plugin: tree unpublish -> Delete ---\n";
$m = makeEnv();
$svc = $m->services->get('activitypub');
$svc->ensureSiteActor();
$resource = new FakeResource();
$m->event->name = 'OnDocFormSave';
runPluginEvent($m, ['mode' => 'new', 'id' => 42, 'resource' => $resource]);
$resource->set('published', 0);
$m->event->name = 'OnDocUnPublished';
runPluginEvent($m, ['id' => 42, 'docid' => 42, 'resource' => $resource]);
check('10 rows retained + tombstone', count($m->activities), 2);
check('10 action Delete', $m->activities[1]->get('action'), 'Delete');
check('10 type Tombstone', $m->activities[1]->get('type'), 'Tombstone');
check('10 create row untouched', $m->activities[0]->get('action'), 'Create');

echo "--- 11. plugin: form unpublish + OnDocUnPublished in one request -> one row ---\n";
$m = makeEnv();
$m->services->get('activitypub')->ensureSiteActor();
$resource = new FakeResource();
$m->event->name = 'OnDocFormSave';
runPluginEvent($m, ['mode' => 'new', 'id' => 42, 'resource' => $resource]);
$resource->set('published', 0);
runPluginEvent($m, ['mode' => 'upd', 'id' => 42, 'resource' => $resource]);
$m->event->name = 'OnDocUnPublished';
runPluginEvent($m, ['id' => 42, 'docid' => 42, 'resource' => $resource]);
check('11 exactly one tombstone', count(array_filter($m->activities, fn($a) => $a->get('action') === 'Delete')), 1);
check('11 two rows total', count($m->activities), 2);
// form delete + OnDocFormDelete in one request -> one row
$m = makeEnv();
$m->services->get('activitypub')->ensureSiteActor();
$resource = new FakeResource();
$m->event->name = 'OnDocFormSave';
runPluginEvent($m, ['mode' => 'new', 'id' => 42, 'resource' => $resource]);
$resource->set('deleted', 1);
runPluginEvent($m, ['mode' => 'upd', 'id' => 42, 'resource' => $resource]);
$m->event->name = 'OnDocFormDelete';
runPluginEvent($m, ['id' => 42, 'resource' => $resource]);
check('11 form delete deduped', count(array_filter($m->activities, fn($a) => $a->get('action') === 'Delete')), 1);
check('11 form delete two rows total', count($m->activities), 2);

echo "--- 12. plugin: the opt-out migrates from the TV and is reversible on the tab ---\n";
$m = makeEnv();
$svc = $m->services->get('activitypub');
$svc->ensureSiteActor();
$resource = new FakeResource();
$resource->tv = '1';
$m->event->name = 'OnDocPublished';
runPluginEvent($m, ['id' => 42, 'docid' => 42, 'resource' => $resource]);
check('12 the checked TV migrates and skips the tree publish', count($m->activities), 0);
check('12 the exclusion is stored in ap_resource', (int)($m->resourceData[42]->get('exclude') ?? 0), 1);
$resource->tv = null;
runPluginEvent($m, ['id' => 42, 'docid' => 42, 'resource' => $resource]);
check('12 the migrated row still skips without the TV', count($m->activities), 0);
// the tab un-includes: the tab posts the unchecked checkbox, the row governs
$_POST = ['activitypub_exclude' => '0'];
$m->event->name = 'OnDocFormSave';
runPluginEvent($m, ['mode' => 'upd', 'id' => 42, 'resource' => $resource]);
$_POST = [];
check('12 the tab un-includes', count($m->activities), 1);
check('12 the row carries the unchecked flag', (int)$m->resourceData[42]->get('exclude'), 0);
$m = makeEnv();
$m->services->items = [];
$m->event->name = 'OnDocPublished';
runPluginEvent($m, ['id' => 42, 'docid' => 42, 'resource' => new FakeResource()]);
check('12 no service, no row, no crash', count($m->activities), 0);

echo "--- 13. plugin: base_path setting builds the owner ---\n";
$m = makeEnv();
$m->config['activitypub.base_path'] = 'fed';
$m->services->get('activitypub')->ensureSiteActor();
$m->event->name = 'OnDocPublished';
runPluginEvent($m, ['id' => 42, 'docid' => 42, 'resource' => new FakeResource()]);
check('13 cc carries the configured base path', json_decode($m->activities[0]->get('cc'), true), ['https://social.mysite.tld/fed/users/site-admin/followers']);

echo "--- 14. plugin re-included in same request -> no redeclare fatal ---\n";
// the marker dedupes after a CHANGED save federated its Update
$m = makeEnv();
$m->services->get('activitypub')->ensureSiteActor();
$m->event->name = 'OnDocFormSave';
$resource = new FakeResource();
runPluginEvent($m, ['mode' => 'new', 'id' => 42, 'resource' => $resource]);
$resource->set('pagetitle', 'Hello v2');
runPluginEvent($m, ['mode' => 'upd', 'id' => 42, 'resource' => $resource]);
$m->event->name = 'OnDocPublished';
runPluginEvent($m, ['id' => 42, 'docid' => 42, 'resource' => $resource]);
check('14 three invocations ok, third deduped', count($m->activities), 2);
// an unchanged second save federates nothing, and the marker still dedupes
$m = makeEnv();
$m->services->get('activitypub')->ensureSiteActor();
$m->event->name = 'OnDocFormSave';
$resource = new FakeResource();
runPluginEvent($m, ['mode' => 'new', 'id' => 42, 'resource' => $resource]);
runPluginEvent($m, ['mode' => 'upd', 'id' => 42, 'resource' => $resource]);
$m->event->name = 'OnDocPublished';
runPluginEvent($m, ['id' => 42, 'docid' => 42, 'resource' => $resource]);
check('14 unchanged saves and the marker compose to one row', count($m->activities), 1);

echo $fail === 0 ? "\nALL CHECKS PASSED\n" : "\n{$fail} CHECK(S) FAILED\n";
exit($fail === 0 ? 0 : 1);

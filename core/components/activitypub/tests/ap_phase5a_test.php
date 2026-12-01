<?php
// Phase 5a harness: the manager CRUD processors (actor create/update/remove,
// follower approve, inbound and activity removal, the user combo). The fake
// modX drives the real MODX 3 base processors without a database. Pattern
// follows ap_phase4c_test.php.
require __DIR__ . '/../vendor/autoload.php';

use MatDave\ActivityPub\Model\Activity;
use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Model\Follower;
use MatDave\ActivityPub\Model\Inbound;
use MatDave\ActivityPub\Model\User;
use MatDave\ActivityPub\Processors\Actor\Create as ActorCreate;
use MatDave\ActivityPub\Processors\Actor\GetList as ActorGetList;
use MatDave\ActivityPub\Processors\Actor\Remove as ActorRemove;
use MatDave\ActivityPub\Processors\Actor\RemoveMultiple as ActorRemoveMultiple;
use MatDave\ActivityPub\Processors\Actor\UpdateFromGrid as ActorUpdateFromGrid;
use MatDave\ActivityPub\Processors\Activity\GetList as ActivityGetList;
use MatDave\ActivityPub\Processors\Activity\Remove as ActivityRemove;
use MatDave\ActivityPub\Processors\Activity\RemoveMultiple as ActivityRemoveMultiple;
use MatDave\ActivityPub\Processors\Combo\ActorType as ComboActorType;
use MatDave\ActivityPub\Processors\Follower\GetList as FollowerGetList;
use MatDave\ActivityPub\Processors\Follower\Remove as FollowerRemove;
use MatDave\ActivityPub\Processors\Follower\RemoveMultiple as FollowerRemoveMultiple;
use MatDave\ActivityPub\Processors\Follower\UpdateFromGrid as FollowerUpdateFromGrid;
use MatDave\ActivityPub\Processors\Inbound\GetList as InboundGetList;
use MatDave\ActivityPub\Processors\Inbound\Remove as InboundRemove;
use MatDave\ActivityPub\Processors\Inbound\RemoveMultiple as InboundRemoveMultiple;
use MatDave\ActivityPub\Processors\User\GetList as UserGetList;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Utils\ActivityBuilder;
use MatDave\ActivityPub\Utils\Delivery;
use MODX\Revolution\Error\modError;
use MODX\Revolution\modResource;
use MODX\Revolution\modUserProfile;
use MODX\Revolution\modUser;
use MODX\Revolution\modX;
use MODX\Revolution\Processors\ProcessorResponse;

// ---------- fakes ----------

trait FakeRowMethods
{
    public FakeModx $modx;
    /** Values of the joined aliases, keyed by alias, filled by FakeQuery */
    public array $joined = [];

    public function __construct(array $data = []) { $this->data = $data + $this->data; }

    public function set($k, $v = null, $vType = '') { $this->data[$k] = $v; return $this; }

    public function get($k, $format = null, $formatTemplate = null) {
        if (str_contains((string)$k, '.')) {
            [$alias, $field] = explode('.', (string)$k, 2);
            $related = $this->joined[$alias] ?? null;
            return $related === null ? null : $related->get($field);
        }
        return $this->data[$k] ?? null;
    }

    public function toArray($keyPrefix = '', $rawValues = false, $excludeLazy = false, $includeRelated = false) {
        return $this->data;
    }

    public function fromArray($fldarray, $keyPrefix = '', $setPrimaryKeys = false, $rawValues = false, $adhocValues = false) {
        foreach ((array)$fldarray as $k => $v) {
            $this->data[$k] = $v;
        }
        return $this;
    }

    public function validate(array $options = []) { return true; }

    public function isNew() { return !isset($this->data['id']); }
}

class FakeActor extends Actor
{
    use FakeRowMethods;
    public array $data = ['id' => null, 'type' => 'Person', 'user' => 0, 'manuallyApprovesFollowers' => 0, 'username' => '', 'fullname' => '', 'profile' => '', 'icon' => '', 'createdon' => 0, 'privatekey' => '', 'publickey' => ''];

    public function save($cacheFlag = null) {
        if ($this->data['id'] === null) {
            $this->data['id'] = 100 + count($this->modx->actors);
            $this->modx->actors[] = $this;
        }
        return true;
    }

    public function remove($ancestors = [], $cacheFlag = true) {
        $this->modx->actors = array_values(array_filter($this->modx->actors, fn($a) => $a !== $this));
        return true;
    }
}

class FakeFollower extends Follower
{
    use FakeRowMethods;
    public array $data = ['id' => null, 'actor' => 0, 'user' => '', 'approved' => 0, 'createdon' => 0];

    public function save($cacheFlag = null) {
        if ($this->data['id'] === null) {
            $this->data['id'] = 100 + count($this->modx->followers);
            $this->modx->followers[] = $this;
        }
        return true;
    }

    public function remove($ancestors = [], $cacheFlag = true) {
        $this->modx->followers = array_values(array_filter($this->modx->followers, fn($f) => $f !== $this));
        return true;
    }
}

class FakeActivity extends Activity
{
    use FakeRowMethods;
    public array $data = ['id' => null, 'action' => 'Create', 'type' => 'Note', 'resource' => 0, 'actor' => 0, 'sensitive' => 0, 'public' => 0, 'to' => null, 'cc' => null, 'inReplyTo' => null, 'createdon' => 0];

    public function save($cacheFlag = null) {
        if ($this->data['id'] === null) {
            $this->data['id'] = 100 + count($this->modx->activities);
            $this->modx->activities[] = $this;
        }
        return true;
    }

    public function remove($ancestors = [], $cacheFlag = true) {
        $this->modx->activities = array_values(array_filter($this->modx->activities, fn($a) => $a !== $this));
        return true;
    }
}

class FakeInbound extends Inbound
{
    use FakeRowMethods;
    public array $data = ['id' => null, 'actor' => '', 'type' => '', 'remoteid' => null, 'target' => null, 'resource' => null, 'payload' => '', 'createdon' => 0];

    public function save($cacheFlag = null) {
        if ($this->data['id'] === null) {
            $this->data['id'] = 100 + count($this->modx->inbounds);
            $this->modx->inbounds[] = $this;
        }
        return true;
    }

    public function remove($ancestors = [], $cacheFlag = true) {
        $this->modx->inbounds = array_values(array_filter($this->modx->inbounds, fn($r) => $r !== $this));
        return true;
    }
}

class FakeUser extends modUser
{
    use FakeRowMethods;
    public array $data = ['id' => null, 'username' => '', 'password' => '', 'cachepwd' => '', 'class_key' => '', 'active' => 1, 'remote_key' => null, 'remote_data' => null, 'hash_class' => 'MODX\Revolution\hashing\modNative', 'session_stale' => 0];
    public ?FakeActor $actor = null;
    public ?FakeProfile $profile = null;

    public function save($cacheFlag = null) {
        if ($this->data['id'] === null) {
            $this->data['id'] = 100 + count($this->modx->users);
            $this->modx->users[] = $this;
        }
        return true;
    }
}

class FakeProfile extends modUserProfile
{
    use FakeRowMethods;
    public array $data = ['id' => null, 'internalKey' => 0, 'fullname' => '', 'email' => ''];
}

class FakeResource extends modResource
{
    use FakeRowMethods;
    public array $data = ['id' => null, 'pagetitle' => '', 'content' => ''];
}

class FakeLexicon
{
    public array $loaded = [];
    public function load(...$args) { foreach ($args as $arg) $this->loaded[] = $arg; return true; }
    public function process($key, $params = [], $language = '') { return $key; }
}

class FakeServices
{
    public array $items = [];
    public function get($id) { return $this->items[$id] ?? null; }
    public function has($id) { return isset($this->items[$id]); }
}

class FakeQuery extends \xPDO\Om\xPDOQuery
{
    public FakeModx $modx;
    public ?string $class = null;
    public array $calls = [];
    public array $joins = [];
    public array $selects = [];
    public array $groups = [];
    public ?string $sortedBy = null;
    public string $sortdir = 'ASC';
    public int $limitRows = 0;
    public int $offsetRows = 0;

    public function __construct($modx) { $this->modx = $modx; }

    public function construct() { return true; }

    public function where($conditions = '', $conjunction = 'AND', $binding = null, $condGroup = 0) {
        if ($conditions === []) {
            return $this;
        }
        $flat = [];
        foreach ((array)$conditions as $key => $value) {
            if (is_array($value)) {
                // nested groups are joined by the conjunction
                $this->where($value, $conjunction, $binding, $condGroup);
            } else {
                $flat[$key] = $value;
            }
        }
        if ($flat !== []) {
            $this->calls[] = ['conj' => $conjunction, 'conds' => $flat];
        }
        return $this;
    }

    public function orCondition($conditions, $binding = null, $group = 0) { return $this->where($conditions, 'OR'); }

    public function leftJoin($class, $alias = '', $conditions = [], $conjunction = 'AND', $binding = null, $condGroup = 0) { $this->joins[$alias] = $class; return $this; }

    public function sortby($column, $direction = 'ASC') {
        if (is_array($column)) {
            $column = $column[0] ?? null;
        }
        $this->sortedBy = $column;
        $this->sortdir = $direction;
        return $this;
    }

    public function limit($limit, $offset = 0) { $this->limitRows = (int)$limit; $this->offsetRows = (int)$offset; return $this; }

    public function select($columns = '*') { $this->selects = is_array($columns) ? array_merge($this->selects, $columns) : [$columns]; return $this; }

    public function groupby($column, $direction = '') { $this->groups[] = $column; return $this; }

    public function apply(array $rows): array {
        $kept = [];
        foreach ($rows as $row) {
            $row->joined = [];
            foreach ($this->joins as $alias => $class) {
                $resolver = $this->modx->joinResolvers[$this->class . '|' . $alias] ?? null;
                $related = $resolver ? $resolver($row) : null;
                $row->joined[$alias] = $related;
                if ($related !== null) {
                    foreach ($related->toArray() as $k => $v) {
                        $row->data[strtolower($alias) . '_' . $k] = $v;
                    }
                }
            }
            if ($this->matches($row)) {
                $kept[] = $row;
            }
        }
        if ($this->sortedBy !== null) {
            usort($kept, function ($a, $b) {
                $cmp = $a->get($this->sortedBy) <=> $b->get($this->sortedBy);
                if ($cmp === 0) {
                    $cmp = $a->get('id') <=> $b->get('id');
                }
                return $this->sortdir === 'DESC' ? -$cmp : $cmp;
            });
        }
        return $this->limitRows > 0 ? array_slice($kept, $this->offsetRows, $this->limitRows) : array_slice($kept, $this->offsetRows);
    }

    public function matches($row): bool {
        $keep = null;
        foreach ($this->calls as $call) {
            $result = self::evalGroup($row, $call['conds']);
            $keep = $keep === null ? $result : ($call['conj'] === 'OR' ? ($keep || $result) : ($keep && $result));
        }
        return $keep === null ? true : $keep;
    }

    private static function evalGroup($row, array $conds): bool {
        $keep = null;
        foreach ($conds as $key => $value) {
            [$conj, $field, $op] = self::parseKey((string)$key);
            $result = self::match($row, $field, $op, $value);
            $keep = $keep === null ? $result : ($conj === 'OR' ? ($keep || $result) : ($keep && $result));
        }
        return (bool)$keep;
    }

    private static function parseKey(string $key): array {
        $parts = explode(':', $key);
        if (count($parts) === 3) {
            return [strtoupper($parts[0]), $parts[1], strtoupper($parts[2])];
        }
        if (count($parts) === 2) {
            return ['AND', $parts[0], strtoupper($parts[1])];
        }
        return ['AND', $parts[0], '='];
    }

    private static function match($row, string $field, string $op, $value): bool {
        $actual = $row->get($field);
        return match ($op) {
            'IN' => is_array($value) && in_array($actual, $value, true),
            '!=' => $actual != $value,
            'LIKE' => is_string($actual) && stripos($actual, trim((string)$value, '%')) !== false,
            default => $actual == $value,
        };
    }
}

class FakeModx extends modX
{
    public array $actors = [];
    public array $activities = [];
    public array $followers = [];
    public array $inbounds = [];
    public array $resources = [];
    public array $users = [];
    public array $profiles = [];
    public array $logs = [];
    public array $managerActions = [];
    public array $permissions = [];
    /** joined column resolvers, keyed by "queryingClass|alias" */
    public array $joinResolvers = [];
    /** @var FakeLexicon|null */
    public $lexicon;
    /** @var modError|null */
    public $error;
    /** @var FakeUser|null the logged-in manager user */
    public $user;

    public function __construct() {
        $this->event = new stdClass();
        $this->event->name = '';
        $this->services = new FakeServices();
        $this->config = [];
        $this->lexicon = new FakeLexicon();
        $this->error = new modError($this);
    }

    public function log($level, $msg, $target = '', $def = '', $file = '', $line = '') { $this->logs[] = [$level, $msg]; }

    public function getOption($key, $options = null, $default = null, $skipEmpty = false) {
        if ($options !== null && array_key_exists($key, $options)) return $options[$key];
        return $this->config[$key] ?? $default;
    }

    public function hasPermission($pm) { return $this->permissions[$pm] ?? true; }

    public function logManagerAction($action, $class_key, $item, $userId = null) {
        $this->managerActions[] = [$action, $class_key, $item];
    }

    public function getSelectColumns($className, $tableAlias = '', $columnPrefix = '', $columns = [], $exclude = false) {
        return $columns !== [] ? $columns : ['*'];
    }

    public function newQuery($class, $criteria = null, $cacheFlag = true) {
        $q = new FakeQuery($this);
        $q->class = is_string($class) ? $class : null;
        return $q;
    }

    public function newObject($className, $fields = []) {
        $obj = match (true) {
            is_a((string)$className, Inbound::class, true) => new FakeInbound(),
            is_a((string)$className, Follower::class, true) => new FakeFollower(),
            is_a((string)$className, Activity::class, true) => new FakeActivity(),
            is_a((string)$className, modResource::class, true) => new FakeResource(),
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
        return new ArrayIterator($this->matchRows($this->rowsFor($className), $criteria));
    }

    public function getCollection($className, $criteria = null, $cacheFlag = true) {
        return $this->matchRows($this->rowsFor($className), $criteria);
    }

    public function removeCollection($className, $criteria) {
        $rows = $this->rowsFor($className);
        $kept = [];
        $removed = 0;
        foreach ($rows as $row) {
            $match = true;
            if (is_array($criteria)) {
                foreach ($criteria as $k => $v) {
                    if ($row->get($k) != $v) {
                        $match = false;
                        break;
                    }
                }
            }
            if ($match) {
                $removed++;
            } else {
                $kept[] = $row;
            }
        }
        $this->replaceRows($className, $kept);
        return $removed;
    }

    public function rowsFor(string $className): array {
        return match (true) {
            is_a($className, Inbound::class, true) => $this->inbounds,
            is_a($className, Follower::class, true) => $this->followers,
            is_a($className, Activity::class, true) => $this->activities,
            is_a($className, Actor::class, true) => $this->actors,
            is_a($className, modUserProfile::class, true) => $this->profiles,
            is_a($className, modResource::class, true) => $this->resources,
            is_a($className, modUser::class, true) => $this->users,
            default => [],
        };
    }

    private function replaceRows(string $className, array $kept): void {
        if (is_a($className, Inbound::class, true)) $this->inbounds = $kept;
        elseif (is_a($className, Follower::class, true)) $this->followers = $kept;
        elseif (is_a($className, Activity::class, true)) $this->activities = $kept;
        elseif (is_a($className, Actor::class, true)) $this->actors = $kept;
    }

    private function matchRows(array $rows, $criteria): array {
        if ($criteria instanceof FakeQuery) {
            return $criteria->apply($rows);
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

/** Delivery seam double: records every fetch/post instead of touching the network. */
class RecordingDelivery extends Delivery
{
    public FakeModx $fake;
    public array $fetched = [];
    public array $inboxPosts = [];
    /** document returned by the next fetchActor call */
    public ?array $nextFetch = null;

    public function __construct(FakeModx $modx) {
        parent::__construct($modx);
        $this->fake = $modx;
    }

    public function fetchActor(string $url): ?array {
        $this->fetched[] = $url;
        return $this->nextFetch;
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

function runP(string $class, FakeModx $m, array $props = []): ProcessorResponse {
    // a connector request runs one processor with a fresh error queue
    $m->error->reset();
    return $class::getInstance($m, $class, $props)->run();
}

function runList(string $class, FakeModx $m, array $props = []): array {
    $response = runP($class, $m, $props)->response;
    if (is_string($response)) {
        return json_decode($response, true) ?? [];
    }
    return is_array($response) ? $response : [];
}

/** @var RecordingDelivery|null the delivery seam injected into the service */
$recorder = null;

function makeEnv(): FakeModx {
    global $recorder;
    $m = new FakeModx();
    $svc = (new ReflectionClass(Service::class))->newInstanceWithoutConstructor();
    $svc->modx = $m;
    // the approval path federates an Accept through the delivery seam; the
    // injected recorder keeps the harness offline and records every attempt
    $recorder = new RecordingDelivery($m);
    $svc->setDelivery($recorder);
    $m->services->items['activitypub'] = $svc;

    $byId = static function (array $rows) {
        $map = [];
        foreach ($rows as $row) {
            $map[(int)$row->get('id')] = $row;
        }
        return $map;
    };

    $m->joinResolvers[Actor::class . '|User'] = static fn($row) => $byId($m->users)[(int)$row->get('user')] ?? null;
    $m->joinResolvers[Activity::class . '|Actor'] = static fn($row) => $byId($m->actors)[(int)$row->get('actor')] ?? null;
    $m->joinResolvers[Activity::class . '|Resource'] = static fn($row) => $byId($m->resources)[(int)$row->get('resource')] ?? null;
    $m->joinResolvers[Inbound::class . '|Resource'] = static fn($row) => $byId($m->resources)[(int)$row->get('resource')] ?? null;
    $m->joinResolvers[User::class . '|Profile'] = static fn($row) => $row->profile;
    $m->joinResolvers[User::class . '|Actor'] = static fn($row) => $row->actor;

    return $m;
}

function makeLogin(FakeModx $m, int $id = 1): FakeUser {
    $user = new FakeUser();
    $user->modx = $m;
    $user->data['id'] = $id;
    $user->data['username'] = 'manager' . $id;
    $m->user = $user;
    return $user;
}

function addActor(FakeModx $m, array $data): FakeActor {
    $actor = new FakeActor();
    $actor->modx = $m;
    $actor->data = $data + $actor->data;
    if ($actor->data['id'] === null) {
        $actor->data['id'] = count($m->actors) + 1;
    }
    $m->actors[] = $actor;
    return $actor;
}

function addFollower(FakeModx $m, array $data): FakeFollower {
    $follower = new FakeFollower();
    $follower->modx = $m;
    $follower->data = $data + $follower->data;
    if ($follower->data['id'] === null) {
        $follower->data['id'] = count($m->followers) + 1;
    }
    $m->followers[] = $follower;
    return $follower;
}

function addActivity(FakeModx $m, array $data): FakeActivity {
    $activity = new FakeActivity();
    $activity->modx = $m;
    $activity->data = $data + $activity->data;
    if ($activity->data['id'] === null) {
        $activity->data['id'] = count($m->activities) + 1;
    }
    $m->activities[] = $activity;
    return $activity;
}

function addInbound(FakeModx $m, array $data): FakeInbound {
    $inbound = new FakeInbound();
    $inbound->modx = $m;
    $inbound->data = $data + $inbound->data;
    if ($inbound->data['id'] === null) {
        $inbound->data['id'] = count($m->inbounds) + 1;
    }
    $m->inbounds[] = $inbound;
    return $inbound;
}

function addUser(FakeModx $m, int $id, string $username, string $fullname = '', string $password = 'HASH'): FakeUser {
    $user = new FakeUser();
    $user->modx = $m;
    $user->data['id'] = $id;
    $user->data['username'] = $username;
    $user->data['password'] = $password;
    $profile = new FakeProfile();
    $profile->modx = $m;
    $profile->data = ['id' => $id, 'internalKey' => $id, 'fullname' => $fullname, 'email' => $username . '@social.mysite.tld'];
    $user->profile = $profile;
    $m->profiles[] = $profile;
    $m->users[] = $user;
    return $user;
}

function addResource(FakeModx $m, int $id, string $pagetitle): FakeResource {
    $resource = new FakeResource();
    $resource->modx = $m;
    $resource->data = ['id' => $id, 'pagetitle' => $pagetitle, 'content' => 'CONTENT'];
    $m->resources[] = $resource;
    return $resource;
}

/** Rows without the actor's private key and without the user's credential columns */
function assertNoSecrets(string $label, array $rows): void {
    global $fail;
    foreach ($rows as $i => $row) {
        if (!is_array($row)) continue;
        foreach ($row as $key => $value) {
            $sensitive = ['privatekey', 'user_password', 'user_cachepwd', 'user_remote_key', 'user_remote_data'];
            if (in_array((string)$key, $sensitive, true) && !empty($value)) {
                $fail++;
                printf("FAIL %s [%d] exposes %s => %s\n", $label, $i, $key, var_export($value, true));
            }
        }
    }
    printf("PASS %s carries no secrets\n", $label);
}

echo "--- 1. the actor list ---\n";
$m = makeEnv();
makeLogin($m);
$admin = addUser($m, 1, 'site-admin', 'Site Admin');
$adminActor = addActor($m, ['user' => 1, 'username' => 'site-admin', 'fullname' => 'Site Admin', 'privatekey' => 'PRIVKEY-1', 'publickey' => 'PUBKEY-1']);
addActor($m, ['user' => 0, 'username' => 'other', 'fullname' => 'Other']);
$body = runList(ActorGetList::class, $m, ['start' => 0, 'limit' => 10]);
check('1a total', $body['total'], 2);
check('1b first row is the sorted actor', $body['results'][0]['username'], 'other');
check('1c actor rows keep the public key', $body['results'][1]['publickey'], 'PUBKEY-1');
check('1d the joined user row is merged', $body['results'][1]['user_username'], 'site-admin');
$adminRowKeys = array_keys($body['results'][1]);
check('1e credential columns are stripped', array_map(fn($k) => in_array($k, $adminRowKeys, true), ['user_password', 'user_cachepwd', 'user_remote_key', 'user_remote_data']), [false, false, false, false]);
assertNoSecrets('1f actor list', $body['results']);
$otherActor = $m->actors[1];
$otherActor->data['username'] = 'zzz';
$body = runList(ActorGetList::class, $m, ['start' => 0, 'limit' => 10, 'sort' => 'username', 'dir' => 'desc']);
check('1g remote sort', $body['results'][0]['username'], 'site-admin');

echo "--- 2. the user combo ---\n";
$m = makeEnv();
makeLogin($m);
$admin = addUser($m, 1, 'site-admin', 'Site Admin');
$dave = addUser($m, 5, 'dave', 'Dave Smith');
$jane = addUser($m, 6, 'jane-doe', 'Jane Doe');
$adminActor = addActor($m, ['user' => 1, 'username' => 'site-admin']);
$admin->actor = $adminActor;
$body = runList(UserGetList::class, $m, ['start' => 0, 'limit' => 10]);
check('2a users with actors are excluded', array_map(fn($r) => $r['username'], $body['results']), ['dave', 'jane-doe']);
check('2b rows carry id, username and fullname only', array_keys($body['results'][0]), ['id', 'username', 'fullname']);
check('2c fullname comes from the profile', $body['results'][0]['fullname'], 'Dave Smith');
$body = runList(UserGetList::class, $m, ['start' => 0, 'limit' => 10, 'query' => 'jane']);
check('2d search matches username', array_map(fn($r) => $r['username'], $body['results']), ['jane-doe']);
$body = runList(UserGetList::class, $m, ['start' => 0, 'limit' => 10, 'query' => 'smith']);
check('2e search matches the profile fullname', array_map(fn($r) => $r['username'], $body['results']), ['dave']);
check('2f the lexicon topic is loaded for the combo', in_array('activitypub', $m->lexicon->loaded, true), true);

echo "--- 3. actor create ---\n";
$m = makeEnv();
makeLogin($m);
addUser($m, 5, 'Dave van der Berg', 'Dave Smith');
$response = runP(ActorCreate::class, $m, ['user' => '5', 'type' => 'Service', 'fullname' => 'Dave', 'profile' => 'https://social.mysite.tld/~dave', 'icon' => 'icons/dave.png', 'manuallyApprovesFollowers' => 'on'])->response;
check('3a create succeeds', $response['success'], true);
$created = $response['object'];
check('3b username is slugified', $created['username'], 'dave-van-der-berg');
check('3c fullname is stored', $created['fullname'], 'Dave');
check('3d type is stored', $created['type'], 'Service');
check('3e checkbox on normalizes to 1', $created['manuallyApprovesFollowers'], 1);
check('3f icon is stored', $created['icon'], 'icons/dave.png');
check('3g the response row has no privatekey', isset($created['privatekey']), false);
$actor = $m->actors[0];
check('3h stored username', $actor->get('username'), 'dave-van-der-berg');
check('3i stored user id is the int', $actor->get('user'), 5);
check('3j keys stay empty, generated on first use', [$actor->get('privatekey'), $actor->get('publickey')], ['', '']);
check('3k createdon is set', $actor->get('createdon') > 0, true);
check('3l idempotent create returns the existing actor', [count($m->actors), $m->actors[0] === $actor], [1, true]);
$idempotent = runP(ActorCreate::class, $m, ['user' => 5, 'type' => 'Group', 'fullname' => 'Ignored'])->response;
check('3m idempotent create succeeds', $idempotent['success'], true);
check('3n idempotent create keeps the stored type', $idempotent['object']['type'], 'Service');
check('3o idempotent create does not add rows', count($m->actors), 1);

$m = makeEnv();
makeLogin($m);
addUser($m, 1, 'site-admin', 'Site Admin');
addActor($m, ['user' => 1, 'username' => 'site-admin', 'fullname' => 'Site Admin', 'privatekey' => 'PRIVKEY-1']);
addUser($m, 5, 'dave', 'Dave Smith');
$response = runP(ActorCreate::class, $m, ['user' => 5, 'fullname' => 'Dave'])->response;
check('3p default type is Person', $response['object']['type'], 'Person');
check('3q default checkbox is 0', $response['object']['manuallyApprovesFollowers'], 0);
check('3r a second unique user gets its own username', $response['object']['username'], 'dave');
addUser($m, 6, 'dave', 'Dave Too');
$response = runP(ActorCreate::class, $m, ['user' => 6])->response;
check('3s a taken username gets a suffix', $response['object']['username'], 'dave-2');
$response = runP(ActorCreate::class, $m, ['user' => 999, 'fullname' => 'Ghost'])->response;
check('3t unknown user is rejected', $response['success'], false);
check('3u unknown user error field', $response['errors'][0]['id'], 'user');
addUser($m, 7, 'banana-user');
$response = runP(ActorCreate::class, $m, ['user' => 7, 'type' => 'Banana'])->response;
check('3v invalid type is rejected', $response['success'], false);
check('3w invalid type error field', $response['errors'][0]['id'], 'type');
check('3w2 the rejected create added no actor', count($m->actors), 3);
$response = runP(ActorCreate::class, $m, ['fullname' => 'Nobody'])->response;
check('3x missing user is rejected', $response['success'], false);

echo "--- 4. actor update from grid ---\n";
$m = makeEnv();
makeLogin($m);
addUser($m, 5, 'dave', 'Dave Smith');
$actor = addActor($m, ['user' => 5, 'username' => 'dave', 'fullname' => 'Dave', 'profile' => '', 'icon' => '', 'type' => 'Person', 'manuallyApprovesFollowers' => 0, 'privatekey' => 'PRIVKEY-1', 'publickey' => 'PUBKEY-1']);
$row = ['id' => $actor->get('id'), 'user' => 99, 'username' => 'hacked', 'privatekey' => 'EVIL', 'publickey' => 'EVILPUB', 'type' => 'Service', 'fullname' => 'Dave Smith', 'profile' => 'https://social.mysite.tld/~dave', 'icon' => 'dave.png', 'manuallyApprovesFollowers' => true, 'createdon' => 12345];
$response = runP(ActorUpdateFromGrid::class, $m, ['data' => json_encode($row)])->response;
check('4a update succeeds', $response['success'], true);
$updated = $response['object'];
check('4b fullname updated', $updated['fullname'], 'Dave Smith');
check('4c type updated', $updated['type'], 'Service');
check('4d checkbox true normalizes to 1', $updated['manuallyApprovesFollowers'], 1);
check('4e profile updated', $updated['profile'], 'https://social.mysite.tld/~dave');
check('4f the response row has no privatekey', isset($updated['privatekey']), false);
check('4g username change ignored', $actor->get('username'), 'dave');
check('4h user change ignored', $actor->get('user'), 5);
check('4i injected privatekey ignored', $actor->get('privatekey'), 'PRIVKEY-1');
check('4j injected publickey ignored', $actor->get('publickey'), 'PUBKEY-1');
check('4k createdon untouched', $actor->get('createdon'), 0);
$warns = array_filter($m->logs, fn($log) => $log[0] === modX::LOG_LEVEL_WARN && str_contains($log[1], 'username'));
check('4l username tampering is logged as a warning', count($warns) >= 1, true);
$response = runP(ActorUpdateFromGrid::class, $m, ['data' => json_encode(['id' => $actor->get('id'), 'user' => 12345])])->response;
check('4m changing only the user is warned and ignored', $actor->get('user'), 5);
check('4n a row without type keeps the stored type', $actor->get('type'), 'Service');
check('4o a row without the checkbox keeps its value', $actor->get('manuallyApprovesFollowers'), 1);
$response = runP(ActorUpdateFromGrid::class, $m, [])->response;
check('4p missing data fails', $response['success'], false);
$response = runP(ActorUpdateFromGrid::class, $m, ['data' => 'not-json'])->response;
check('4q broken data fails', $response['success'], false);
$response = runP(ActorUpdateFromGrid::class, $m, ['data' => json_encode(['id' => 404])])->response;
check('4r unknown actor fails', $response['success'], false);

echo "--- 5. actor remove ---\n";
$m = makeEnv();
makeLogin($m);
addUser($m, 1, 'site-admin', 'Site Admin');
addActor($m, ['user' => 1, 'username' => 'site-admin']);
$gone = addActor($m, ['user' => 0, 'username' => 'gone', 'id' => 2]);
addFollower($m, ['actor' => 2, 'user' => 'https://remote.example/bob', 'approved' => 0]);
addFollower($m, ['actor' => 2, 'user' => 'https://remote.example/carol', 'approved' => 1]);
addFollower($m, ['actor' => 1, 'user' => 'https://remote.example/erin', 'approved' => 1]);
addActivity($m, ['actor' => 2, 'resource' => 42, 'createdon' => 10]);
addActivity($m, ['actor' => 2, 'resource' => 43, 'createdon' => 20]);
addActivity($m, ['actor' => 1, 'resource' => 42, 'createdon' => 30]);
$response = runP(ActorRemove::class, $m, ['id' => 2])->response;
check('5a remove succeeds', $response['success'], true);
check('5b the actor is gone', count($m->actors), 1);
check('5c its followers are cascaded', count($m->followers), 1);
check('5d its activities are cascaded', count($m->activities), 1);
check('5e the other actor keeps its follower', $m->followers[0]->get('user'), 'https://remote.example/erin');
check('5f the other actor keeps its activity', $m->activities[0]->get('actor'), 1);
check('5g the removal is logged as a manager action', [$m->managerActions[0][0], str_contains($m->managerActions[0][1], 'Actor')], ['activitypub.actor_delete', true]);
$response = runP(ActorRemove::class, $m, ['id' => 999])->response;
check('5h unknown actor fails', $response['success'], false);
$response = runP(ActorRemoveMultiple::class, $m, ['actors' => '1,99'])->response;
check('5i remove multiple succeeds', $response['success'], false);
check('5i2 remove multiple stops on a missing id', $response['message'], 'activitypub.actor_err_nfs');
check('5j the valid id before the missing one was removed', count($m->actors), 0);
check('5k remove multiple cascades the rest', count($m->followers), 0);
$response = runP(ActorRemoveMultiple::class, $m, [])->response;
check('5l no ids fails', $response['success'], false);

echo "--- 6. follower list ---\n";
$m = makeEnv();
makeLogin($m);
addFollower($m, ['actor' => 1, 'user' => 'https://remote.example/bob', 'approved' => 0, 'createdon' => 100]);
addFollower($m, ['actor' => 1, 'user' => 'https://remote.example/carol', 'approved' => 1, 'createdon' => 200]);
addFollower($m, ['actor' => 2, 'user' => 'https://remote.example/erin', 'approved' => 1, 'createdon' => 300]);
$body = runList(FollowerGetList::class, $m, ['start' => 0, 'limit' => 10]);
check('6a all followers', $body['total'], 3);
check('6b newest first', $body['results'][0]['user'], 'https://remote.example/erin');
$body = runList(FollowerGetList::class, $m, ['start' => 0, 'limit' => 10, 'actor' => 1]);
check('6c actor filter', $body['total'], 2);
check('6d actor filter sorts by createdon desc', array_map(fn($r) => $r['user'], $body['results']), ['https://remote.example/carol', 'https://remote.example/bob']);
$body = runList(FollowerGetList::class, $m, ['start' => 0, 'limit' => 10, 'query' => 'carol']);
check('6e search on the remote uri', array_map(fn($r) => $r['user'], $body['results']), ['https://remote.example/carol']);
$body = runList(FollowerGetList::class, $m, ['start' => 0, 'limit' => 10, 'query' => 'REMOTE']);
check('6f search is case insensitive', $body['total'], 3);
assertNoSecrets('6g follower list', $body['results']);

echo "--- 7. follower approval + Accept federation ---\n";
$m = makeEnv();
makeLogin($m);
$m->config['site_url'] = 'https://social.mysite.tld/';
addUser($m, 1, 'site-admin');
addActor($m, ['user' => 1, 'username' => 'site-admin']);
$follower = addFollower($m, ['actor' => 1, 'user' => 'https://remote.example/bob', 'approved' => 0]);
$recorder->nextFetch = ['id' => 'https://remote.example/bob', 'inbox' => 'https://remote.example/bob/inbox'];
$response = runP(FollowerUpdateFromGrid::class, $m, ['data' => json_encode(['id' => $follower->get('id'), 'actor' => 999, 'user' => 'https://remote.example/hacked', 'approved' => true])])->response;
check('7a approve succeeds', $response['success'], true);
check('7b approved toggled on', $follower->get('approved'), 1);
check('7c the remote uri is unchanged', $follower->get('user'), 'https://remote.example/bob');
check('7d the actor is unchanged', $follower->get('actor'), 1);
check('7e the follower uri was fetched', $recorder->fetched, ['https://remote.example/bob']);
check('7f exactly one Accept posted', count($recorder->inboxPosts), 1);
check('7g Accept goes to the follower inbox', $recorder->inboxPosts[0]['inbox'] ?? null, 'https://remote.example/bob/inbox');
check('7h Accept goes from the row actor', $recorder->inboxPosts[0]['actor'] ?? null, 1);
check('7i Accept shape', $recorder->inboxPosts[0]['doc'] ?? null, [
    '@context' => ActivityBuilder::CONTEXT,
    'id' => 'https://social.mysite.tld/activitypub/users/site-admin#accepts/followers/' . md5('https://remote.example/bob'),
    'type' => 'Accept',
    'actor' => 'https://social.mysite.tld/activitypub/users/site-admin',
    'object' => ['type' => 'Follow', 'actor' => 'https://remote.example/bob', 'object' => 'https://social.mysite.tld/activitypub/users/site-admin'],
    'to' => ['https://remote.example/bob'],
]);
$response = runP(FollowerUpdateFromGrid::class, $m, ['data' => json_encode(['id' => $follower->get('id'), 'approved' => true])])->response;
check('7j re-approve succeeds', $response['success'], true);
check('7k re-approving sends nothing', count($recorder->inboxPosts), 1);
$response = runP(FollowerUpdateFromGrid::class, $m, ['data' => json_encode(['id' => $follower->get('id'), 'approved' => '0'])])->response;
check('7l unapprove works', $follower->get('approved'), 0);
check('7m unapproving sends nothing', count($recorder->inboxPosts), 1);
$response = runP(FollowerUpdateFromGrid::class, $m, ['data' => json_encode(['id' => $follower->get('id')])])->response;
check('7n a row without approved changes nothing', $follower->get('approved'), 0);
check('7o no transition sends nothing', count($recorder->inboxPosts), 1);
$response = runP(FollowerUpdateFromGrid::class, $m, ['data' => json_encode(['id' => 404])])->response;
check('7p unknown follower fails', $response['success'], false);

echo "--- 7b. approval tolerates delivery failures ---\n";
$m = makeEnv();
makeLogin($m);
$m->config['site_url'] = 'https://social.mysite.tld/';
addUser($m, 1, 'site-admin');
addActor($m, ['user' => 1, 'username' => 'site-admin']);
$follower = addFollower($m, ['actor' => 1, 'user' => 'https://remote.example/bob', 'approved' => 0]);
// unfetchable remote actor: warn + keep the save
$recorder->nextFetch = null;
$response = runP(FollowerUpdateFromGrid::class, $m, ['data' => json_encode(['id' => $follower->get('id'), 'approved' => true])])->response;
check('7b1 approve succeeds without a remote actor', $response['success'], true);
check('7b2 approved saved', $follower->get('approved'), 1);
check('7b3 fetch warned', count(array_filter($m->logs, fn($log) => $log[0] === modX::LOG_LEVEL_WARN && str_contains($log[1], 'could not be fetched'))), 1);
check('7b4 nothing posted', count($recorder->inboxPosts), 0);
// remote actor without an inbox: warn + keep the save
$follower2 = addFollower($m, ['actor' => 1, 'user' => 'https://remote.example/carol', 'approved' => 0]);
$recorder->nextFetch = ['id' => 'https://remote.example/carol'];
$response = runP(FollowerUpdateFromGrid::class, $m, ['data' => json_encode(['id' => $follower2->get('id'), 'approved' => true])])->response;
check('7b5 approve succeeds without an inbox', $response['success'], true);
check('7b6 no inbox warned', count(array_filter($m->logs, fn($log) => $log[0] === modX::LOG_LEVEL_WARN && str_contains($log[1], 'exposes no inbox'))), 1);
// a follower row whose actor is gone: warn + keep the save
$follower3 = addFollower($m, ['actor' => 999, 'user' => 'https://remote.example/erin', 'approved' => 0]);
$response = runP(FollowerUpdateFromGrid::class, $m, ['data' => json_encode(['id' => $follower3->get('id'), 'approved' => true])])->response;
check('7b7 approve succeeds with a missing actor', $response['success'], true);
check('7b8 missing actor warned', count(array_filter($m->logs, fn($log) => $log[0] === modX::LOG_LEVEL_WARN && str_contains($log[1], 'references a missing actor'))), 1);
check('7b9 still nothing posted', count($recorder->inboxPosts), 0);

echo "--- 8. follower remove ---\n";
$m = makeEnv();
makeLogin($m);
addFollower($m, ['actor' => 1, 'user' => 'https://remote.example/bob', 'approved' => 0]);
addFollower($m, ['actor' => 1, 'user' => 'https://remote.example/carol', 'approved' => 1]);
$response = runP(FollowerRemove::class, $m, ['id' => 1])->response;
check('8a remove succeeds', $response['success'], true);
check('8b one follower left', count($m->followers), 1);
$response = runP(FollowerRemove::class, $m, ['id' => 999])->response;
check('8c unknown follower fails', $response['success'], false);
$response = runP(FollowerRemoveMultiple::class, $m, ['followers' => '2'])->response;
check('8d remove multiple succeeds', $response['success'], true);
check('8e remove multiple empties the followers', count($m->followers), 0);
$response = runP(FollowerRemoveMultiple::class, $m, ['followers' => '7'])->response;
check('8f a missing id fails like core remove multiple', $response['success'], false);
check('8f2 missing id message', $response['message'], 'activitypub.follower_err_nfs');
$response = runP(FollowerRemoveMultiple::class, $m, [])->response;
check('8g no ids fails', $response['success'], false);

echo "--- 9. inbound list ---\n";
$m = makeEnv();
makeLogin($m);
addResource($m, 42, 'Home');
addInbound($m, ['actor' => 'https://remote.example/bob', 'type' => 'Like', 'target' => 'https://social.mysite.tld/posts/7', 'resource' => 42, 'payload' => 'RAW-LIKE-JSON', 'createdon' => 100]);
addInbound($m, ['actor' => 'https://remote.example/carol', 'type' => 'Follow', 'target' => null, 'resource' => null, 'payload' => 'RAW-FOLLOW-JSON', 'createdon' => 200]);
$body = runList(InboundGetList::class, $m, ['start' => 0, 'limit' => 10]);
check('9a newest first', $body['results'][0]['actor'], 'https://remote.example/carol');
check('9b resolved resource title', $body['results'][1]['resource_pagetitle'], 'Home');
check('9c payload stays out of the grid', array_map(fn($r) => isset($r['payload']), $body['results']), [false, false]);
$required = ['id', 'actor', 'type', 'target', 'resource', 'createdon', 'resource_pagetitle'];
check('9d rows carry the grid columns', count(array_intersect($required, array_keys($body['results'][1]))), count($required));
$body = runList(InboundGetList::class, $m, ['start' => 0, 'limit' => 10, 'type' => 'Like']);
check('9e type filter', array_map(fn($r) => $r['type'], $body['results']), ['Like']);
$body = runList(InboundGetList::class, $m, ['start' => 0, 'limit' => 10, 'query' => 'posts/7']);
check('9f search hits the target', array_map(fn($r) => $r['actor'], $body['results']), ['https://remote.example/bob']);
$body = runList(InboundGetList::class, $m, ['start' => 0, 'limit' => 10, 'query' => 'carol']);
check('9g search hits the actor', count($body['results']), 1);
$body = runList(InboundGetList::class, $m, ['start' => 0, 'limit' => 10, 'resource' => 42]);
check('9h resource filter', array_map(fn($r) => (int)$r['resource'], $body['results']), [42]);
assertNoSecrets('9i inbound list', $body['results']);

echo "--- 10. inbound remove ---\n";
$m = makeEnv();
makeLogin($m);
addInbound($m, ['actor' => 'https://remote.example/bob', 'type' => 'Like']);
addInbound($m, ['actor' => 'https://remote.example/carol', 'type' => 'Follow']);
$response = runP(InboundRemove::class, $m, ['id' => 1])->response;
check('10a remove succeeds', $response['success'], true);
check('10b one inbound left', count($m->inbounds), 1);
$response = runP(InboundRemove::class, $m, ['id' => 999])->response;
check('10c unknown inbound fails', $response['success'], false);
$response = runP(InboundRemoveMultiple::class, $m, ['inbounds' => '2'])->response;
check('10d remove multiple succeeds', $response['success'], true);
check('10e remove multiple empties the inbounds', count($m->inbounds), 0);
$response = runP(InboundRemoveMultiple::class, $m, ['inbounds' => '9'])->response;
check('10f a missing id fails', $response['success'], false);
$response = runP(InboundRemoveMultiple::class, $m, [])->response;
check('10g no ids fails', $response['success'], false);

echo "--- 11. activity remove ---\n";
$m = makeEnv();
makeLogin($m);
addUser($m, 1, 'site-admin');
addActor($m, ['user' => 1, 'username' => 'site-admin', 'privatekey' => 'PRIVKEY-1', 'publickey' => 'PUBKEY-1']);
addActivity($m, ['actor' => 1, 'resource' => 42, 'createdon' => 10]);
addActivity($m, ['actor' => 1, 'resource' => 43, 'createdon' => 20]);
$body = runList(ActivityGetList::class, $m, ['start' => 0, 'limit' => 10]);
check('11a the activity list still works', $body['total'], 2);
check('11b the actor username is joined', $body['results'][0]['actor_username'], 'site-admin');
assertNoSecrets('11c activity list', $body['results']);
$response = runP(ActivityRemove::class, $m, ['id' => 1])->response;
check('11d remove succeeds', $response['success'], true);
check('11e one activity left', count($m->activities), 1);
$response = runP(ActivityRemove::class, $m, ['id' => 999])->response;
check('11f unknown activity fails', $response['success'], false);
$response = runP(ActivityRemoveMultiple::class, $m, ['activities' => '2'])->response;
check('11g remove multiple succeeds', $response['success'], true);
check('11h remove multiple empties the activities', count($m->activities), 0);
$response = runP(ActivityRemoveMultiple::class, $m, ['activities' => '9'])->response;
check('11i a missing id fails', $response['success'], false);
$response = runP(ActivityRemoveMultiple::class, $m, [])->response;
check('11j no ids fails', $response['success'], false);

echo "--- 12. the login check ---\n";
$m = makeEnv();
$response = runP(ActorCreate::class, $m, ['user' => 5])->response;
check('12a create without a login fails', $response['success'], false);
$m = makeEnv();
$m->user = new FakeUser();
$m->user->modx = $m;
$response = runP(ActorUpdateFromGrid::class, $m, ['data' => json_encode(['id' => 1])])->response;
check('12b update for an anonymous user fails', $response['success'], false);
$m = makeEnv();
$response = runP(ActorRemove::class, $m, ['id' => 1])->response;
check('12c remove without a login fails', $response['success'], false);
$m = makeEnv();
$body = runList(UserGetList::class, $m);
check('12d the combo without a login returns nothing', $body['success'], false);
$m = makeEnv();
$body = runList(ComboActorType::class, $m);
check('12e the type combo without a login returns nothing', $body['success'], false);
$m = makeEnv();
makeLogin($m);
$body = runList(ComboActorType::class, $m);
check('12f the type combo with a login works', $body['success'], true);

echo "--- 13. lexicon strings for the 5b ui ---\n";
$lexiconFile = __DIR__ . '/../lexicon/en/default.inc.php';
$lexicon = (static function () use ($lexiconFile): array {
    require $lexiconFile;
    return $_lang;
})();
$needed = [
    'activitypub.actor.create', 'activitypub.actor.update', 'activitypub.actor_exists',
    'activitypub.field.user', 'activitypub.field.follower', 'activitypub.field.approved',
    'activitypub.field.target', 'activitypub.field.remoteid', 'activitypub.field.manuallyApprovesFollowers',
    'activitypub.follower.approve', 'activitypub.follower.unapprove',
    'activitypub.manage.follower', 'activitypub.manage.follower_desc',
    'activitypub.manage.inbound', 'activitypub.manage.inbound_desc',
    'activitypub.actor_remove_confirm', 'activitypub.actor_remove_multiple_confirm',
    'activitypub.follower_remove_confirm', 'activitypub.follower_remove_multiple_confirm',
    'activitypub.inbound_remove_confirm', 'activitypub.inbound_remove_multiple_confirm',
    'activitypub.activity_remove_confirm', 'activitypub.activity_remove_multiple_confirm',
    'activitypub.actor_err_ns', 'activitypub.actor_err_nfs', 'activitypub.actor_err_save', 'activitypub.actor_err_remove',
    'activitypub.follower_err_ns', 'activitypub.follower_err_nfs', 'activitypub.follower_err_save', 'activitypub.follower_err_remove',
    'activitypub.inbound_err_ns', 'activitypub.inbound_err_nfs', 'activitypub.inbound_err_remove',
    'activitypub.activity_err_ns', 'activitypub.activity_err_nfs', 'activitypub.activity_err_remove',
    'activitypub.user_err_ns', 'activitypub.user_err_nf', 'activitypub.actor_err_type',
    'activitypub.combo.empty.directive',
];
foreach ($needed as $key) {
    check('13 ' . $key, array_key_exists($key, $lexicon), true);
}

echo $fail === 0 ? "\nALL CHECKS PASSED\n" : "\n{$fail} CHECK(S) FAILED\n";
exit($fail === 0 ? 0 : 1);

<?php
// Phase 4c harness: the object id of a post is stable across edits, inbound
// targets are normalized to the canonical post URI and the canonical id map
// costs one query per page. Pattern follows ap_phase4b_test.php.
require __DIR__ . '/../vendor/autoload.php';

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use MatDave\ActivityPub\Api\Configuration;
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Inbox;
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Outbox;
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Posts\Likes;
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Posts\Replies;
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Posts\Shares;
use MatDave\ActivityPub\Model\Activity;
use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Model\Follower;
use MatDave\ActivityPub\Model\Inbound;
use MatDave\ActivityPub\Utils\ActivityBuilder;
use MatDave\ActivityPub\Utils\Signatures\MessageSigner;
use MatDave\ActivityPub\Utils\TargetResolver;
use MODX\Revolution\modResource;
use MODX\Revolution\modX;
use phpseclib3\Crypt\RSA;

const OWNER = 'https://social.mysite.tld/activitypub/users/alice';
const OWNER_DAVE = 'https://social.mysite.tld/activitypub/users/dave';
const POST7 = OWNER . '/posts/7';
const POST8 = OWNER_DAVE . '/posts/8';
const PERMALINK7 = 'https://social.mysite.tld/r42';
const PERMALINK8 = 'https://social.mysite.tld/r43';
const UPDATE7 = OWNER . '/posts/12';
const BOB = 'https://remote.example/bob';
const CAROL = 'https://remote.example/carol';
const ERIN = 'https://remote.example/@erin';
const INBOX_URL = 'https://social.mysite.tld/activitypub/users/alice/inbox';

// ---------- keys (real phpseclib) ----------

function makeKey(): array {
    $key = RSA::createKey(2048)->withHash('sha256');
    return ['private' => (string)$key, 'public' => (string)$key->getPublicKey()];
}
$aliceKeys = makeKey();
$bobKeys = makeKey();
$carolKeys = makeKey();

// ---------- fakes ----------

class FakeActor extends Actor
{
    public array $data = ['fullname' => '', 'privatekey' => '', 'publickey' => '', 'profile' => '', 'icon' => '', 'manuallyApprovesFollowers' => 0];
    public FakeModx $modx;
    public function __construct(array $data = []) { $this->data = $data + $this->data; }
    public function set($k, $v = null, $vType = '') { $this->data[$k] = $v; return $this; }
    public function get($k, $format = null, $formatTemplate = null) { return $this->data[$k] ?? null; }
    public function __get($name) { return $this->data[$name] ?? null; }
    public function save($cacheFlag = null) { return true; }
}

class FakeFollower extends Follower
{
    public FakeModx $modx;
    public bool $removed = false;
    public array $data;
    public function __construct(array $data = []) { $this->data = $data; }
    public function set($k, $v = null, $vType = '') { $this->data[$k] = $v; return $this; }
    public function get($k, $format = null, $formatTemplate = null) { return $this->data[$k] ?? null; }
    public function save($cacheFlag = null) { return true; }
    public function remove($ancestors = [], $cacheFlag = true) {
        $this->removed = true;
        $this->modx->followers = array_values(array_filter($this->modx->followers, fn($f) => $f !== $this));
        return true;
    }
}

class FakeInbound extends Inbound
{
    public FakeModx $modx;
    public bool $removed = false;
    public int $saved = 0;
    public array $data = ['actor' => '', 'type' => '', 'remoteid' => null, 'target' => null, 'resource' => null, 'payload' => '', 'createdon' => 0];
    public function __construct(array $data = []) { $this->data = $data + $this->data; }
    public function set($k, $v = null, $vType = '') { $this->data[$k] = $v; return $this; }
    public function get($k, $format = null, $formatTemplate = null) { return $this->data[$k] ?? null; }
    public function save($cacheFlag = null) {
        $this->saved++;
        if (!isset($this->data['id'])) $this->data['id'] = 500 + count($this->modx->inbounds);
        $this->modx->inbounds[] = $this;
        return true;
    }
    public function remove($ancestors = [], $cacheFlag = true) {
        $this->removed = true;
        $this->modx->inbounds = array_values(array_filter($this->modx->inbounds, fn($r) => $r !== $this));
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
    public function save($cacheFlag = null) { return true; }
    public function getOne($alias, $criteria = null, $cacheFlag = true) {
        if ($alias !== 'Resource') {
            return null;
        }
        $id = (int)$this->get('resource');
        return $this->modx->resources[$id] ?? null;
    }
    public function formatTime(string $date): string { return 'ISO(' . $date . ')'; }
    public function parseContent(): string { return 'CONTENT-' . $this->get('resource'); }
}

class FakeResource extends modResource
{
    public $context_key = 'web';
    public array $data;
    public function __construct(array $data = []) { $this->data = $data; }
    public function set($k, $v = null, $vType = '') { $this->data[$k] = $v; return $this; }
    public function get($k, $format = null, $formatTemplate = null) { return $this->data[$k] ?? null; }
}

class FakeServices
{
    public array $items = [];
    public function get($id) { return $this->items[$id] ?? null; }
    public function has($id) { return isset($this->items[$id]); }
}

class FakeStatement
{
    private array $rows;
    private int $cursor = 0;
    public function __construct(array $rows = []) { $this->rows = $rows; }
    public function execute() { return true; }
    public function fetch($mode = null) {
        if (!isset($this->rows[$this->cursor])) {
            return false;
        }
        return $this->rows[$this->cursor++];
    }
    public function fetchColumn() { return $this->rows[0]['total'] ?? 0; }
}

class FakeQuery
{
    public FakeModx $modx;
    public array $calls = [];
    public ?string $sortby = null;
    public string $sortdir = 'ASC';
    public int $limit = 0;
    public int $offset = 0;
    public array $groupby = [];
    public array $select = [];
    public ?FakeStatement $stmt = null;

    public function __construct(FakeModx $modx) { $this->modx = $modx; }

    public function where($conditions, $conjunction = 'AND') { $this->calls[] = ['conj' => $conjunction, 'conds' => (array)$conditions]; return $this; }
    public function orCondition($conditions) { return $this->where($conditions, 'OR'); }
    public function sortby($column, $direction = 'ASC') { $this->sortby = $column; $this->sortdir = $direction; return $this; }
    public function limit($limit, $offset = 0) { $this->limit = (int)$limit; $this->offset = (int)$offset; return $this; }
    public function select($columns) { $this->select = is_array($columns) ? $columns : []; return $this; }
    public function groupby($column, $direction = '') { $this->groupby[] = $column; return $this; }

    public function apply(array $rows): array {
        $kept = [];
        foreach ($rows as $row) {
            if ($this->matches($row)) {
                $kept[] = $row;
            }
        }
        if ($this->sortby !== null) {
            usort($kept, function ($a, $b) {
                $cmp = $a->get($this->sortby) <=> $b->get($this->sortby);
                if ($cmp === 0) {
                    $cmp = $a->get('id') <=> $b->get('id');
                }
                return $this->sortdir === 'DESC' ? -$cmp : $cmp;
            });
        }
        return $this->limit > 0 ? array_slice($kept, $this->offset, $this->limit) : array_slice($kept, $this->offset);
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
        $result = null;
        foreach ($conds as $key => $value) {
            if (is_int($key) && is_array($value)) {
                $nested = self::evalGroup($row, $value);
                $result = $result === null ? $nested : ($result && $nested);
                continue;
            }
            [$conj, $field, $op] = self::parseKey((string)$key);
            $ok = self::match($row, $field, $op, $value);
            $result = $result === null ? $ok : ($conj === 'OR' ? ($result || $ok) : ($result && $ok));
        }
        return (bool)$result;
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
            'IN' => is_array($value) && in_array($actual, $value),
            '!=' => $actual != $value,
            default => $actual == $value,
        };
    }

    public function prepare($bindings = [], $byValue = true, $cacheFlag = null) {
        $this->modx->queries[] = ['grouped', $this->calls, $this->groupby, $this->select];
        $groups = [];
        foreach ($this->apply($this->modx->inbounds) as $row) {
            $resource = $row->get('resource');
            $key = ($resource === null ? 'null' : (int)$resource) . '|' . $row->get('type') . '|' . $row->get('target');
            if (!isset($groups[$key])) {
                $groups[$key] = [
                    'resource' => $resource,
                    'type' => $row->get('type'),
                    'target' => $row->get('target'),
                    'total' => 0,
                ];
            }
            $groups[$key]['total']++;
        }
        $this->stmt = new FakeStatement(array_values($groups));
        return $this->stmt;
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
    public array $logs = [];
    public ?FakeCacheManager $fakeCache = null;
    /** Every query the controllers ran: [kind, class, conditions] */
    public array $queries = [];

    public function __construct() {
        $this->event = new stdClass();
        $this->event->name = '';
        $this->services = new FakeServices();
        $this->config = [];
    }
    public function log($level, $msg, $target = '', $def = '', $file = '', $line = '') { $this->logs[] = [$level, $msg]; }
    public function getOption($key, $options = null, $default = null, $skipEmpty = false) {
        if ($options !== null && array_key_exists($key, $options)) return $options[$key];
        return $this->config[$key] ?? $default;
    }
    public function makeUrl($id, $context = '', $args = '', $scheme = -1, array $options = []) { return 'https://social.mysite.tld/r' . $id; }
    public function newQuery($class, $criteria = null, $cacheFlag = true) { return new FakeQuery($this); }
    public function getCount($className, $criteria = null) {
        $this->queries[] = ['count', self::kind($className), is_array($criteria) ? $criteria : null];
        if (is_a((string)$className, Inbound::class, true)) {
            return count(self::matchRows($this->inbounds, $criteria));
        }
        if (is_a((string)$className, Follower::class, true)) {
            return count(self::matchRows($this->followers, $criteria));
        }
        if (is_a((string)$className, Activity::class, true)) {
            return count(self::matchRows($this->activities, $criteria));
        }
        return 0;
    }
    public function getObject($className, $criteria = null, $cacheFlag = true) {
        $this->queries[] = ['get', self::kind($className), is_array($criteria) ? $criteria : null];
        $rows = match (true) {
            is_a((string)$className, Inbound::class, true) => $this->inbounds,
            is_a((string)$className, Follower::class, true) => $this->followers,
            is_a((string)$className, Activity::class, true) => $this->activities,
            is_a((string)$className, modResource::class, true) => $this->resources,
            is_a((string)$className, Actor::class, true) => $this->actors,
            default => [],
        };
        foreach (self::matchRows($rows, $criteria) as $row) {
            return $row;
        }
        return null;
    }
    public function getIterator($className, $criteria = null, $cacheFlag = true) {
        $this->queries[] = ['select', self::kind($className), $criteria instanceof FakeQuery ? $criteria->calls : null];
        $rows = match (true) {
            is_a((string)$className, Inbound::class, true) => $this->inbounds,
            is_a((string)$className, Follower::class, true) => $this->followers,
            is_a((string)$className, Activity::class, true) => $this->activities,
            default => [],
        };
        return new ArrayIterator(self::matchRows($rows, $criteria));
    }
    public function newObject($className, $fields = []) {
        $obj = match (true) {
            is_a((string)$className, Inbound::class, true) => new FakeInbound(),
            is_a((string)$className, Follower::class, true) => new FakeFollower(),
            is_a((string)$className, Activity::class, true) => new FakeActivity(),
            default => new FakeActor(),
        };
        $obj->modx = $this;
        return $obj;
    }

    /** A readable name for the queried class. */
    private static function kind($className): string {
        return match (true) {
            is_a((string)$className, Inbound::class, true) => 'inbound',
            is_a((string)$className, Follower::class, true) => 'follower',
            is_a((string)$className, Activity::class, true) => 'activity',
            is_a((string)$className, modResource::class, true) => 'resource',
            is_a((string)$className, Actor::class, true) => 'actor',
            default => (string)$className,
        };
    }

    private static function matchRows(array $rows, $criteria): array {
        if ($criteria instanceof FakeQuery) return $criteria->apply($rows);
        if (is_array($criteria)) {
            $rows = array_values(array_filter($rows, function ($row) use ($criteria) {
                foreach ($criteria as $key => $value) {
                    if ($row->get($key) != $value) return false;
                }
                return true;
            }));
        }
        return array_values($rows);
    }

    public function groupedQueries(): int
    {
        return count(array_filter($this->queries, fn($q) => $q[0] === 'grouped'));
    }
}

class FakeCacheManager
{
    public array $store = [];
    public int $gets = 0;
    public int $sets = 0;
    public function get($key, $options = []) { $this->gets++; return $this->store[$key] ?? null; }
    public function set($key, $value, $lifetime = 0, $options = []) { $this->sets++; $this->store[$key] = $value; return true; }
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

function makeClient(array $responses, array &$recorded): Client {
    $handler = new MockHandler($responses);
    $stack = new HandlerStack($handler);
    $stack->push(function ($next) use (&$recorded) {
        return function ($request, $options) use ($next, &$recorded) {
            $recorded[] = $request;
            return $next($request, $options);
        };
    });
    return new Client(['handler' => $stack, 'timeout' => 10]);
}

function remoteActorDoc(array $keys, string $uri, string $inbox, ?string $owner = null): array {
    return [
        '@context' => 'https://www.w3.org/ns/activitystreams',
        'id' => $uri,
        'type' => 'Person',
        'inbox' => $inbox,
        'publicKey' => ['id' => $uri . '#main-key', 'owner' => $owner ?? $uri, 'publicKeyPem' => $keys['public']],
    ];
}

function jsonResponse(array $doc): Response {
    return new Response(200, ['Content-Type' => 'application/activity+json'], json_encode($doc));
}

function signedInboxRequest(string $url, array $activity, string $keyId, string $privatePem, ?string $alias = 'alice'): ServerRequest {
    $request = new ServerRequest('POST', $url, ['Content-Type' => 'application/activity+json'], json_encode($activity));
    $request = $request->withParsedBody($activity);
    if ($alias !== null) $request = $request->withAttribute('alias', $alias);
    return (new MessageSigner())->sign($request, $keyId, $privatePem);
}

function makeActor(FakeModx $modx, array $keys, string $username, int $id): FakeActor {
    $actor = new FakeActor(['id' => $id, 'username' => $username, 'privatekey' => $keys['private'], 'publickey' => $keys['public'], 'manuallyApprovesFollowers' => 0]);
    $actor->modx = $modx;
    return $actor;
}

function addInboundRow(FakeModx $modx, array $data): FakeInbound {
    $row = new FakeInbound($data + ['createdon' => 1000]);
    $row->modx = $modx;
    if (!isset($row->data['id'])) $row->data['id'] = 500 + count($modx->inbounds);
    $modx->inbounds[] = $row;
    return $row;
}

function addActivityRow(FakeModx $modx, array $data): FakeActivity {
    $row = new FakeActivity($data);
    $row->modx = $modx;
    $modx->activities[] = $row;
    return $row;
}

function addResourceRow(FakeModx $modx, int $id, array $data = []): FakeResource {
    $row = new FakeResource($data + ['id' => $id, 'pagetitle' => 'P' . $id, 'description' => 'D' . $id, 'publishedon' => 1000, 'editedon' => 2000, 'published' => 1, 'deleted' => 0]);
    $modx->resources[$id] = $row;
    return $row;
}

function bodyOf($response): array {
    return json_decode((string)$response->getBody(), true);
}

/** Fresh environment: alice (1) publishes post 7 on resource 42, dave (2) post 8 on resource 43. */
function makeEnv(array $responses = [], array &$recorded = []): array {
    global $aliceKeys, $bobKeys;
    $modx = new FakeModx();
    $modx->config = ['site_url' => 'https://social.mysite.tld/'];
    $modx->fakeCache = new FakeCacheManager();
    $modx->cacheManager = $modx->fakeCache;
    $modx->actors[] = makeActor($modx, $aliceKeys, 'alice', 1);
    $modx->actors[] = makeActor($modx, $bobKeys, 'dave', 2);
    addActivityRow($modx, ['id' => 7, 'action' => 'Create', 'type' => 'Note', 'resource' => 42, 'actor' => 1, 'public' => 1, 'createdon' => 500]);
    addActivityRow($modx, ['id' => 8, 'action' => 'Create', 'type' => 'Note', 'resource' => 43, 'actor' => 2, 'public' => 1, 'createdon' => 500]);
    addResourceRow($modx, 42);
    addResourceRow($modx, 43);
    $config = new Configuration(['base_path_manage' => '/activitypub']);
    $inbox = new Inbox($modx, new FakeFactory(), $config, makeClient($responses, $recorded), new HttpFactory());
    return [$modx, $inbox, new Likes($modx, new FakeFactory(), $config), new Shares($modx, new FakeFactory(), $config), new Replies($modx, new FakeFactory(), $config), new Outbox($modx, new FakeFactory(), $config)];
}

function collectionRequest(string $collection, string $alias = 'alice', int $id = 7, int $page = 0): ServerRequest {
    $url = 'https://social.mysite.tld/activitypub/users/' . $alias . '/posts/' . $id . '/' . $collection;
    $request = new ServerRequest('GET', $url . ($page > 0 ? '?page=' . $page : ''));
    $request = $request->withAttribute('alias', $alias)->withAttribute('id', (string)$id);
    return $request->withQueryParams($page > 0 ? ['page' => $page] : []);
}

function outboxRequest(string $alias = 'alice', int $page = 1): ServerRequest {
    $request = new ServerRequest('GET', 'https://social.mysite.tld/activitypub/users/' . $alias . '/outbox?page=' . $page);
    $request = $request->withAttribute('alias', $alias);
    return $request->withQueryParams(['page' => $page]);
}

/** The canonical id map queries: one Create-row lookup per built page. */
function canonicalQueries(FakeModx $modx): int {
    $n = 0;
    foreach ($modx->queries as $query) {
        if ($query[0] !== 'select' || $query[1] !== 'activity') {
            continue;
        }
        foreach ((array)$query[2] as $call) {
            $conds = $call['conds'] ?? [];
            if (($conds['action'] ?? null) === 'Create' && isset($conds['resource:IN'])) {
                $n++;
            }
        }
    }
    return $n;
}

function resetQueries(FakeModx $modx): void {
    $modx->queries = [];
}

// =====================================================================
echo "--- 1. an edit keeps the object id of the post ---\n";
[$modx, $inbox, $likes, $shares, $replies, $outbox] = makeEnv();
$edit = addActivityRow($modx, ['id' => 12, 'action' => 'Update', 'type' => 'Note', 'resource' => 42, 'actor' => 1, 'public' => 1, 'createdon' => 600]);
$builder = new ActivityBuilder($modx);
$created = $builder->buildObject($modx->activities[0], OWNER);
$updated = $builder->buildObject($edit, OWNER);
check('1.1 the created object id', $created['id'], POST7);
check('1.2 the updated object id is the same', $updated['id'], POST7);
check('1.3 the edit keeps the pre-existing fields', array_slice(array_keys($updated), 0, 8), ['id', 'type', 'url', 'name', 'summary', 'content', 'published', 'sensitive']);

resetQueries($modx);
$activityDoc = $builder->buildActivity($edit, OWNER);
check('1.4 the update activity keeps its own id', $activityDoc['id'], OWNER . '/posts/12/activity');
check('1.5 the update activity object id is the publication id', $activityDoc['object']['id'], POST7);
check('1.6 the create activity id', $builder->buildActivity($modx->activities[0], OWNER)['id'], POST7 . '/activity');
check('1.7 the canonical helper agrees', ActivityBuilder::postUri(OWNER, 7), POST7);
check('1.8 the activity uri helper agrees', ActivityBuilder::activityUri(OWNER, 12), OWNER . '/posts/12/activity');

echo "--- 2. the tombstone carries the canonical id ---\n";
[$modx, $inbox, $likes, $shares, $replies, $outbox] = makeEnv();
// a delete row only exists for a resource that is gone or unpublished
addResourceRow($modx, 42, ['published' => 0]);
$delete = addActivityRow($modx, ['id' => 13, 'action' => 'Delete', 'type' => 'Tombstone', 'resource' => 42, 'actor' => 1, 'createdon' => 700]);
$tombstone = (new ActivityBuilder($modx))->buildObject($delete, OWNER);
check('2.1 the tombstone id is the publication id', $tombstone['id'], POST7);
check('2.2 the tombstone keeps its shape', $tombstone, ['id' => POST7, 'type' => 'Tombstone', 'published' => 'ISO(700)']);
check('2.3 the delete activity keeps its own id', (new ActivityBuilder($modx))->buildActivity($delete, OWNER)['id'], OWNER . '/posts/13/activity');
$orphan = new FakeActivity(['id' => 14, 'action' => 'Delete', 'type' => 'Tombstone', 'resource' => 0, 'actor' => 1, 'createdon' => 800]);
$orphan->modx = $modx;
check('2.4 a tombstone without a resource keeps its own id', (new ActivityBuilder($modx))->buildObject($orphan, OWNER)['id'], OWNER . '/posts/14');

echo "--- 3. the resolver returns the canonical URI ---\n";
[$modx, $inbox, $likes, $shares, $replies, $outbox] = makeEnv();
$edit = addActivityRow($modx, ['id' => 12, 'action' => 'Update', 'type' => 'Note', 'resource' => 42, 'actor' => 1, 'public' => 1, 'createdon' => 600]);
$resolver = new TargetResolver($modx, '/activitypub');
check('3.1 the post uri resolves to the canonical uri', $resolver->resolve(POST7)['uri'] ?? null, POST7);
check('3.2 the edit uri resolves to the canonical uri', $resolver->resolve(UPDATE7)['uri'] ?? null, POST7);
check('3.3 the activity uri of the edit resolves to the canonical uri', $resolver->resolve(UPDATE7 . '/activity')['uri'] ?? null, POST7);
check('3.4 the permalink resolves to the canonical uri', $resolver->resolve(PERMALINK7)['uri'] ?? null, POST7);
check('3.5 the permalink resolves to the post', ($r = $resolver->resolve(PERMALINK7)) === null ? null : [$r['activity']->get('id'), $r['resource']?->get('id')], [7, 42]);
check('3.6 a remote uri does not resolve', $resolver->resolve(BOB . '/statuses/101'), null);
check('3.7 an unknown permalink does not resolve', $resolver->resolve('https://social.mysite.tld/r999'), null);

echo "--- 4. the canonical id map costs one query per page ---\n";
[$modx, $inbox, $likes, $shares, $replies, $outbox] = makeEnv();
for ($i = 1; $i <= 10; $i++) {
    addActivityRow($modx, ['id' => 20 + $i, 'action' => 'Create', 'type' => 'Note', 'resource' => 60 + $i, 'actor' => 1, 'public' => 1, 'createdon' => 700 + $i]);
    addActivityRow($modx, ['id' => 40 + $i, 'action' => 'Update', 'type' => 'Note', 'resource' => 60 + $i, 'actor' => 1, 'public' => 1, 'createdon' => 900 + $i]);
    addResourceRow($modx, 60 + $i);
}
resetQueries($modx);
$page = bodyOf($outbox->get(outboxRequest('alice', 1)));
check('4.1 the page holds the ten newest activities', count($page['orderedItems']), 10);
check('4.2 one canonical id query for the whole page', canonicalQueries($modx), 1);
check('4.3 one grouped count query for the whole page', $modx->groupedQueries(), 1);
$updateItems = array_values(array_filter($page['orderedItems'], fn($item) => $item['type'] === 'Update'));
$objectIds = array_map(fn($item) => $item['object']['id'], $updateItems);
sort($objectIds);
check('4.4 every update object id is the publication id', $objectIds, array_map(fn($i) => OWNER . '/posts/' . (20 + $i), range(1, 10)));

// twenty posts on one page cost the same single query
[$modx, $inbox, $likes, $shares, $replies, $outbox] = makeEnv();
for ($i = 1; $i <= 20; $i++) {
    addActivityRow($modx, ['id' => 20 + $i, 'action' => 'Create', 'type' => 'Note', 'resource' => 60 + $i, 'actor' => 1, 'public' => 1, 'createdon' => 700 + $i]);
    addResourceRow($modx, 60 + $i);
}
resetQueries($modx);
bodyOf($outbox->get(outboxRequest('alice', 2)));
check('4.5 twenty posts still cost one canonical id query', canonicalQueries($modx), 1);
check('4.6 the outbox page is limited to ten activities', count(bodyOf($outbox->get(outboxRequest('alice', 1)))['orderedItems']), 10);

// the single post path without priming
[$modx, $inbox, $likes, $shares, $replies, $outbox] = makeEnv();
resetQueries($modx);
$builder = new ActivityBuilder($modx);
$builder->buildObject($modx->activities[0], OWNER);
check('4.7 one canonical id query for a single post', canonicalQueries($modx), 1);
$builder->buildObject($modx->activities[0], OWNER);
check('4.8 a repeated build reuses the map', canonicalQueries($modx), 1);

echo "--- 5. a resource without a create row falls back to its earliest row ---\n";
[$modx, $inbox, $likes, $shares, $replies, $outbox] = makeEnv();
$legacy = addActivityRow($modx, ['id' => 30, 'action' => 'Update', 'type' => 'Note', 'resource' => 70, 'actor' => 1, 'public' => 1, 'createdon' => 60]);
$older = addActivityRow($modx, ['id' => 29, 'action' => 'Update', 'type' => 'Note', 'resource' => 70, 'actor' => 1, 'public' => 1, 'createdon' => 50]);
addResourceRow($modx, 70);
$object = (new ActivityBuilder($modx))->buildObject($legacy, OWNER);
check('5.1 the object id is the earliest row of the resource', $object['id'], OWNER . '/posts/29');
check('5.2 the older row agrees', (new ActivityBuilder($modx))->buildObject($older, OWNER)['id'], OWNER . '/posts/29');

echo "--- 6. the canonical id is scoped per actor and the oldest create wins ---\n";
[$modx, $inbox, $likes, $shares, $replies, $outbox] = makeEnv();
addActivityRow($modx, ['id' => 40, 'action' => 'Create', 'type' => 'Note', 'resource' => 50, 'actor' => 1, 'public' => 1, 'createdon' => 100]);
addActivityRow($modx, ['id' => 41, 'action' => 'Update', 'type' => 'Note', 'resource' => 50, 'actor' => 2, 'public' => 1, 'createdon' => 200]);
addResourceRow($modx, 50);
$builder = new ActivityBuilder($modx);
check('6.1 the create row of actor 1 keeps its id', $builder->buildObject($modx->activities[2], OWNER)['id'], OWNER . '/posts/40');
check('6.2 the update of actor 2 falls back to its own row', $builder->buildObject($modx->activities[3], OWNER_DAVE)['id'], OWNER_DAVE . '/posts/41');

// a duplicate create row: the oldest one wins, whatever the id order is
[$modx, $inbox, $likes, $shares, $replies, $outbox] = makeEnv();
addActivityRow($modx, ['id' => 40, 'action' => 'Create', 'type' => 'Note', 'resource' => 51, 'actor' => 1, 'public' => 1, 'createdon' => 900]);
addActivityRow($modx, ['id' => 45, 'action' => 'Create', 'type' => 'Note', 'resource' => 51, 'actor' => 1, 'public' => 1, 'createdon' => 100]);
addResourceRow($modx, 51);
$builder = new ActivityBuilder($modx);
check('6.3 the oldest create row wins over the lowest id', $builder->buildObject($modx->activities[2], OWNER)['id'], OWNER . '/posts/45');

// the fallback of one resource must not steal the create row of another
[$modx, $inbox, $likes, $shares, $replies, $outbox] = makeEnv();
addActivityRow($modx, ['id' => 70, 'action' => 'Update', 'type' => 'Note', 'resource' => 70, 'actor' => 1, 'public' => 1, 'createdon' => 50]);
addActivityRow($modx, ['id' => 71, 'action' => 'Create', 'type' => 'Note', 'resource' => 71, 'actor' => 2, 'public' => 1, 'createdon' => 100]);
addActivityRow($modx, ['id' => 72, 'action' => 'Update', 'type' => 'Note', 'resource' => 71, 'actor' => 2, 'public' => 1, 'createdon' => 10]);
addActivityRow($modx, ['id' => 73, 'action' => 'Update', 'type' => 'Note', 'resource' => 71, 'actor' => 1, 'public' => 1, 'createdon' => 20]);
addActivityRow($modx, ['id' => 74, 'action' => 'Update', 'type' => 'Note', 'resource' => 70, 'actor' => 2, 'public' => 1, 'createdon' => 400]);
addResourceRow($modx, 70);
addResourceRow($modx, 71);
$builder = new ActivityBuilder($modx);
$builder->primeCanonicalIds($modx->activities);
check('6.4 the create row of the other actor keeps its id', $builder->buildObject($modx->activities[4], OWNER_DAVE)['id'], OWNER_DAVE . '/posts/71');
check('6.5 a resource without a create row keeps its earliest row', $builder->buildObject($modx->activities[2], OWNER)['id'], OWNER . '/posts/70');

echo "--- 7. a like on the permalink lands on the canonical post ---\n";
$recorded = [];
[$modx, $inbox, $likes, $shares, $replies, $outbox] = makeEnv([jsonResponse(remoteActorDoc($bobKeys, BOB, BOB . '/inbox'))], $recorded);
$permalinkLike = [
    '@context' => 'https://www.w3.org/ns/activitystreams',
    'id' => BOB . '#likes/1',
    'type' => 'Like',
    'actor' => BOB,
    'object' => PERMALINK7,
];
$resp = $inbox->post(signedInboxRequest(INBOX_URL, $permalinkLike, BOB . '#main-key', $bobKeys['private']));
check('7.1 the like is accepted', $resp->getStatusCode(), 202);
$row = $modx->inbounds[0];
check('7.2 the stored target is the canonical uri', $row->get('target'), POST7);
check('7.3 the stored resource is the post', $row->get('resource'), 42);
check('7.4 the payload keeps the permalink', json_decode((string)$row->get('payload'), true)['object'], PERMALINK7);
check('7.5 the payload is the raw activity', (string)$row->get('payload'), json_encode($permalinkLike));

echo "--- 8. a like on the edit uri lands on the canonical post too ---\n";
$recorded = [];
$likeActivity = [
    '@context' => 'https://www.w3.org/ns/activitystreams',
    'id' => CAROL . '#likes/2',
    'type' => 'Like',
    'actor' => CAROL,
    'object' => POST7,
];
[$modx, $inbox, $likes, $shares, $replies, $outbox] = makeEnv([jsonResponse(remoteActorDoc($carolKeys, CAROL, CAROL . '/inbox')), jsonResponse(remoteActorDoc($bobKeys, BOB, BOB . '/inbox'))], $recorded);
$edit = addActivityRow($modx, ['id' => 12, 'action' => 'Update', 'type' => 'Note', 'resource' => 42, 'actor' => 1, 'public' => 1, 'createdon' => 600]);
$aliasLike = ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => CAROL . '#likes/3', 'type' => 'Like', 'actor' => CAROL, 'object' => UPDATE7];
$inbox->post(signedInboxRequest(INBOX_URL, $aliasLike, CAROL . '#main-key', $carolKeys['private']));
check('8.1 the stored target is the canonical uri', $modx->inbounds[0]->get('target'), POST7);
// the same actor, the same post through a different uri: the same interaction
$inbox->post(signedInboxRequest(INBOX_URL, $likeActivity, CAROL . '#main-key', $carolKeys['private']));
check('8.2 the like through the canonical uri is the same interaction', count($modx->inbounds), 1);
$bobLike = ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => BOB . '#likes/4', 'type' => 'Like', 'actor' => BOB, 'object' => POST7];
$inbox->post(signedInboxRequest(INBOX_URL, $bobLike, BOB . '#main-key', $bobKeys['private']));
check('8.3 a like of another actor is stored', count($modx->inbounds), 2);
check('8.4 both likes carry the canonical target', array_map(fn($row) => $row->get('target'), $modx->inbounds), [POST7, POST7]);

echo "--- 9. a remote target stays as it was sent ---\n";
$recorded = [];
$erinKeys = makeKey();
[$modx, $inbox, $likes, $shares, $replies, $outbox] = makeEnv([jsonResponse(remoteActorDoc($erinKeys, ERIN, ERIN . '/inbox'))], $recorded);
$remoteLike = ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => ERIN . '#likes/9', 'type' => 'Like', 'actor' => ERIN, 'object' => BOB . '/statuses/500'];
$inbox->post(signedInboxRequest(INBOX_URL, $remoteLike, ERIN . '#main-key', $erinKeys['private']));
check('9.1 the remote target is verbatim', $modx->inbounds[0]->get('target'), BOB . '/statuses/500');
check('9.2 the remote like has no resource', $modx->inbounds[0]->get('resource'), null);

echo "--- 10. the counts of a post do not split across its rows ---\n";
$recorded = [];
[$modx, $inbox, $likes, $shares, $replies, $outbox] = makeEnv([
    jsonResponse(remoteActorDoc($bobKeys, BOB, BOB . '/inbox')),
    jsonResponse(remoteActorDoc($carolKeys, CAROL, CAROL . '/inbox')),
], $recorded);
$edit = addActivityRow($modx, ['id' => 12, 'action' => 'Update', 'type' => 'Note', 'resource' => 42, 'actor' => 1, 'public' => 1, 'createdon' => 600]);
// the permalink like and the canonical uri like are two interactions with one post
$inbox->post(signedInboxRequest(INBOX_URL, ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => BOB . '#likes/1', 'type' => 'Like', 'actor' => BOB, 'object' => PERMALINK7], BOB . '#main-key', $bobKeys['private']));
$inbox->post(signedInboxRequest(INBOX_URL, ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => CAROL . '#likes/2', 'type' => 'Like', 'actor' => CAROL, 'object' => POST7], CAROL . '#main-key', $carolKeys['private']));
$builder = new ActivityBuilder($modx);
$object = $builder->buildObject($modx->activities[0], OWNER);
check('10.1 the likes of the permalink and of the uri are counted together', $object['likes'], ['type' => 'Collection', 'totalItems' => 2, 'first' => POST7 . '/likes']);
check('10.2 the likes collection holds both', bodyOf($likes->get(collectionRequest('likes')))['totalItems'], 2);
check('10.3 the update row counts the same', $builder->buildObject($edit, OWNER)['likes']['totalItems'], 2);

// a like stored before the targets were normalized is counted via its resource
[$modx, $inbox, $likes, $shares, $replies, $outbox] = makeEnv();
$edit = addActivityRow($modx, ['id' => 12, 'action' => 'Update', 'type' => 'Note', 'resource' => 42, 'actor' => 1, 'public' => 1, 'createdon' => 600]);
addInboundRow($modx, ['actor' => BOB, 'type' => 'Like', 'remoteid' => BOB . '#likes/1', 'target' => POST7, 'resource' => 42, 'payload' => '{}', 'createdon' => 100]);
addInboundRow($modx, ['actor' => CAROL, 'type' => 'Like', 'remoteid' => CAROL . '#likes/2', 'target' => UPDATE7, 'resource' => 42, 'payload' => '{}', 'createdon' => 200]);
$object = (new ActivityBuilder($modx))->buildObject($edit, OWNER);
check('10.4 a like stored with an alias uri is counted', $object['likes']['totalItems'], 2);
check('10.5 the collection counts both', bodyOf($likes->get(collectionRequest('likes')))['totalItems'], 2);

echo "--- 11. an undone like is found on its canonical target ---\n";
$recorded = [];
[$modx, $inbox, $likes, $shares, $replies, $outbox] = makeEnv([jsonResponse(remoteActorDoc($bobKeys, BOB, BOB . '/inbox'))], $recorded);
$permalinkLike = ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => BOB . '#likes/1', 'type' => 'Like', 'actor' => BOB, 'object' => PERMALINK7];
$inbox->post(signedInboxRequest(INBOX_URL, $permalinkLike, BOB . '#main-key', $bobKeys['private']));
check('11.1 the like is stored', count($modx->inbounds), 1);
$undo = ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => BOB . '#undo/1', 'type' => 'Undo', 'actor' => BOB, 'object' => ['id' => BOB . '#likes/1', 'type' => 'Like', 'actor' => BOB, 'object' => PERMALINK7]];
$inbox->post(signedInboxRequest(INBOX_URL, $undo, BOB . '#main-key', $bobKeys['private']));
check('11.2 the undo removed the like', count($modx->inbounds), 0);
// an undo that only names the permalink as a plain string object
$recorded = [];
[$modx, $inbox, $likes, $shares, $replies, $outbox] = makeEnv([jsonResponse(remoteActorDoc($bobKeys, BOB, BOB . '/inbox'))], $recorded);
$inbox->post(signedInboxRequest(INBOX_URL, $permalinkLike, BOB . '#main-key', $bobKeys['private']));
$plainUndo = ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => BOB . '#undo/2', 'type' => 'Undo', 'actor' => BOB, 'object' => PERMALINK7];
$inbox->post(signedInboxRequest(INBOX_URL, $plainUndo, BOB . '#main-key', $bobKeys['private']));
check('11.3 the plain string undo removed the like', count($modx->inbounds), 0);

echo "--- 12. the collections of the object name the canonical uri ---\n";
[$modx, $inbox, $likes, $shares, $replies, $outbox] = makeEnv();
addInboundRow($modx, ['actor' => BOB, 'type' => 'Like', 'remoteid' => BOB . '#likes/1', 'target' => POST7, 'resource' => 42, 'payload' => '{}', 'createdon' => 100]);
addInboundRow($modx, ['actor' => CAROL, 'type' => 'Create', 'remoteid' => CAROL . '/statuses/9/activity', 'target' => CAROL . '/statuses/9', 'resource' => 42, 'payload' => '{}', 'createdon' => 200]);
$builder = new ActivityBuilder($modx);
$object = $builder->buildObject($modx->activities[0], OWNER);
foreach (['replies' => $replies, 'likes' => $likes, 'shares' => $shares] as $collection => $controller) {
    $head = bodyOf($controller->get(collectionRequest($collection)));
    check('12 ' . $collection . ' is served under the canonical uri', $head['id'], $object[$collection]['first']);
    check('12 ' . $collection . ' count', $head['totalItems'], $object[$collection]['totalItems']);
}

echo "--- 13. the exact json of an edit ---\n";
[$modx, $inbox, $likes, $shares, $replies, $outbox] = makeEnv();
$edit = addActivityRow($modx, ['id' => 12, 'action' => 'Update', 'type' => 'Note', 'resource' => 42, 'actor' => 1, 'public' => 1, 'createdon' => 600]);
addInboundRow($modx, ['actor' => BOB, 'type' => 'Like', 'remoteid' => BOB . '#likes/1', 'target' => POST7, 'resource' => 42, 'payload' => '{}', 'createdon' => 100]);
$builder = new ActivityBuilder($modx);
echo "CREATE ACTIVITY:\n", json_encode($builder->buildActivity($modx->activities[0], OWNER), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
echo "UPDATE ACTIVITY:\n", json_encode($builder->buildActivity($edit, OWNER), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";

echo $fail === 0 ? "\nALL CHECKS PASSED\n" : "\n{$fail} CHECK(S) FAILED\n";
exit($fail === 0 ? 0 : 1);

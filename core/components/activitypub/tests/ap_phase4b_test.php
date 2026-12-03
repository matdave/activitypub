<?php
// Phase 4b harness: the replies/likes/shares collections of a local post, the
// counts on the local post object and the canonical post URI alignment.
// Pattern follows ap_phase4a_test.php.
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
use MatDave\ActivityPub\Api\Exceptions\RestfulException;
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

class FakeCacheManager
{
    public array $store = [];
    public int $gets = 0;
    public int $sets = 0;
    public bool $explode = false;
    public function get($key, $options = []) { $this->gets++; return $this->store[$key] ?? null; }
    public function set($key, $value, $lifetime = 0, $options = []) {
        $this->sets++;
        if ($this->explode) throw new RuntimeException('cache backend down');
        $this->store[$key] = $value;
        return true;
    }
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

/** The statement of the grouped count query. */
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

/** Minimal emulation of the xPDOQuery calls the controllers make. */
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

    /** The conditions of one group, joined the way xPDO joins them. */
    private static function evalGroup($row, array $conds): bool {
        $result = null;
        foreach ($conds as $key => $value) {
            if (is_int($key) && is_array($value)) {
                // a nested group is parenthesized, so it joins with AND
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

    /** The grouped aggregate query of the inbound counts. */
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
    /** Every query the controllers ran, as [kind, ...] */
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
        $this->queries[] = ['count', is_a((string)$className, Inbound::class, true) ? 'inbound' : (string)$className];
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
        $this->queries[] = ['select', is_a((string)$className, Inbound::class, true) ? 'inbound' : (string)$className];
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

    /** Loose array-criteria match or FakeQuery application, snapshotting rows. */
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

    /** The number of grouped count queries the controllers ran. */
    public function groupedQueries(): int
    {
        return count(array_filter($this->queries, fn($q) => $q[0] === 'grouped'));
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

/** Fresh environment: alice (1) + dave (2) with activities 7/8 on resources 42/43. */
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

$likeActivity = [
    '@context' => 'https://www.w3.org/ns/activitystreams',
    'id' => BOB . '#likes/1',
    'type' => 'Like',
    'actor' => BOB,
    'object' => POST7,
];
$announceActivity = [
    '@context' => 'https://www.w3.org/ns/activitystreams',
    'id' => CAROL . '#boosts/9',
    'type' => 'Announce',
    'actor' => CAROL,
    'object' => POST7,
];
$replyActivity = [
    '@context' => 'https://www.w3.org/ns/activitystreams',
    'id' => BOB . '/statuses/101/activity',
    'type' => 'Create',
    'actor' => BOB,
    'object' => ['id' => BOB . '/statuses/101', 'type' => 'Note', 'inReplyTo' => POST7, 'content' => 'nice post'],
];

// =====================================================================
echo "--- 1. the canonical local post URI ---\n";

[$modx, $inbox, $likes, $shares, $replies, $outbox] = makeEnv();
$builder = new ActivityBuilder($modx);
$object = $builder->buildObject($modx->activities[0], OWNER);
check('1.1 the builder emits the canonical post URI', $object['id'], POST7);
check('1.2 the canonical URI helper agrees', ActivityBuilder::postUri(OWNER, 7), POST7);
check('1.3 the activity URI helper agrees', ActivityBuilder::activityUri(OWNER, 7), POST7 . '/activity');

$resolver = new TargetResolver($modx, '/activitypub');
$resolved = $resolver->resolve($object['id']);
check('1.4 the builder-emitted object id resolves', $resolved === null ? null : [$resolved['activity']->get('id'), $resolved['resource']?->get('id')], [7, 42]);
check('1.5 the resolver returns the canonical URI', $resolved['uri'] ?? null, POST7);

foreach (['/activity', '/', '/replies', '/likes', '/shares'] as $alias) {
    $resolved = $resolver->resolve(POST7 . $alias);
    check('1.6 alias ' . $alias . ' resolves to the post', $resolved === null ? null : $resolved['activity']->get('id'), 7);
}
check('1.7 a remote URI does not resolve', $resolver->resolve(BOB . '/statuses/101'), null);
check('1.8 an unknown post does not resolve', $resolver->resolve(OWNER . '/posts/999'), null);
check('1.9 the actor URI does not resolve', $resolver->resolve(OWNER), null);

// 1.10 the inbound Like of the builder-emitted object id resolves to the post
$recorded = [];
[$modx, $inbox] = makeEnv([jsonResponse(remoteActorDoc($bobKeys, BOB, BOB . '/inbox'))], $recorded);
$resp = $inbox->post(signedInboxRequest(INBOX_URL, $likeActivity, BOB . '#main-key', $bobKeys['private']));
check('1.10 the Like is stored', $resp->getStatusCode(), 202);
$row = $modx->inbounds[0];
check('1.10 the stored target is the builder-emitted object id', $row->get('target'), POST7);
check('1.10 the stored resource is the post', $row->get('resource'), 42);
$resolved = (new TargetResolver($modx, '/activitypub'))->resolve($row->get('target'));
check('1.10 the stored target resolves to the post', $resolved === null ? null : [$resolved['activity']->get('id'), $resolved['resource']?->get('id')], [7, 42]);

echo "--- 2. the likes collection ---\n";
[$modx, $inbox, $likes, $shares, $replies, $outbox] = makeEnv();
$like1 = addInboundRow($modx, ['actor' => BOB, 'type' => 'Like', 'remoteid' => BOB . '#likes/1', 'target' => POST7, 'resource' => 42, 'payload' => json_encode($likeActivity), 'createdon' => 100]);
$like2 = addInboundRow($modx, ['actor' => CAROL, 'type' => 'Like', 'remoteid' => CAROL . '#likes/2', 'target' => POST7, 'resource' => 42, 'payload' => json_encode(['id' => CAROL . '#likes/2', 'type' => 'Like', 'actor' => CAROL, 'object' => POST7]), 'createdon' => 200]);
$otherLike = addInboundRow($modx, ['actor' => ERIN, 'type' => 'Like', 'remoteid' => ERIN . '#likes/3', 'target' => POST8, 'resource' => 43, 'payload' => '{}', 'createdon' => 300]);

$head = bodyOf($likes->get(collectionRequest('likes')));
check('2.1 head type', $head['type'], 'OrderedCollection');
check('2.1 head id', $head['id'], POST7 . '/likes');
check('2.1 head totalItems', $head['totalItems'], 2);
check('2.1 head first', $head['first'], POST7 . '/likes?page=1');
check('2.1 head has no items', isset($head['orderedItems']), false);

$page = bodyOf($likes->get(collectionRequest('likes', 'alice', 7, 1)));
check('2.2 page type', $page['type'], 'OrderedCollectionPage');
check('2.2 page id', $page['id'], POST7 . '/likes?page=1');
check('2.2 page partOf', $page['partOf'], POST7 . '/likes');
check('2.2 page totalItems', $page['totalItems'], 2);
check('2.2 newest first', array_column($page['orderedItems'], 'id'), [CAROL . '#likes/2', BOB . '#likes/1']);
check('2.2 compact item shape', $page['orderedItems'][1], ['id' => BOB . '#likes/1', 'type' => 'Like', 'actor' => BOB, 'object' => POST7]);
check('2.2 no next', isset($page['next']), false);
check('2.2 no prev', isset($page['prev']), false);
check('2.3 the like of another post is not listed', in_array(ERIN . '#likes/3', array_column($page['orderedItems'], 'id')), false);

echo "--- 3. the shares collection ---\n";
[$modx, $inbox, $likes, $shares, $replies, $outbox] = makeEnv();
$boost = addInboundRow($modx, ['actor' => CAROL, 'type' => 'Announce', 'remoteid' => CAROL . '#boosts/9', 'target' => POST7, 'resource' => 42, 'payload' => json_encode($announceActivity), 'createdon' => 100]);
// an announce of something else, stored with the shared object as its target
$otherBoost = addInboundRow($modx, ['actor' => ERIN, 'type' => 'Announce', 'remoteid' => ERIN . '#boosts/1', 'target' => BOB . '/statuses/500', 'resource' => null, 'payload' => '{}', 'createdon' => 200]);

$head = bodyOf($shares->get(collectionRequest('shares')));
check('3.1 head totalItems', $head['totalItems'], 1);
check('3.1 head id', $head['id'], POST7 . '/shares');
$page = bodyOf($shares->get(collectionRequest('shares', 'alice', 7, 1)));
check('3.2 the boost is listed', array_column($page['orderedItems'], 'id'), [CAROL . '#boosts/9']);
check('3.2 the item shape', $page['orderedItems'][0], ['id' => CAROL . '#boosts/9', 'type' => 'Announce', 'actor' => CAROL, 'object' => POST7]);
check('3.3 an announce of another object is not listed', in_array(ERIN . '#boosts/1', array_column($page['orderedItems'], 'id')), false);

echo "--- 4. the replies collection ---\n";
[$modx, $inbox, $likes, $shares, $replies, $outbox] = makeEnv();
// a reply that names the post in its inReplyTo: the row carries the resource
$reply = addInboundRow($modx, ['actor' => BOB, 'type' => 'Create', 'remoteid' => BOB . '/statuses/101/activity', 'target' => BOB . '/statuses/101', 'resource' => 42, 'payload' => json_encode($replyActivity), 'createdon' => 100]);
// a reply without an id: the row carries the post URI as its target
$idlessReply = addInboundRow($modx, ['actor' => CAROL, 'type' => 'Create', 'remoteid' => null, 'target' => POST7, 'resource' => 42, 'payload' => json_encode(['type' => 'Create', 'actor' => CAROL, 'object' => ['type' => 'Note', 'inReplyTo' => POST7]]), 'createdon' => 200]);
// a reply to another post
$otherReply = addInboundRow($modx, ['actor' => ERIN, 'type' => 'Create', 'remoteid' => ERIN . '/statuses/9/activity', 'target' => ERIN . '/statuses/9', 'resource' => 43, 'payload' => '{}', 'createdon' => 300]);

$head = bodyOf($replies->get(collectionRequest('replies')));
check('4.1 head totalItems', $head['totalItems'], 2);
check('4.1 head id', $head['id'], POST7 . '/replies');
$page = bodyOf($replies->get(collectionRequest('replies', 'alice', 7, 1)));
check('4.2 both replies are listed', array_column($page['orderedItems'], 'id'), [null, BOB . '/statuses/101/activity']);
check('4.2 the reply of another post is not listed', in_array(ERIN . '/statuses/9/activity', array_column($page['orderedItems'], 'id')), false);

echo "--- 5. paging ---\n";
[$modx, $inbox, $likes, $shares, $replies, $outbox] = makeEnv();
for ($i = 1; $i <= 12; $i++) {
    addInboundRow($modx, ['actor' => BOB, 'type' => 'Like', 'remoteid' => BOB . '#likes/' . $i, 'target' => POST7, 'resource' => 42, 'payload' => '{}', 'createdon' => $i]);
}
$page1 = bodyOf($likes->get(collectionRequest('likes', 'alice', 7, 1)));
check('5.1 page1 total', $page1['totalItems'], 12);
check('5.1 page1 items', count($page1['orderedItems']), 10);
check('5.1 page1 next', $page1['next'], POST7 . '/likes?page=2');
check('5.1 page1 no prev', isset($page1['prev']), false);
$page2 = bodyOf($likes->get(collectionRequest('likes', 'alice', 7, 2)));
check('5.2 page2 items', count($page2['orderedItems']), 2);
check('5.2 page2 prev', $page2['prev'], POST7 . '/likes?page=1');
check('5.2 page2 no next', isset($page2['next']), false);
check('5.2 page2 newest first', $page2['orderedItems'][0]['id'], BOB . '#likes/2');

echo "--- 6. unknown posts and actors ---\n";
[$modx, $inbox, $likes, $shares, $replies, $outbox] = makeEnv();
foreach ([
    'unknown post' => [collectionRequest('likes', 'alice', 999), $likes],
    'unknown actor' => [collectionRequest('likes', 'ghost', 7), $likes],
    'never published post' => [collectionRequest('replies', 'alice', 12345), $replies],
] as $label => [$request, $controller]) {
    try {
        $controller->get($request);
        check('6 ' . $label . ' throws notFound', false, true);
    } catch (RestfulException $e) {
        check('6 ' . $label . ' throws notFound', $e->getStatusCode(), 404);
    }
}

// a deleted post: the Delete row is a tombstone, the collections are gone
[$modx, $inbox, $likes, $shares, $replies, $outbox] = makeEnv();
addActivityRow($modx, ['id' => 9, 'action' => 'Delete', 'type' => 'Tombstone', 'resource' => 42, 'actor' => 1, 'createdon' => 600]);
try {
    $likes->get(collectionRequest('likes', 'alice', 9));
    check('6 deleted post throws notFound', false, true);
} catch (RestfulException $e) {
    check('6 deleted post throws notFound', $e->getStatusCode(), 404);
}

echo "--- 7. the counts on the local post object ---\n";
[$modx, $inbox, $likes, $shares, $replies, $outbox] = makeEnv();
addInboundRow($modx, ['actor' => BOB, 'type' => 'Like', 'remoteid' => BOB . '#likes/1', 'target' => POST7, 'resource' => 42, 'payload' => '{}', 'createdon' => 100]);
addInboundRow($modx, ['actor' => CAROL, 'type' => 'Like', 'remoteid' => CAROL . '#likes/2', 'target' => POST7, 'resource' => 42, 'payload' => '{}', 'createdon' => 200]);
addInboundRow($modx, ['actor' => CAROL, 'type' => 'Announce', 'remoteid' => CAROL . '#boosts/9', 'target' => POST7, 'resource' => 42, 'payload' => '{}', 'createdon' => 300]);
addInboundRow($modx, ['actor' => BOB, 'type' => 'Create', 'remoteid' => BOB . '/statuses/101/activity', 'target' => BOB . '/statuses/101', 'resource' => 42, 'payload' => '{}', 'createdon' => 400]);

$builder = new ActivityBuilder($modx);
$object = $builder->buildObject($modx->activities[0], OWNER);
check('7.1 the replies collection', $object['replies'], ['type' => 'Collection', 'totalItems' => 1, 'first' => POST7 . '/replies']);
check('7.1 the likes collection', $object['likes'], ['type' => 'Collection', 'totalItems' => 2, 'first' => POST7 . '/likes']);
check('7.1 the shares collection', $object['shares'], ['type' => 'Collection', 'totalItems' => 1, 'first' => POST7 . '/shares']);
check('7.2 the pre-existing fields are untouched', array_slice(array_keys($object), 0, 8), ['id', 'type', 'url', 'name', 'summary', 'content', 'published', 'sensitive']);

// 7.3 the counts equal the size of the collections
check('7.3 the likes count equals the collection size', $object['likes']['totalItems'], bodyOf($likes->get(collectionRequest('likes')))['totalItems']);
check('7.3 the shares count equals the collection size', $object['shares']['totalItems'], bodyOf($shares->get(collectionRequest('shares')))['totalItems']);
check('7.3 the replies count equals the collection size', $object['replies']['totalItems'], bodyOf($replies->get(collectionRequest('replies')))['totalItems']);

// 7.4 a tombstone has no collections
$tombstone = $builder->buildObject($modx->activities[0], OWNER);
$deleteRow = new FakeActivity(['id' => 9, 'action' => 'Delete', 'type' => 'Tombstone', 'resource' => 0, 'actor' => 1, 'createdon' => 600]);
$deleteRow->modx = $modx;
$tombstone = $builder->buildObject($deleteRow, OWNER);
check('7.4 a tombstone has no collections', array_values(array_intersect(['replies', 'likes', 'shares'], array_keys($tombstone))), []);
check('7.4 a tombstone keeps its shape', $tombstone, ['id' => OWNER . '/posts/9', 'type' => 'Tombstone', 'published' => 'ISO(600)']);

echo "--- 8. an undone like drops out of the counts ---\n";
$recorded = [];
[$modx, $inbox, $likes, $shares, $replies, $outbox] = makeEnv([jsonResponse(remoteActorDoc($bobKeys, BOB, BOB . '/inbox'))], $recorded);
$inbox->post(signedInboxRequest(INBOX_URL, $likeActivity, BOB . '#main-key', $bobKeys['private']));
$builder = new ActivityBuilder($modx);
$object = $builder->buildObject($modx->activities[0], OWNER);
check('8.1 the like is counted', $object['likes']['totalItems'], 1);
check('8.1 the collection holds the like', bodyOf($likes->get(collectionRequest('likes')))['totalItems'], 1);

$undoLike = [
    '@context' => 'https://www.w3.org/ns/activitystreams',
    'id' => BOB . '#undo/1',
    'type' => 'Undo',
    'actor' => BOB,
    'object' => ['id' => BOB . '#likes/1', 'type' => 'Like', 'actor' => BOB, 'object' => POST7],
];
$resp = $inbox->post(signedInboxRequest(INBOX_URL, $undoLike, BOB . '#main-key', $bobKeys['private']));
check('8.2 the undo is accepted', $resp->getStatusCode(), 202);
check('8.2 the row is gone', count($modx->inbounds), 0);
$builder = new ActivityBuilder($modx);
$object = $builder->buildObject($modx->activities[0], OWNER);
check('8.3 the count drops', $object['likes']['totalItems'], 0);
check('8.3 the collection is empty', bodyOf($likes->get(collectionRequest('likes')))['totalItems'], 0);

echo "--- 9. one grouped count query per page ---\n";
[$modx, $inbox, $likes, $shares, $replies, $outbox] = makeEnv();
for ($i = 1; $i <= 5; $i++) {
    addActivityRow($modx, ['id' => 20 + $i, 'action' => 'Create', 'type' => 'Note', 'resource' => 60 + $i, 'actor' => 1, 'public' => 1, 'createdon' => 700 + $i]);
    addResourceRow($modx, 60 + $i);
    addInboundRow($modx, ['actor' => BOB, 'type' => 'Like', 'remoteid' => BOB . '#likes/' . $i, 'target' => OWNER . '/posts/' . (20 + $i), 'resource' => 60 + $i, 'payload' => '{}', 'createdon' => $i]);
}
$modx->queries = [];
$page = bodyOf($outbox->get(outboxRequest('alice', 1)));
check('9.1 the page holds every activity', count($page['orderedItems']), 6);
check('9.1 exactly one grouped count query', $modx->groupedQueries(), 1);
// the page costs five queries since 0.6.0: the count, the activities, the
// grouped counts, the row that published every post of the page and the
// ap_resource hashtags of the whole page
check('9.1 the page costs five queries in total', count($modx->queries), 5);
$counts = [];
foreach ($page['orderedItems'] as $item) {
    if (isset($item['object']['likes'])) {
        $counts[$item['object']['id']] = $item['object']['likes']['totalItems'];
    }
}
check('9.2 every post of the page carries its own count', $counts[OWNER . '/posts/21'], 1);
check('9.2 the other posts have no likes', $counts[OWNER . '/posts/7'], 0);
$grouped = array_values(array_filter($modx->queries, fn($q) => $q[0] === 'grouped'));
check('9.3 the grouped query groups by resource, type and target', $grouped[0][2], ['resource, type, target']);
check('9.3 the grouped query selects the count', $grouped[0][3], ['resource' => 'resource', 'type' => 'type', 'target' => 'target', 'total' => 'COUNT(*)']);
$conds = $grouped[0][1][0]['conds'];
sort($conds[0]['resource:IN']);
sort($conds[0]['OR:target:IN']);
$expectedUris = [POST7, OWNER . '/posts/21', OWNER . '/posts/22', OWNER . '/posts/23', OWNER . '/posts/24', OWNER . '/posts/25'];
sort($expectedUris);
check('9.3 the grouped query reads the resources of the page', $conds[0]['resource:IN'], [42, 61, 62, 63, 64, 65]);
check('9.3 the grouped query reads the URIs of the page', $conds[0]['OR:target:IN'], $expectedUris);

echo "--- 10. the single post path ---\n";
[$modx, $inbox, $likes, $shares, $replies, $outbox] = makeEnv();
addInboundRow($modx, ['actor' => BOB, 'type' => 'Like', 'remoteid' => BOB . '#likes/1', 'target' => POST7, 'resource' => 42, 'payload' => '{}', 'createdon' => 100]);
$modx->queries = [];
$builder = new ActivityBuilder($modx);
$object = $builder->buildObject($modx->activities[0], OWNER);
check('10.1 one grouped query for the single post', $modx->groupedQueries(), 1);
check('10.1 the count is read', $object['likes']['totalItems'], 1);

echo "--- 11. the collection URI of the object matches the endpoint ---\n";
[$modx, $inbox, $likes, $shares, $replies, $outbox] = makeEnv();
$builder = new ActivityBuilder($modx);
$object = $builder->buildObject($modx->activities[0], OWNER);
foreach (['replies' => $replies, 'likes' => $likes, 'shares' => $shares] as $collection => $controller) {
    $head = bodyOf($controller->get(collectionRequest($collection)));
    check('11 ' . $collection . ' the first uri is the collection uri', $object[$collection]['first'], $head['id']);
    check('11 ' . $collection . ' the endpoint points at its first page', $head['first'], $head['id'] . '?page=1');
}

// an unpublished post has no collections either
[$modx, $inbox, $likes, $shares, $replies, $outbox] = makeEnv();
addResourceRow($modx, 42, ['published' => 0]);
try {
    $likes->get(collectionRequest('likes'));
    check('11 unpublished post throws notFound', false, true);
} catch (RestfulException $e) {
    check('11 unpublished post throws notFound', $e->getStatusCode(), 404);
}
$object = (new ActivityBuilder($modx))->buildObject($modx->activities[0], OWNER);
check('11 an unpublished post has no collections', array_values(array_intersect(['replies', 'likes', 'shares'], array_keys($object))), []);

// the routes are registered
$routes = file_get_contents(__DIR__ . '/../config/routes.php');
foreach (['replies' => 'Replies', 'likes' => 'Likes', 'shares' => 'Shares'] as $collection => $class) {
    check('11 the ' . $collection . ' route is registered', str_contains($routes, "self::ID . '/" . $collection . "', " . $class . "::class"), true);
}

echo "--- 12. the exact JSON ---\n";
[$modx, $inbox, $likes, $shares, $replies, $outbox] = makeEnv();
addInboundRow($modx, ['actor' => BOB, 'type' => 'Like', 'remoteid' => BOB . '#likes/1', 'target' => POST7, 'resource' => 42, 'payload' => json_encode($likeActivity), 'createdon' => 100]);
echo "COLLECTION HEAD:\n", json_encode(bodyOf($likes->get(collectionRequest('likes'))), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
echo "COLLECTION PAGE:\n", json_encode(bodyOf($likes->get(collectionRequest('likes', 'alice', 7, 1))), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
echo "POST OBJECT:\n", json_encode((new ActivityBuilder($modx))->buildObject($modx->activities[0], OWNER), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";

echo $fail === 0 ? "\nALL CHECKS PASSED\n" : "\n{$fail} CHECK(S) FAILED\n";
exit($fail === 0 ? 0 : 1);

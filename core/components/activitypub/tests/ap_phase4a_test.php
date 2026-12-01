<?php
// Phase 4a harness: inbound storage (Create/Like/Announce) with idempotency,
// Undo Like/Announce, Delete of actors and retracted posts, signature
// enforcement (401/403/spoof), GET inbox collections, key + actor caching.
// Pattern follows ap_phase3b_test.php.
require __DIR__ . '/../vendor/autoload.php';

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use MatDave\ActivityPub\Api\Configuration;
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Inbox;
use MatDave\ActivityPub\Api\Exceptions\RestfulException;
use MatDave\ActivityPub\Model\Activity;
use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Model\Follower;
use MatDave\ActivityPub\Model\Inbound;
use MatDave\ActivityPub\Utils\Delivery;
use MatDave\ActivityPub\Utils\Signatures\MessageSigner;
use MatDave\ActivityPub\Utils\TargetResolver;
use MODX\Revolution\modResource;
use MODX\Revolution\modUser;
use MODX\Revolution\modX;
use phpseclib3\Crypt\RSA;

const OWNER = 'https://social.mysite.tld/activitypub/users/alice';
const OWNER_DAVE = 'https://social.mysite.tld/activitypub/users/dave';
const POST7 = OWNER . '/posts/7';
const POST8 = OWNER_DAVE . '/posts/8';
const BOB = 'https://remote.example/bob';
const CAROL = 'https://remote.example/carol';
const ERIN = 'https://remote.example/@erin';
const GINA = 'https://mastodon.example/users/gina';
const INBOX_URL = 'https://social.mysite.tld/activitypub/users/alice/inbox';
const CREATE_URI = BOB . '/statuses/101/activity';
const REPLY_URI = BOB . '/statuses/101';

// ---------- keys (real phpseclib) ----------

function makeKey(): array {
    $key = RSA::createKey(2048)->withHash('sha256');
    return ['private' => (string)$key, 'public' => (string)$key->getPublicKey()];
}
$aliceKeys = makeKey();
$bobKeys = makeKey();
$carolKeys = makeKey();
$trudyKeys = makeKey();
$ginaKeys = makeKey();

// ---------- fakes ----------

class FakeActor extends Actor
{
    public array $data = ['fullname' => '', 'privatekey' => '', 'publickey' => '', 'profile' => '', 'icon' => '', 'manuallyApprovesFollowers' => 0];
    public FakeModx $modx;
    public function __construct(array $data = []) { $this->data = $data + $this->data; }
    public function set($k, $v = null, $vType = '') { $this->data[$k] = $v; return $this; }
    public function get($k, $format = null, $formatTemplate = null) { return $this->data[$k] ?? null; }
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
}

class FakeResource extends modResource
{
    public $context_key = 'web';
    public array $data;
    public function __construct(array $data = []) { $this->data = $data; }
    public function set($k, $v = null, $vType = '') { $this->data[$k] = $v; return $this; }
    public function get($k, $format = null, $formatTemplate = null) { return $this->data[$k] ?? null; }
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

/** Minimal emulation of the xPDOQuery calls the controllers make. */
class FakeQuery
{
    public array $calls = [];
    public ?string $sortby = null;
    public string $sortdir = 'ASC';
    public int $limit = 0;
    public int $offset = 0;
    public function where($conditions, $conjunction = 'AND') { $this->calls[] = ['conj' => $conjunction, 'conds' => (array)$conditions]; return $this; }
    public function orCondition($conditions) { return $this->where($conditions, 'OR'); }
    public function sortby($column, $direction = 'ASC') { $this->sortby = $column; $this->sortdir = $direction; return $this; }
    public function limit($limit, $offset = 0) { $this->limit = (int)$limit; $this->offset = (int)$offset; return $this; }
    public function select($columns) { return $this; }

    public function apply(array $rows): array {
        $kept = [];
        foreach ($rows as $row) {
            $keep = null;
            foreach ($this->calls as $i => $call) {
                $callResult = self::evalConds($row, $call['conds']);
                $keep = $i === 0 ? $callResult : ($call['conj'] === 'OR' ? ($keep || $callResult) : ($keep && $callResult));
            }
            if ($keep !== false) $kept[] = $row;
        }
        if ($this->sortby !== null) {
            usort($kept, function ($a, $b) {
                $cmp = $a->get($this->sortby) <=> $b->get($this->sortby);
                if ($cmp === 0) $cmp = $a->get('id') <=> $b->get('id');
                return $this->sortdir === 'DESC' ? -$cmp : $cmp;
            });
        }
        return $this->limit > 0 ? array_slice($kept, $this->offset, $this->limit) : array_slice($kept, $this->offset);
    }

    private static function evalConds($row, array $conds): bool {
        foreach ($conds as $key => $value) {
            $field = $key;
            $op = '=';
            if (str_contains($key, ':')) [$field, $op] = explode(':', $key, 2);
            $actual = $row->get($field);
            $ok = match ($op) {
                'IN' => is_array($value) && in_array($actual, $value),
                default => $actual == $value,
            };
            if (!$ok) return false;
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
    public function newQuery($class, $criteria = null, $cacheFlag = true) { return new FakeQuery(); }
    public function getCount($className, $criteria = null) {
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

/** The key document for BOB, queued once per fresh environment. */
function bobDoc(): array {
    global $bobKeys;
    return remoteActorDoc($bobKeys, BOB, BOB . '/inbox');
}

function jsonResponse(array $doc): Response {
    return new Response(200, ['Content-Type' => 'application/activity+json'], json_encode($doc));
}

/** A signed ServerRequest as a remote server would deliver it to our inbox. */
function signedInboxRequest(string $url, array $activity, string $keyId, string $privatePem, ?string $alias = 'alice'): ServerRequest {
    $request = new ServerRequest('POST', $url, ['Content-Type' => 'application/activity+json'], json_encode($activity));
    $request = $request->withParsedBody($activity);
    if ($alias !== null) $request = $request->withAttribute('alias', $alias);
    return (new MessageSigner())->sign($request, $keyId, $privatePem);
}

function getInboxRequest(string $url, ?string $alias = 'alice', int $page = 0): ServerRequest {
    $request = new ServerRequest('GET', $url . ($page > 0 ? '?page=' . $page : ''));
    if ($alias !== null) $request = $request->withAttribute('alias', $alias);
    return $request->withQueryParams($page > 0 ? ['page' => $page] : []);
}

function makeActor(FakeModx $modx, array $keys, string $username, int $id): FakeActor {
    $actor = new FakeActor(['id' => $id, 'username' => $username, 'privatekey' => $keys['private'], 'publickey' => $keys['public'], 'manuallyApprovesFollowers' => 0]);
    $actor->modx = $modx;
    return $actor;
}

function addFollowerRow(FakeModx $modx, int $actorId, string $user): FakeFollower {
    $row = new FakeFollower(['id' => 900 + count($modx->followers), 'actor' => $actorId, 'user' => $user, 'approved' => 1, 'createdon' => 100]);
    $row->modx = $modx;
    $modx->followers[] = $row;
    return $row;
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

function addResourceRow(FakeModx $modx, int $id): FakeResource {
    $row = new FakeResource(['id' => $id, 'pagetitle' => 'P' . $id, 'published' => 1, 'deleted' => 0]);
    $modx->resources[$id] = $row;
    return $row;
}

function bodyOf($response): array {
    return json_decode((string)$response->getBody(), true);
}

/** Fresh environment: alice (1) + dave (2) with activities 7/8 on resources 42/43. */
function makeEnv(array $responses, array &$recorded): array {
    global $aliceKeys, $bobKeys;
    $modx = new FakeModx();
    $modx->config = ['site_url' => 'https://social.mysite.tld/'];
    $modx->fakeCache = new FakeCacheManager();
    $modx->cacheManager = $modx->fakeCache;
    $modx->actors[] = makeActor($modx, $aliceKeys, 'alice', 1);
    $modx->actors[] = makeActor($modx, $bobKeys, 'dave', 2);
    addActivityRow($modx, ['id' => 7, 'action' => 'Create', 'type' => 'Note', 'resource' => 42, 'actor' => 1]);
    addActivityRow($modx, ['id' => 8, 'action' => 'Create', 'type' => 'Note', 'resource' => 43, 'actor' => 2]);
    addResourceRow($modx, 42);
    addResourceRow($modx, 43);
    $inbox = new Inbox(
        $modx,
        new FakeFactory(),
        new Configuration(['base_path_manage' => '/activitypub']),
        makeClient($responses, $recorded),
        new HttpFactory(),
    );
    return [$modx, $inbox];
}

$likeActivity = [
    '@context' => 'https://www.w3.org/ns/activitystreams',
    'id' => BOB . '#likes/1',
    'type' => 'Like',
    'actor' => BOB,
    'object' => POST7,
];

// =====================================================================
echo "--- 1. signature enforcement matrix ---\n";
$recorded = [];

// 1.1 no Signature header at all -> 401, no side effects, no HTTP
[$modx, $inbox] = makeEnv([], $recorded);
$unsigned = new ServerRequest('POST', INBOX_URL, ['Content-Type' => 'application/activity+json'], json_encode($likeActivity));
$unsigned = $unsigned->withParsedBody($likeActivity)->withAttribute('alias', 'alice');
$resp = $inbox->post($unsigned);
check('1.1 status 401', $resp->getStatusCode(), 401);
check('1.1 body success false', bodyOf($resp)['success'], false);
check('1.1 no rows', count($modx->inbounds), 0);
check('1.1 no HTTP', $recorded, []);

// 1.2 signature fails verification (trudy signs with bob's keyId) -> 401
$recorded = [];
[$modx, $inbox] = makeEnv([jsonResponse(remoteActorDoc($bobKeys, BOB, BOB . '/inbox'))], $recorded);
$badSig = signedInboxRequest(INBOX_URL, $likeActivity, BOB . '#main-key', $trudyKeys['private']);
$resp = $inbox->post($badSig);
check('1.2 status 401', $resp->getStatusCode(), 401);
check('1.2 body success false', bodyOf($resp)['success'], false);
check('1.2 no rows', count($modx->inbounds), 0);
check('1.2 exactly one GET (key fetch)', count($recorded), 1);

// 1.3 spoofed: valid trudy signature but activity claims bob -> 403
$recorded = [];
[$modx, $inbox] = makeEnv([jsonResponse(remoteActorDoc($trudyKeys, 'https://trudy.example/trudy', 'https://trudy.example/trudy/inbox'))], $recorded);
$spoofed = signedInboxRequest(INBOX_URL, $likeActivity, 'https://trudy.example/trudy#main-key', $trudyKeys['private']);
$resp = $inbox->post($spoofed);
check('1.3 status 403', $resp->getStatusCode(), 403);
check('1.3 body success false', bodyOf($resp)['success'], false);
check('1.3 no rows', count($modx->inbounds), 0);
check('1.3 spoof WARN logged', count(array_filter($modx->logs, fn($l) => $l[0] === modX::LOG_LEVEL_WARN && str_contains($l[1], 'rejecting'))), 1);

// 1.4 valid signed Like -> 202 and a stored row
$recorded = [];
[$modx, $inbox] = makeEnv([jsonResponse(remoteActorDoc($bobKeys, BOB, BOB . '/inbox'))], $recorded);
$resp = $inbox->post(signedInboxRequest(INBOX_URL, $likeActivity, BOB . '#main-key', $bobKeys['private']));
check('1.4 status 202', $resp->getStatusCode(), 202);
check('1.4 body success true', bodyOf($resp)['success'], true);
check('1.4 one row', count($modx->inbounds), 1);
$row = $modx->inbounds[0];
check('1.4 row actor', $row->get('actor'), BOB);
check('1.4 row type', $row->get('type'), 'Like');
check('1.4 row remoteid', $row->get('remoteid'), BOB . '#likes/1');
check('1.4 row target', $row->get('target'), POST7);
check('1.4 row resource resolved', $row->get('resource'), 42);
check('1.4 payload is raw JSON', $row->get('payload'), json_encode($likeActivity));
check('1.4 createdon set', (int)$row->get('createdon') > 0, true);

echo "--- 2. Create storage with local-target resolution ---\n";
$recorded = [];

$replyActivity = [
    '@context' => 'https://www.w3.org/ns/activitystreams',
    'id' => CREATE_URI,
    'type' => 'Create',
    'actor' => BOB,
    'object' => ['id' => REPLY_URI, 'type' => 'Note', 'inReplyTo' => POST7, 'content' => 'nice post'],
];
[$modx, $inbox] = makeEnv([jsonResponse(remoteActorDoc($bobKeys, BOB, BOB . '/inbox'))], $recorded);
$resp = $inbox->post(signedInboxRequest(INBOX_URL, $replyActivity, BOB . '#main-key', $bobKeys['private']));
check('2.1 status 202', $resp->getStatusCode(), 202);
check('2.1 one row', count($modx->inbounds), 1);
$row = $modx->inbounds[0];
check('2.1 row actor', $row->get('actor'), BOB);
check('2.1 row type', $row->get('type'), 'Create');
check('2.1 row remoteid', $row->get('remoteid'), CREATE_URI);
check('2.1 row target is the reply object id', $row->get('target'), REPLY_URI);
check('2.1 row resource resolved via inReplyTo', $row->get('resource'), 42);
check('2.1 payload raw', $row->get('payload'), json_encode($replyActivity));

// 2.2 redelivery of the same activity: skipped silently, still one row
$resp2 = $inbox->post(signedInboxRequest(INBOX_URL, $replyActivity, BOB . '#main-key', $bobKeys['private']));
check('2.2 redelivery 202', $resp2->getStatusCode(), 202);
check('2.2 still one row', count($modx->inbounds), 1);
check('2.2 row not re-saved', $modx->inbounds[0]->saved, 1);

// 2.3 Create whose object is a plain remote URI (no inReplyTo): no local resource
$recorded = [];
$plainCreate = [
    '@context' => 'https://www.w3.org/ns/activitystreams',
    'id' => BOB . '/statuses/102/activity',
    'type' => 'Create',
    'actor' => BOB,
    'object' => BOB . '/statuses/102',
];
[$modx, $inbox] = makeEnv([jsonResponse(bobDoc())], $recorded);
$inbox->post(signedInboxRequest(INBOX_URL, $plainCreate, BOB . '#main-key', $bobKeys['private']));
check('2.3 row stored', count($modx->inbounds), 1);
check('2.3 target is object URI', $modx->inbounds[0]->get('target'), BOB . '/statuses/102');
check('2.3 resource null', $modx->inbounds[0]->get('resource'), null);

// 2.4 Create with an id-less embedded object: target falls back to inReplyTo
$recorded = [];
$idlessCreate = [
    '@context' => 'https://www.w3.org/ns/activitystreams',
    'type' => 'Create',
    'actor' => BOB,
    'object' => ['type' => 'Note', 'inReplyTo' => POST7, 'content' => 'anon reply'],
];
[$modx, $inbox] = makeEnv([jsonResponse(bobDoc())], $recorded);
$inbox->post(signedInboxRequest(INBOX_URL, $idlessCreate, BOB . '#main-key', $bobKeys['private']));
check('2.4 row stored', count($modx->inbounds), 1);
check('2.4 target is inReplyTo', $modx->inbounds[0]->get('target'), POST7);
check('2.4 resource resolved', $modx->inbounds[0]->get('resource'), 42);
check('2.4 remoteid null', $modx->inbounds[0]->get('remoteid'), null);

// 2.5 no remoteid and no object id: redelivery deduped by actor+type+target
$resp2 = $inbox->post(signedInboxRequest(INBOX_URL, $idlessCreate, BOB . '#main-key', $bobKeys['private']));
check('2.5 redelivery deduped', count($modx->inbounds), 1);

echo "--- 3. Like/Announce idempotency ---\n";
$recorded = [];

// 3.1 Like redelivered with a different remoteid, same actor+type+target: skipped
[$modx, $inbox] = makeEnv([jsonResponse(remoteActorDoc($bobKeys, BOB, BOB . '/inbox'))], $recorded);
$inbox->post(signedInboxRequest(INBOX_URL, $likeActivity, BOB . '#main-key', $bobKeys['private']));
$likeAgain = $likeActivity;
$likeAgain['id'] = BOB . '#likes/2';
$inbox->post(signedInboxRequest(INBOX_URL, $likeAgain, BOB . '#main-key', $bobKeys['private']));
check('3.1 one row after different remoteid', count($modx->inbounds), 1);

// 3.2 Like with no remoteid at all: deduped on actor+type+target
$recorded = [];
$likeNoId = ['@context' => 'https://www.w3.org/ns/activitystreams', 'type' => 'Like', 'actor' => BOB, 'object' => POST7];
[$modx, $inbox] = makeEnv([jsonResponse(bobDoc())], $recorded);
$inbox->post(signedInboxRequest(INBOX_URL, $likeNoId, BOB . '#main-key', $bobKeys['private']));
$inbox->post(signedInboxRequest(INBOX_URL, $likeNoId, BOB . '#main-key', $bobKeys['private']));
check('3.2 one row, remoteid null', count($modx->inbounds), 1);
check('3.2 remoteid null', $modx->inbounds[0]->get('remoteid'), null);

// 3.3 Announce stored with resolved target; a Like and an Announce on the same post coexist
$recorded = [];
$announce = [
    '@context' => 'https://www.w3.org/ns/activitystreams',
    'id' => CAROL . '#boosts/9',
    'type' => 'Announce',
    'actor' => CAROL,
    'object' => POST7,
];
[$modx, $inbox] = makeEnv([jsonResponse(bobDoc()), jsonResponse(remoteActorDoc($carolKeys, CAROL, CAROL . '/inbox'))], $recorded);
$inbox->post(signedInboxRequest(INBOX_URL, $likeActivity, BOB . '#main-key', $bobKeys['private']));
$resp = $inbox->post(signedInboxRequest(INBOX_URL, $announce, CAROL . '#main-key', $carolKeys['private']));
check('3.3 announce 202', $resp->getStatusCode(), 202);
check('3.3 two rows', count($modx->inbounds), 2);
$announceRow = $modx->inbounds[1];
check('3.3 announce type', $announceRow->get('type'), 'Announce');
check('3.3 announce target', $announceRow->get('target'), POST7);
check('3.3 announce actor', $announceRow->get('actor'), CAROL);

echo "--- 4. Undo Like/Announce ---\n";
$recorded = [];

// 4.1 undo with embedded Like (has id): exactly one row removed
[$modx, $inbox] = makeEnv([jsonResponse(remoteActorDoc($bobKeys, BOB, BOB . '/inbox'))], $recorded);
$inbox->post(signedInboxRequest(INBOX_URL, $likeActivity, BOB . '#main-key', $bobKeys['private']));
$row = $modx->inbounds[0];
$undoLike = ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => BOB . '#undo/1', 'type' => 'Undo', 'actor' => BOB,
    'object' => ['id' => BOB . '#likes/1', 'type' => 'Like', 'actor' => BOB, 'object' => POST7]];
$resp = $inbox->post(signedInboxRequest(INBOX_URL, $undoLike, BOB . '#main-key', $bobKeys['private']));
check('4.1 undo 202', $resp->getStatusCode(), 202);
check('4.1 row removed', count($modx->inbounds), 0);
check('4.1 remove() called once', $row->removed, true);

// 4.2 undo with the Like activity URI as a plain string object: matched by remoteid
$recorded = [];
[$modx, $inbox] = makeEnv([jsonResponse(bobDoc())], $recorded);
$inbox->post(signedInboxRequest(INBOX_URL, $likeActivity, BOB . '#main-key', $bobKeys['private']));
$undoByUri = ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => BOB . '#undo/2', 'type' => 'Undo', 'actor' => BOB, 'object' => BOB . '#likes/1'];
$resp = $inbox->post(signedInboxRequest(INBOX_URL, $undoByUri, BOB . '#main-key', $bobKeys['private']));
check('4.2 undo 202', $resp->getStatusCode(), 202);
check('4.2 row removed', count($modx->inbounds), 0);

// 4.3 undo with the liked post URI as a plain string object: matched by target
$recorded = [];
[$modx, $inbox] = makeEnv([jsonResponse(bobDoc())], $recorded);
$inbox->post(signedInboxRequest(INBOX_URL, $likeActivity, BOB . '#main-key', $bobKeys['private']));
$undoByTarget = ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => BOB . '#undo/3', 'type' => 'Undo', 'actor' => BOB, 'object' => POST7];
$resp = $inbox->post(signedInboxRequest(INBOX_URL, $undoByTarget, BOB . '#main-key', $bobKeys['private']));
check('4.3 undo 202', $resp->getStatusCode(), 202);
check('4.3 row removed', count($modx->inbounds), 0);

// 4.4 undo of a Like with no matching row: 200 success false + pinned WARN
$recorded = [];
[$modx, $inbox] = makeEnv([jsonResponse(bobDoc())], $recorded);
addFollowerRow($modx, 1, BOB);
$resp = $inbox->post(signedInboxRequest(INBOX_URL, $undoLike, BOB . '#main-key', $bobKeys['private']));
check('4.4 status 200', $resp->getStatusCode(), 200);
check('4.4 success false', bodyOf($resp)['success'], false);
check('4.4 follower row kept', count($modx->followers), 1);
check('4.4 unhandled WARN', count(array_filter($modx->logs, fn($l) => $l[0] === modX::LOG_LEVEL_WARN && str_contains($l[1], 'unhandled undo type Like'))), 1);

// 4.5 undo of an embedded Announce without id: matched by target
$recorded = [];
$announceActivity = ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => CAROL . '#boosts/9', 'type' => 'Announce', 'actor' => CAROL, 'object' => POST7];
[$modx, $inbox] = makeEnv([jsonResponse(remoteActorDoc($carolKeys, CAROL, CAROL . '/inbox'))], $recorded);
$inbox->post(signedInboxRequest(INBOX_URL, $announceActivity, CAROL . '#main-key', $carolKeys['private']));
$undoAnnounce = ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => CAROL . '#undo/1', 'type' => 'Undo', 'actor' => CAROL,
    'object' => ['type' => 'Announce', 'actor' => CAROL, 'object' => POST7]];
$resp = $inbox->post(signedInboxRequest(INBOX_URL, $undoAnnounce, CAROL . '#main-key', $carolKeys['private']));
check('4.5 undo 202', $resp->getStatusCode(), 202);
check('4.5 row removed', count($modx->inbounds), 0);

// 4.6 undo of a Follow still removes the follower (regression)
$recorded = [];
[$modx, $inbox] = makeEnv([jsonResponse(bobDoc())], $recorded);
addFollowerRow($modx, 1, BOB);
$undoFollow = ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => BOB . '#undo/9', 'type' => 'Undo', 'actor' => BOB,
    'object' => ['type' => 'Follow', 'actor' => BOB, 'object' => OWNER]];
$resp = $inbox->post(signedInboxRequest(INBOX_URL, $undoFollow, BOB . '#main-key', $bobKeys['private']));
check('4.6 undo follow 202', $resp->getStatusCode(), 202);
check('4.6 follower removed', count($modx->followers), 0);

echo "--- 5. Delete ---\n";
$recorded = [];

// 5.1 Delete of an actor URI removes that actor's follower + inbound rows only
[$modx, $inbox] = makeEnv([jsonResponse(bobDoc())], $recorded);
addFollowerRow($modx, 1, BOB);   // bob follows alice
addFollowerRow($modx, 2, BOB);   // bob follows dave
addFollowerRow($modx, 1, CAROL); // carol follows alice
addInboundRow($modx, ['actor' => BOB, 'type' => 'Like', 'target' => POST7, 'payload' => '{}', 'id' => 501]);
addInboundRow($modx, ['actor' => CAROL, 'type' => 'Like', 'target' => POST7, 'payload' => '{}', 'id' => 502]);
$deleteBob = ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => BOB . '#delete', 'type' => 'Delete', 'actor' => BOB, 'object' => BOB];
$resp = $inbox->post(signedInboxRequest(INBOX_URL, $deleteBob, BOB . '#main-key', $bobKeys['private']));
check('5.1 delete 202', $resp->getStatusCode(), 202);
check('5.1 bob follower rows gone', count(array_filter($modx->followers, fn($f) => $f->get('user') === BOB)), 0);
check('5.1 carol follower row kept', count(array_filter($modx->followers, fn($f) => $f->get('user') === CAROL)), 1);
check('5.1 bob inbound rows gone', count(array_filter($modx->inbounds, fn($r) => $r->get('actor') === BOB)), 0);
check('5.1 carol inbound row kept', count(array_filter($modx->inbounds, fn($r) => $r->get('actor') === CAROL)), 1);

// 5.2 one actor cannot delete another's account
$recorded = [];
[$modx, $inbox] = makeEnv([jsonResponse(bobDoc())], $recorded);
addFollowerRow($modx, 1, CAROL);
addInboundRow($modx, ['actor' => CAROL, 'type' => 'Like', 'target' => POST7, 'payload' => '{}', 'id' => 503]);
$deleteCarolAsBob = ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => BOB . '#delete2', 'type' => 'Delete', 'actor' => BOB, 'object' => CAROL];
$resp = $inbox->post(signedInboxRequest(INBOX_URL, $deleteCarolAsBob, BOB . '#main-key', $bobKeys['private']));
check('5.2 status 200', $resp->getStatusCode(), 200);
check('5.2 success false', bodyOf($resp)['success'], false);
check('5.2 carol rows kept', [count($modx->followers), count($modx->inbounds)], [1, 1]);
check('5.2 WARN logged', count(array_filter($modx->logs, fn($l) => $l[0] === modX::LOG_LEVEL_WARN && str_contains($l[1], 'cannot delete'))), 1);

// 5.3 Delete of a remote post URI removes the retracted replies of that actor
$recorded = [];
[$modx, $inbox] = makeEnv([jsonResponse(bobDoc())], $recorded);
$bobReply = addInboundRow($modx, ['actor' => BOB, 'type' => 'Create', 'remoteid' => CREATE_URI, 'target' => REPLY_URI, 'resource' => 42, 'payload' => '{}', 'id' => 510]);
$carolReply = addInboundRow($modx, ['actor' => CAROL, 'type' => 'Create', 'remoteid' => CAROL . '/statuses/202/activity', 'target' => CAROL . '/statuses/202', 'resource' => 42, 'payload' => '{}', 'id' => 511]);
$deleteReply = ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => BOB . '#delete3', 'type' => 'Delete', 'actor' => BOB, 'object' => REPLY_URI];
$resp = $inbox->post(signedInboxRequest(INBOX_URL, $deleteReply, BOB . '#main-key', $bobKeys['private']));
check('5.3 delete 202', $resp->getStatusCode(), 202);
check('5.3 bob reply removed', count(array_filter($modx->inbounds, fn($r) => $r === $bobReply)), 0);
check('5.3 carol reply kept', count(array_filter($modx->inbounds, fn($r) => $r === $carolReply)), 1);

// 5.4 Delete matched by the Create activity id (remoteid) removes the row
$recorded = [];
[$modx, $inbox] = makeEnv([jsonResponse(bobDoc())], $recorded);
$bobReply2 = addInboundRow($modx, ['actor' => BOB, 'type' => 'Create', 'remoteid' => CREATE_URI, 'target' => REPLY_URI, 'resource' => 42, 'payload' => '{}', 'id' => 512]);
$deleteByActivityId = ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => BOB . '#delete4', 'type' => 'Delete', 'actor' => BOB, 'object' => CREATE_URI];
$resp = $inbox->post(signedInboxRequest(INBOX_URL, $deleteByActivityId, BOB . '#main-key', $bobKeys['private']));
check('5.4 delete 202', $resp->getStatusCode(), 202);
check('5.4 row removed via remoteid', count(array_filter($modx->inbounds, fn($r) => $r === $bobReply2)), 0);

// 5.5 Mastodon-style /users/{name} actor URI detected by pattern
$recorded = [];
[$modx, $inbox] = makeEnv([jsonResponse(remoteActorDoc($ginaKeys, GINA, GINA . '/inbox'))], $recorded);
addFollowerRow($modx, 1, GINA);
addInboundRow($modx, ['actor' => GINA, 'type' => 'Like', 'target' => POST7, 'payload' => '{}', 'id' => 513]);
$deleteGina = ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => GINA . '#delete', 'type' => 'Delete', 'actor' => GINA, 'object' => GINA];
$resp = $inbox->post(signedInboxRequest(INBOX_URL, $deleteGina, GINA . '#main-key', $ginaKeys['private']));
check('5.5 delete 202', $resp->getStatusCode(), 202);
check('5.5 gina follower gone', count(array_filter($modx->followers, fn($f) => $f->get('user') === GINA)), 0);
check('5.5 gina inbound gone', count(array_filter($modx->inbounds, fn($r) => $r->get('actor') === GINA)), 0);

echo "--- 6. ignored activity types ---\n";
$recorded = [];

[$modx, $inbox] = makeEnv([jsonResponse(bobDoc())], $recorded);
$accept = ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => BOB . '#accept', 'type' => 'Accept', 'actor' => BOB, 'object' => ['type' => 'Follow', 'actor' => OWNER, 'object' => BOB]];
$resp = $inbox->post(signedInboxRequest(INBOX_URL, $accept, BOB . '#main-key', $bobKeys['private']));
check('6.1 accept status 200', $resp->getStatusCode(), 200);
check('6.1 accept success false', bodyOf($resp)['success'], false);
check('6.1 no rows', count($modx->inbounds), 0);
check('6.1 INFO logged', count(array_filter($modx->logs, fn($l) => $l[0] === modX::LOG_LEVEL_INFO && str_contains($l[1], 'unhandled activity type Accept'))), 1);

$update = ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => BOB . '/statuses/101/activity', 'type' => 'Update', 'actor' => BOB, 'object' => REPLY_URI];
$resp = $inbox->post(signedInboxRequest(INBOX_URL, $update, BOB . '#main-key', $bobKeys['private']));
check('6.2 update status 200', $resp->getStatusCode(), 200);
check('6.2 update success false', bodyOf($resp)['success'], false);
check('6.2 no rows', count($modx->inbounds), 0);

echo "--- 7. GET inbox collections ---\n";
$recorded = [];

// personal inbox: likes/replies on the actor's posts + activities addressed to the actor
[$modx, $inbox] = makeEnv([], $recorded);
$r1 = addInboundRow($modx, ['actor' => BOB, 'type' => 'Like', 'remoteid' => BOB . '#likes/1', 'target' => POST7, 'resource' => 42, 'payload' => json_encode($likeActivity), 'createdon' => 100]);
$r2 = addInboundRow($modx, ['actor' => CAROL, 'type' => 'Create', 'remoteid' => CAROL . '/statuses/202/activity', 'target' => CAROL . '/statuses/202', 'resource' => 42, 'payload' => json_encode(['id' => CAROL . '/statuses/202/activity', 'type' => 'Create', 'actor' => CAROL, 'object' => ['id' => CAROL . '/statuses/202']]), 'createdon' => 200]);
$r3 = addInboundRow($modx, ['actor' => ERIN, 'type' => 'Like', 'remoteid' => ERIN . '#likes/1', 'target' => OWNER, 'resource' => null, 'payload' => json_encode(['id' => ERIN . '#likes/1', 'type' => 'Like', 'actor' => ERIN, 'object' => OWNER]), 'createdon' => 300]);
$r4 = addInboundRow($modx, ['actor' => BOB, 'type' => 'Like', 'remoteid' => BOB . '#likes/9', 'target' => POST8, 'resource' => 43, 'payload' => '{}', 'createdon' => 400]);

$resp = $inbox->get(getInboxRequest(INBOX_URL));
$head = bodyOf($resp);
check('7.1 head type', $head['type'], 'OrderedCollection');
check('7.1 personal total', $head['totalItems'], 3);
check('7.1 head id', $head['id'], OWNER . '/inbox');
check('7.1 first link', $head['first'], OWNER . '/inbox?page=1');
check('7.1 no items in head', isset($head['orderedItems']), false);

$resp = $inbox->get(getInboxRequest(INBOX_URL, 'alice', 1));
$page = bodyOf($resp);
check('7.2 page type', $page['type'], 'OrderedCollectionPage');
check('7.2 page id includes page', $page['id'], OWNER . '/inbox?page=1');
check('7.2 partOf', $page['partOf'], OWNER . '/inbox');
check('7.2 item order createdon DESC', array_column($page['orderedItems'], 'id'), [ERIN . '#likes/1', CAROL . '/statuses/202/activity', BOB . '#likes/1']);
check('7.2 compact item shape', $page['orderedItems'][2], ['id' => BOB . '#likes/1', 'type' => 'Like', 'actor' => BOB, 'object' => POST7]);
check('7.2 no next (3 < 10)', isset($page['next']), false);

// 7.3 the other actor's personal inbox only shows their rows
$resp = $inbox->get(getInboxRequest('https://social.mysite.tld/activitypub/users/dave/inbox', 'dave'));
check('7.3 dave total', bodyOf($resp)['totalItems'], 1);

// 7.4/7.5 shared inbox shows everything
$resp = $inbox->get(getInboxRequest('https://social.mysite.tld/activitypub/inbox', null));
$sharedHead = bodyOf($resp);
check('7.4 shared total', $sharedHead['totalItems'], 4);
check('7.4 shared id', $sharedHead['id'], 'https://social.mysite.tld/activitypub/inbox');
$resp = $inbox->get(getInboxRequest('https://social.mysite.tld/activitypub/inbox', null, 1));
$sharedPage = bodyOf($resp);
check('7.5 shared order', array_column($sharedPage['orderedItems'], 'id'), [BOB . '#likes/9', ERIN . '#likes/1', CAROL . '/statuses/202/activity', BOB . '#likes/1']);

// 7.6 paging: seed up to 12 rows, walk pages
$recorded = [];
[$modx, $inbox] = makeEnv([], $recorded);
for ($i = 1; $i <= 12; $i++) {
    addInboundRow($modx, ['actor' => BOB, 'type' => 'Like', 'remoteid' => BOB . '#likes/' . $i, 'target' => POST7, 'resource' => 42, 'payload' => '{}', 'createdon' => $i]);
}
$resp = $inbox->get(getInboxRequest(INBOX_URL, 'alice', 1));
$page1 = bodyOf($resp);
check('7.6 page1 total', $page1['totalItems'], 12);
check('7.6 page1 item count', count($page1['orderedItems']), 10);
check('7.6 page1 next link', $page1['next'], OWNER . '/inbox?page=2');
check('7.6 page1 no prev', isset($page1['prev']), false);
$resp = $inbox->get(getInboxRequest(INBOX_URL, 'alice', 2));
$page2 = bodyOf($resp);
check('7.6 page2 item count', count($page2['orderedItems']), 2);
check('7.6 page2 prev link', $page2['prev'], OWNER . '/inbox?page=1');
check('7.6 page2 no next', isset($page2['next']), false);
check('7.6 page2 newest first', $page2['orderedItems'][0]['id'], BOB . '#likes/2');

// 7.7 unknown actor -> 404
$recorded = [];
[$modx, $inbox] = makeEnv([], $recorded);
try {
    $inbox->get(getInboxRequest('https://social.mysite.tld/activitypub/users/ghost/inbox', 'ghost'));
    check('7.7 notFound thrown', false, true);
} catch (RestfulException $e) {
    check('7.7 notFound thrown', $e->getStatusCode(), 404);
}

// 7.8 undecodable payload falls back to the row columns and warns
$recorded = [];
[$modx, $inbox] = makeEnv([], $recorded);
addInboundRow($modx, ['actor' => BOB, 'type' => 'Like', 'remoteid' => BOB . '#likes/7', 'target' => POST7, 'resource' => 42, 'payload' => 'not-json{', 'createdon' => 100]);
$resp = $inbox->get(getInboxRequest(INBOX_URL, 'alice', 1));
$item = bodyOf($resp)['orderedItems'][0];
check('7.8 fallback item', $item, ['id' => BOB . '#likes/7', 'type' => 'Like', 'actor' => BOB, 'object' => POST7]);
check('7.8 payload WARN', count(array_filter($modx->logs, fn($l) => $l[0] === modX::LOG_LEVEL_WARN && str_contains($l[1], 'does not decode'))), 1);

echo "--- 8. caching ---\n";
$recorded = [];

// 8.1 key cache: second verification succeeds without any HTTP
[$modx, $inbox] = makeEnv([jsonResponse(remoteActorDoc($bobKeys, BOB, BOB . '/inbox'))], $recorded);
$resp = $inbox->post(signedInboxRequest(INBOX_URL, $likeActivity, BOB . '#main-key', $bobKeys['private']));
check('8.1 first post 202', $resp->getStatusCode(), 202);
$firstHttp = count($recorded);
// fresh transport that would fail if the key were fetched again
$recorded2 = [];
$failingClient = makeClient([new Response(500)], $recorded2);
$inbox2 = new Inbox($modx, new FakeFactory(), new Configuration(['base_path_manage' => '/activitypub']), $failingClient, new HttpFactory());
$like2 = $likeActivity;
$like2['id'] = BOB . '#likes/55';
$like2['object'] = POST8; // different target so the dedupe does not swallow it
$resp = $inbox2->post(signedInboxRequest(INBOX_URL, $like2, BOB . '#main-key', $bobKeys['private']));
check('8.1 cached-key post 202', $resp->getStatusCode(), 202);
check('8.1 second row stored', count($modx->inbounds), 2);
check('8.1 zero HTTP on second post', count($recorded2), 0);
check('8.1 key cache written once', $modx->fakeCache->sets, 1);

// 8.2 actor cache: second fetchActor is served with zero HTTP
$recorded = [];
$modx = new FakeModx();
$modx->config = ['site_url' => 'https://social.mysite.tld/'];
$modx->cacheManager = new FakeCacheManager();
$delivery = new Delivery($modx, makeClient([jsonResponse(remoteActorDoc($bobKeys, BOB, BOB . '/inbox'))], $recorded));
$first = $delivery->fetchActor(BOB);
$second = $delivery->fetchActor(BOB);
check('8.2 both fetches equal', $second, $first);
check('8.2 exactly one HTTP', count($recorded), 1);
check('8.2 actor doc cached', $modx->cacheManager->store['actors/' . md5(BOB)]['id'], BOB);

// 8.3 cache write failures never break the inbox
$recorded = [];
[$modx, $inbox] = makeEnv([jsonResponse(bobDoc())], $recorded);
$modx->cacheManager->explode = true;
$resp = $inbox->post(signedInboxRequest(INBOX_URL, $likeActivity, BOB . '#main-key', $bobKeys['private']));
check('8.3 post still 202', $resp->getStatusCode(), 202);
check('8.3 row still stored', count($modx->inbounds), 1);

echo "--- 9. TargetResolver ---\n";

$modx = new FakeModx();
$modx->config = ['site_url' => 'https://social.mysite.tld/'];
$modx->actors[] = makeActor($modx, $aliceKeys, 'alice', 1);
addActivityRow($modx, ['id' => 7, 'action' => 'Create', 'type' => 'Note', 'resource' => 42, 'actor' => 1]);
addResourceRow($modx, 42);
$resolver = new TargetResolver($modx, '/activitypub');
$ownerUri = 'https://social.mysite.tld/activitypub/users/alice';
check('9.1 ownerUri', $resolver->ownerUri($modx->actors[0]), $ownerUri);

$resolved = $resolver->resolve(POST7);
check('9.2 post URI resolves', $resolved === null ? null : [$resolved['activity']->get('id'), $resolved['resource']?->get('id')], [7, 42]);
$resolved = $resolver->resolve(POST7 . '/activity');
check('9.3 activity URI resolves', $resolved === null ? null : $resolved['activity']->get('id'), 7);
check('9.4 remote URI null', $resolver->resolve(REPLY_URI), null);
check('9.5 other site null', $resolver->resolve('https://other.example/activitypub/users/alice/posts/7'), null);
check('9.6 unknown username null', $resolver->resolve('https://social.mysite.tld/activitypub/users/ghost/posts/7'), null);
check('9.7 unknown post null', $resolver->resolve('https://social.mysite.tld/activitypub/users/alice/posts/999'), null);
check('9.8 wrong actor null', $resolver->resolve('https://social.mysite.tld/activitypub/users/dave/posts/7'), null);
check('9.9 owner URI is not a post', $resolver->resolve($ownerUri), null);

echo $fail === 0 ? "\nALL CHECKS PASSED\n" : "\n{$fail} CHECK(S) FAILED\n";
exit($fail === 0 ? 0 : 1);

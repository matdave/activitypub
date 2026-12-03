<?php
// Outbound Like/Announce harness: Service::sendLike/sendAnnounce/sendUndo,
// the ap_outbound store, Utils/RemoteObject and the /users/{alias}/liked
// collection. Pattern follows ap_phase3b_test.php (FakeModx + FakePdo +
// MockHandler with request recording, real RSA keys, Service seams).
require __DIR__ . '/../vendor/autoload.php';

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use MatDave\ActivityPub\Api\Configuration;
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Liked;
use MatDave\ActivityPub\Model\Activity;
use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Model\Follower;
use MatDave\ActivityPub\Model\Outbound;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Utils\ActivityBuilder;
use MatDave\ActivityPub\Utils\Delivery;
use MatDave\ActivityPub\Utils\RemoteObject;
use MatDave\ActivityPub\Utils\Signatures\MessageSigner;
use MatDave\ActivityPub\Utils\Signatures\MessageVerifier;
use MODX\Revolution\modUser;
use MODX\Revolution\modX;
use phpseclib3\Crypt\RSA;

const OWNER = 'https://social.mysite.tld/activitypub/users/alice';
const BOB = 'https://remote.example/users/bob';
const BOB_INBOX = 'https://remote.example/inbox';
const POST1 = 'https://remote.example/users/bob/posts/101';
const POST1_ALIAS = 'https://remote.example/users/bob/posts/101/activity';
const LIKED_URL = 'https://social.mysite.tld/activitypub/users/alice/liked';

// ---------- keys (real phpseclib, generated once) ----------

function makeKey(): array {
    $key = RSA::createKey(2048)->withHash('sha256');
    return ['private' => (string)$key, 'public' => (string)$key->getPublicKey()];
}
$aliceKeys = makeKey();
$bobKeys = makeKey();
$fakePem = "-----BEGIN PUBLIC KEY-----\nDUMMY\n-----END PUBLIC KEY-----";

// ---------- fakes ----------

class FakeActor extends \MatDave\ActivityPub\Model\Actor
{
    public array $data = ['fullname' => '', 'privatekey' => '', 'publickey' => '', 'profile' => '', 'icon' => '', 'manuallyApprovesFollowers' => 0];
    public FakeModx $modx;
    public function __construct(array $data = []) { $this->data = $data + $this->data; }
    public function set($k, $v = null, $vType = '') { $this->data[$k] = $v; return $this; }
    public function get($k, $format = null, $formatTemplate = null) { return $this->data[$k] ?? null; }
    public function __get($name) { return $this->data[$name] ?? null; }
}

class FakeFollower extends Follower
{
    public FakeModx $modx;
    public array $data;
    public function __construct(array $data = []) { $this->data = $data; }
    public function set($k, $v = null, $vType = '') { $this->data[$k] = $v; return $this; }
    public function get($k, $format = null, $formatTemplate = null) { return $this->data[$k] ?? null; }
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

class FakeOutbound extends Outbound
{
    public FakeModx $modx;
    public array $data = ['actor' => 0, 'type' => '', 'object' => '', 'remoteactor' => '', 'payload' => '', 'createdon' => 0];
    public bool $removed = false;
    public function __construct(array $data = []) { $this->data = $data + $this->data; }
    public function set($k, $v = null, $vType = '') { $this->data[$k] = $v; return $this; }
    public function get($k, $format = null, $formatTemplate = null) { return $this->data[$k] ?? null; }
    public function __get($name) { return $this->data[$name] ?? null; }
    public function save($cacheFlag = null) {
        if (!isset($this->data['id'])) $this->data['id'] = 400 + count($this->modx->outbounds);
        $this->modx->outbounds[] = $this;
        return true;
    }
    public function remove($ancestors = [], $cacheFlag = true) {
        $this->removed = true;
        $this->modx->outbounds = array_values(array_filter($this->modx->outbounds, fn($r) => $r !== $this));
        return true;
    }
}

class FakeServices
{
    public array $items = [];
    public function get($id) { return $this->items[$id] ?? null; }
    public function has($id) { return isset($this->items[$id]); }
}

class FakeCacheManager
{
    public array $store = [];
    public int $gets = 0;
    public int $sets = 0;
    public function get($key, $options = []) { $this->gets++; return $this->store[$key] ?? null; }
    public function set($key, $value, $lifetime = 0, $options = []) { $this->sets++; $this->store[$key] = $value; return true; }
}

/** The xPDOQuery calls of the liked collection and the senders. */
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

class FakePdo
{
    public function __construct(public array $tables = ['modx_ap_actor', 'modx_ap_activity', 'modx_ap_follower', 'modx_ap_outbound']) {}
    public function query($sql) {
        return preg_match('/FROM `([^`]+)`/', $sql, $m) && in_array($m[1], $this->tables, true)
            ? new \stdClass() : false;
    }
}

class FakeModx extends modX
{
    public array $actors = [];
    public array $activities = [];
    public array $followers = [];
    public array $outbounds = [];
    public array $logs = [];
    public $cacheManager = null;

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
            \MatDave\ActivityPub\Model\Outbound::class => 'ap_outbound',
        ];
        $table = $tables[$className] ?? null;
        return $table === null ? null : '`modx_' . $table . '`';
    }
    public function getOption($key, $options = null, $default = null, $skipEmpty = false) {
        if ($options !== null && array_key_exists($key, $options)) return $options[$key];
        return $this->config[$key] ?? $default;
    }
    public function newQuery($className, $criteria = null, $cacheFlag = true) { return new FakeQuery(); }
    public function getCount($className, $criteria = null) {
        if (is_a((string)$className, Outbound::class, true)) {
            if ($criteria instanceof FakeQuery) {
                return count($criteria->apply($this->outbounds));
            }
            if (is_array($criteria)) {
                return count($this->matchOutbounds($criteria));
            }
            return count($this->outbounds);
        }
        return 0;
    }
    public function getObject($className, $criteria = null, $cacheFlag = true) {
        if (is_a((string)$className, Outbound::class, true) && is_array($criteria)) {
            return $this->matchOutbounds($criteria)[0] ?? null;
        }
        if (is_a((string)$className, Actor::class, true) && is_array($criteria)) {
            foreach ($this->actors as $a) {
                if (isset($criteria['id']) && $a->get('id') == $criteria['id']) return $a;
                if (isset($criteria['username']) && $a->get('username') == $criteria['username']) return $a;
                if (isset($criteria['user']) && $a->get('user') == $criteria['user']) return $a;
            }
            return null;
        }
        return null;
    }
    public function getIterator($className, $criteria = null, $cacheFlag = true) {
        if (is_a((string)$className, Outbound::class, true)) {
            $rows = $criteria instanceof FakeQuery ? $criteria->apply($this->outbounds) : $this->outbounds;
            return new ArrayIterator($rows);
        }
        if (is_a((string)$className, Follower::class, true)) {
            $matches = [];
            foreach ($this->followers as $f) {
                if (isset($criteria['actor']) && $f->get('actor') != $criteria['actor']) continue;
                if (array_key_exists('approved', (array)$criteria) && $f->get('approved') != $criteria['approved']) continue;
                $matches[] = $f;
            }
            return new ArrayIterator($matches);
        }
        return new ArrayIterator([]);
    }
    public function newObject($className, $fields = []) {
        if (is_a((string)$className, Outbound::class, true)) {
            $row = new FakeOutbound();
            $row->modx = $this;
            return $row;
        }
        if (is_a((string)$className, Activity::class, true)) {
            $row = new FakeActivity();
            $row->modx = $this;
            return $row;
        }
        if (is_a((string)$className, Follower::class, true)) {
            $row = new FakeFollower();
            $row->modx = $this;
            return $row;
        }
        $row = new FakeActor();
        $row->modx = $this;
        return $row;
    }

    /** array-criteria match over the stored outbound rows */
    private function matchOutbounds(array $criteria): array {
        return array_values(array_filter($this->outbounds, function ($row) use ($criteria) {
            foreach ($criteria as $key => $value) {
                if ($row->get($key) != $value) return false;
            }
            return true;
        }));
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

function makeService(FakeModx $modx): Service {
    $svc = (new ReflectionClass(Service::class))->newInstanceWithoutConstructor();
    $svc->modx = $modx;
    return $svc;
}

/** Mock client: queue of responses/throwables + every request recorded in order. */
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

function remoteActorDoc(array $keys, string $uri, string $inbox, ?string $sharedInbox = null): array {
    $doc = [
        '@context' => 'https://www.w3.org/ns/activitystreams',
        'id' => $uri,
        'type' => 'Person',
        'inbox' => $inbox,
        'publicKey' => ['id' => $uri . '#main-key', 'owner' => $uri, 'publicKeyPem' => $keys['public']],
    ];
    if ($sharedInbox !== null) $doc['endpoints'] = ['sharedInbox' => $sharedInbox];
    return $doc;
}

function remoteObjectDoc(string $id, string $attributedTo): array {
    return [
        '@context' => 'https://www.w3.org/ns/activitystreams',
        'id' => $id,
        'type' => 'Note',
        'attributedTo' => $attributedTo,
        'content' => 'a remote post',
    ];
}

function jsonResponse(array $doc): Response {
    return new Response(200, ['Content-Type' => 'application/activity+json'], json_encode($doc));
}

function postsOf(array $recorded): array {
    return array_values(array_filter($recorded, fn($r) => $r->getMethod() === 'POST'));
}

function getsOf(array $recorded): array {
    return array_values(array_filter($recorded, fn($r) => $r->getMethod() === 'GET'));
}

function makeActor(FakeModx $modx, array $keys, string $username, int $id = 1): FakeActor {
    $actor = new FakeActor(['id' => $id, 'username' => $username, 'privatekey' => $keys['private'], 'publickey' => $keys['public']]);
    $actor->modx = $modx;
    return $actor;
}

function addOutboundRow(FakeModx $modx, array $data): FakeOutbound {
    $row = new FakeOutbound($data + ['createdon' => 1000]);
    $row->modx = $modx;
    if (!isset($row->data['id'])) $row->data['id'] = 400 + count($modx->outbounds);
    $modx->outbounds[] = $row;
    return $row;
}

/**
 * The full outbound environment: alice with real keys, a Delivery and a
 * RemoteObject sharing ONE recorded mock client, both wired through the
 * Service seams.
 */
function makeOutboundEnv(array $responses, array &$recorded, array $config = []): array {
    global $aliceKeys;
    $client = makeClient($responses, $recorded);
    $modx = new FakeModx();
    $modx->config = $config + ['site_url' => 'https://social.mysite.tld/'];
    $modx->cacheManager = new FakeCacheManager();
    $actor = makeActor($modx, $aliceKeys, 'alice', 1);
    $modx->actors[] = $actor;
    $svc = makeService($modx);
    $svc->setDelivery(new Delivery($modx, $client));
    $svc->setRemoteObject(new RemoteObject($modx, $client));
    return [$modx, $actor, $svc];
}

/** The liked collection controller over the same fake modX. */
function makeLiked(FakeModx $modx): Liked {
    $recorded = [];
    return new Liked($modx, new FakeFactory(), new Configuration(['base_path_manage' => '/activitypub']), makeClient([], $recorded), new HttpFactory());
}

function getLikedRequest(int $page = 0): ServerRequest {
    $request = new ServerRequest('GET', LIKED_URL . ($page > 0 ? '?page=' . $page : ''));
    $request = $request->withAttribute('alias', 'alice');
    return $request->withQueryParams($page > 0 ? ['page' => $page] : []);
}

function bodyOf($response): array {
    return json_decode((string)$response->getBody(), true);
}

// =====================================================================
echo "--- 1. sendLike: Like JSON shape, addressing, signature round-trip, row ---\n";
$recorded = [];

[$modx, $actor, $svc] = makeOutboundEnv([
    jsonResponse(remoteObjectDoc(POST1, BOB)),
    jsonResponse(remoteActorDoc($bobKeys, BOB, BOB_INBOX)),
    new Response(202),
], $recorded);

$result = $svc->sendLike($actor, POST1);
check('1 result shape', $result, ['ok' => true, 'status' => 202, 'error' => null]);

$expectedLike = [
    '@context' => ActivityBuilder::CONTEXT,
    'id' => OWNER . '#likes/' . md5(POST1),
    'type' => 'Like',
    'actor' => OWNER,
    'object' => POST1,
    'to' => [BOB],
];
check('1 exactly one POST', count(postsOf($recorded)), 1);
$post = postsOf($recorded)[0];
check('1 POST uri is the remote inbox', (string)$post->getUri(), BOB_INBOX);
check('1 Like exact shape', json_decode((string)$post->getBody(), true), $expectedLike);
check('1 Like id is md5-deterministic', $expectedLike['id'], OWNER . '#likes/' . md5(POST1));
check('1 content-type', $post->getHeaderLine('content-type'), 'application/activity+json');
check('1 signature verifies with the local actor key', (new MessageVerifier())->verify($post, $actor->get('publickey')), true);
check('1 GET sequence (object, actor)', array_map(fn($r) => (string)$r->getUri(), getsOf($recorded)), [POST1, BOB]);

check('1 one row stored', count($modx->outbounds), 1);
$row = $modx->outbounds[0];
check('1 row actor fk', $row->get('actor'), 1);
check('1 row type', $row->get('type'), 'Like');
check('1 row object is the canonical id', $row->get('object'), POST1);
check('1 row remoteactor', $row->get('remoteactor'), BOB);
check('1 row payload is the exact JSON sent', $row->get('payload'), (string)$post->getBody());
check('1 row createdon set', (int)$row->get('createdon') > 0, true);

echo "--- 2. sendLike: the document's own id wins over the requested URL ---\n";
$recorded = [];

[$modx, $actor, $svc] = makeOutboundEnv([
    jsonResponse(remoteObjectDoc(POST1, BOB)),
    jsonResponse(remoteActorDoc($bobKeys, BOB, BOB_INBOX)),
    new Response(202),
], $recorded);

$svc->sendLike($actor, POST1_ALIAS);
check('2 row object is the doc id, not the alias', $modx->outbounds[0]->get('object'), POST1);
$payload = json_decode((string)postsOf($recorded)[0]->getBody(), true);
check('2 activity object is the doc id', $payload['object'], POST1);
check('2 activity id hashes the doc id', $payload['id'], OWNER . '#likes/' . md5(POST1));

echo "--- 3. duplicate Like refused, no second POST ---\n";
$recorded = [];

[$modx, $actor, $svc] = makeOutboundEnv([
    jsonResponse(remoteObjectDoc(POST1, BOB)),
    jsonResponse(remoteActorDoc($bobKeys, BOB, BOB_INBOX)),
    new Response(202),
], $recorded);

$svc->sendLike($actor, POST1);
$result = $svc->sendLike($actor, POST1);
check('3 refused', $result, ['ok' => false, 'status' => null, 'error' => 'already_liked']);
check('3 still one row', count($modx->outbounds), 1);
check('3 still one POST', count(postsOf($recorded)), 1);

echo "--- 4. sendAnnounce: to/cc, fanout to remote inbox + followers, no Public ---\n";
$recorded = [];

[$modx, $actor, $svc] = makeOutboundEnv([
    jsonResponse(remoteObjectDoc(POST1, BOB)),
    jsonResponse(remoteActorDoc($bobKeys, BOB, BOB_INBOX)),
    jsonResponse(remoteActorDoc(['public' => $fakePem], 'https://mastodon.test/users/m1', 'https://mastodon.test/users/m1/inbox')),
    new Response(202),
    new Response(202),
], $recorded);

$follower = new FakeFollower(['actor' => 1, 'user' => 'https://mastodon.test/users/m1', 'approved' => 1, 'createdon' => 100]);
$follower->modx = $modx;
$modx->followers[] = $follower;

$result = $svc->sendAnnounce($actor, POST1);
check('4 result shape (any inbox ok)', $result['ok'], true);
check('4 two POSTs', count(postsOf($recorded)), 2);
check('4 POST uris (remote inbox + follower inbox), no Public', array_map(fn($r) => (string)$r->getUri(), postsOf($recorded)), [
    BOB_INBOX,
    'https://mastodon.test/users/m1/inbox',
]);

$expectedAnnounce = [
    '@context' => ActivityBuilder::CONTEXT,
    'id' => OWNER . '#announces/' . md5(POST1),
    'type' => 'Announce',
    'actor' => OWNER,
    'object' => POST1,
    'to' => ['https://www.w3.org/ns/activitystreams#Public'],
    'cc' => [OWNER . '/followers'],
];
$announcePost = postsOf($recorded)[0];
check('4 Announce exact shape (both POSTs identical)', array_map(fn($r) => json_decode((string)$r->getBody(), true), postsOf($recorded)), [$expectedAnnounce, $expectedAnnounce]);
check('4 signature verifies', (new MessageVerifier())->verify($announcePost, $actor->get('publickey')), true);

check('4 one row stored', count($modx->outbounds), 1);
$row = $modx->outbounds[0];
check('4 row type', $row->get('type'), 'Announce');
check('4 row object', $row->get('object'), POST1);
check('4 row remoteactor', $row->get('remoteactor'), BOB);
check('4 row payload is the exact JSON sent', $row->get('payload'), (string)$announcePost->getBody());

echo "--- 5. duplicate Announce refused ---\n";
$recorded = [];

[$modx, $actor, $svc] = makeOutboundEnv([
    jsonResponse(remoteObjectDoc(POST1, BOB)),
    jsonResponse(remoteActorDoc($bobKeys, BOB, BOB_INBOX)),
    jsonResponse(remoteActorDoc(['public' => $fakePem], 'https://mastodon.test/users/m1', 'https://mastodon.test/users/m1/inbox')),
    new Response(202),
    new Response(202),
], $recorded);

$follower = new FakeFollower(['actor' => 1, 'user' => 'https://mastodon.test/users/m1', 'approved' => 1, 'createdon' => 100]);
$follower->modx = $modx;
$modx->followers[] = $follower;

$svc->sendAnnounce($actor, POST1);
$result = $svc->sendAnnounce($actor, POST1);
check('5 refused', $result, ['ok' => false, 'status' => null, 'error' => 'already_announced']);
check('5 still one row', count($modx->outbounds), 1);
check('5 still two POSTs', count(postsOf($recorded)), 2);

echo "--- 6. undo of a Like embeds the exact payload and removes the row ---\n";
$recorded = [];

[$modx, $actor, $svc] = makeOutboundEnv([
    jsonResponse(remoteActorDoc($bobKeys, BOB, BOB_INBOX)),
    new Response(202),
], $recorded);

$original = [
    '@context' => ActivityBuilder::CONTEXT,
    'id' => OWNER . '#likes/' . md5(POST1),
    'type' => 'Like',
    'actor' => OWNER,
    'object' => POST1,
    'to' => [BOB],
];
$row = addOutboundRow($modx, [
    'actor' => 1,
    'type' => 'Like',
    'object' => POST1,
    'remoteactor' => BOB,
    'payload' => json_encode($original),
]);

$result = $svc->sendUndo($actor, 'Like', POST1);
check('6 result shape', $result, ['ok' => true, 'status' => 202, 'error' => null]);
check('6 row removed', count($modx->outbounds), 0);
check('6 row removed flag', $row->removed, true);
check('6 exactly one POST to the remote inbox', array_map(fn($r) => (string)$r->getUri(), postsOf($recorded)), [BOB_INBOX]);
$undoPayload = json_decode((string)postsOf($recorded)[0]->getBody(), true);
check('6 Undo exact shape (embedded original verbatim)', $undoPayload, [
    '@context' => ActivityBuilder::CONTEXT,
    'id' => OWNER . '#undo/' . md5('Like' . POST1),
    'type' => 'Undo',
    'actor' => OWNER,
    'object' => $original,
]);
check('6 Undo signature verifies', (new MessageVerifier())->verify(postsOf($recorded)[0], $actor->get('publickey')), true);

echo "--- 7. undo of an Announce re-delivers to remote + followers ---\n";
$recorded = [];

[$modx, $actor, $svc] = makeOutboundEnv([
    jsonResponse(remoteActorDoc($bobKeys, BOB, BOB_INBOX)),
    jsonResponse(remoteActorDoc(['public' => $fakePem], 'https://mastodon.test/users/m1', 'https://mastodon.test/users/m1/inbox')),
    new Response(202),
    new Response(202),
], $recorded);

$follower = new FakeFollower(['actor' => 1, 'user' => 'https://mastodon.test/users/m1', 'approved' => 1, 'createdon' => 100]);
$follower->modx = $modx;
$modx->followers[] = $follower;

$original = [
    '@context' => ActivityBuilder::CONTEXT,
    'id' => OWNER . '#announces/' . md5(POST1),
    'type' => 'Announce',
    'actor' => OWNER,
    'object' => POST1,
    'to' => ['https://www.w3.org/ns/activitystreams#Public'],
    'cc' => [OWNER . '/followers'],
];
addOutboundRow($modx, [
    'actor' => 1,
    'type' => 'Announce',
    'object' => POST1,
    'remoteactor' => BOB,
    'payload' => json_encode($original),
]);

$result = $svc->sendUndo($actor, 'Announce', POST1);
check('7 result ok', $result['ok'], true);
check('7 two POSTs (remote inbox + follower inbox)', array_map(fn($r) => (string)$r->getUri(), postsOf($recorded)), [
    BOB_INBOX,
    'https://mastodon.test/users/m1/inbox',
]);
$undoPayload = json_decode((string)postsOf($recorded)[0]->getBody(), true);
check('7 Undo embeds the original Announce verbatim', $undoPayload['object'], $original);
check('7 Undo id', $undoPayload['id'], OWNER . '#undo/' . md5('Announce' . POST1));
check('7 row removed', count($modx->outbounds), 0);

echo "--- 8. failed Undo keeps the row ---\n";
$recorded = [];

[$modx, $actor, $svc] = makeOutboundEnv([
    jsonResponse(remoteActorDoc($bobKeys, BOB, BOB_INBOX)),
    new Response(500),
], $recorded);

$original = [
    '@context' => ActivityBuilder::CONTEXT,
    'id' => OWNER . '#likes/' . md5(POST1),
    'type' => 'Like',
    'actor' => OWNER,
    'object' => POST1,
    'to' => [BOB],
];
$row = addOutboundRow($modx, [
    'actor' => 1,
    'type' => 'Like',
    'object' => POST1,
    'remoteactor' => BOB,
    'payload' => json_encode($original),
]);

$result = $svc->sendUndo($actor, 'Like', POST1);
check('8 refused with undo_failed', $result, ['ok' => false, 'status' => 500, 'error' => 'undo_failed']);
check('8 row kept', count($modx->outbounds), 1);
check('8 row intact', $modx->outbounds[0]->get('payload'), json_encode($original));

// unknown row
$result = $svc->sendUndo($actor, 'Like', 'https://remote.example/never-liked');
check('8 unknown row -> not_found', $result, ['ok' => false, 'status' => null, 'error' => 'not_found']);
// unknown type
$result = $svc->sendUndo($actor, 'Create', POST1);
check('8 unknown type -> not_found', $result, ['ok' => false, 'status' => null, 'error' => 'not_found']);

echo "--- 9. undo with a broken payload: row kept ---\n";
$recorded = [];

[$modx, $actor, $svc] = makeOutboundEnv([
    jsonResponse(remoteActorDoc($bobKeys, BOB, BOB_INBOX)),
    new Response(202),
], $recorded);

addOutboundRow($modx, ['actor' => 1, 'type' => 'Like', 'object' => POST1, 'remoteactor' => BOB, 'payload' => 'not-json']);
$result = $svc->sendUndo($actor, 'Like', POST1);
check('9 refused with undo_failed', $result['ok'], false);
check('9 error key', $result['error'], 'undo_failed');
check('9 no POST', count(postsOf($recorded)), 0);
check('9 row kept', count($modx->outbounds), 1);

echo "--- 10. blocked host refused before any HTTP ---\n";
$recorded = [];

[$modx, $actor, $svc] = makeOutboundEnv([], $recorded, ['activitypub.blocklist' => 'blocked.example']);
$svc->sendLike($actor, 'https://blocked.example/users/eve/posts/1');
check('10 no HTTP at all', $recorded, []);
check('10 no row', count($modx->outbounds), 0);

$recorded = [];
[$modx, $actor, $svc] = makeOutboundEnv([], $recorded, ['activitypub.blocklist' => 'blocked.example']);
$result = $svc->sendAnnounce($actor, 'https://blocked.example/users/eve/posts/1');
check('10 Announce refused pre-HTTP', $result, ['ok' => false, 'status' => null, 'error' => 'blocked_host']);
check('10 Announce no HTTP', $recorded, []);

// a subdomain of a blocked entry is blocked too; here the exact host is listed
$recorded = [];
[$modx, $actor, $svc] = makeOutboundEnv([
    jsonResponse(remoteObjectDoc(POST1, BOB)),
    jsonResponse(remoteActorDoc($bobKeys, BOB, BOB_INBOX)),
    new Response(202),
], $recorded, ['activitypub.blocklist' => 'remote.example']);
$result = $svc->sendLike($actor, POST1);
check('10 exact host block still delivers elsewhere', $result['ok'], false);
check('10 error is blocked_host', $result['error'], 'blocked_host');

echo "--- 11. placeholder base refuses delivery and rows ---\n";
$recorded = [];

[$modx, $actor, $svc] = makeOutboundEnv([
    jsonResponse(remoteObjectDoc(POST1, BOB)),
    jsonResponse(remoteActorDoc($bobKeys, BOB, BOB_INBOX)),
    new Response(202),
], $recorded, ['site_url' => 'http://localhost/']);

$result = $svc->sendLike($actor, POST1);
check('11 Like refused', $result, ['ok' => false, 'status' => null, 'error' => 'placeholder_base']);
check('11 no HTTP', $recorded, []);
check('11 no row', count($modx->outbounds), 0);

$result = $svc->sendAnnounce($actor, POST1);
check('11 Announce refused', $result['error'], 'placeholder_base');
$row = addOutboundRow($modx, ['actor' => 1, 'type' => 'Like', 'object' => POST1, 'remoteactor' => BOB, 'payload' => '{}']);
$result = $svc->sendUndo($actor, 'Like', POST1);
check('11 Undo refused', $result['error'], 'placeholder_base');
check('11 Undo row kept', count($modx->outbounds), 1);

echo "--- 12. tables not ready refuses everything ---\n";
$recorded = [];

[$modx, $actor, $svc] = makeOutboundEnv([], $recorded);
// tablesReady() probes the actor and activity tables; take the actor table away
$modx->pdo = new FakePdo(['modx_ap_activity', 'modx_ap_follower', 'modx_ap_outbound']);
$result = $svc->sendLike($actor, POST1);
check('12 Like refused', $result, ['ok' => false, 'status' => null, 'error' => 'not_ready']);
check('12 no HTTP', $recorded, []);

echo "--- 13. remote object unreachable ---\n";
$recorded = [];

[$modx, $actor, $svc] = makeOutboundEnv([new Response(404)], $recorded);
$result = $svc->sendLike($actor, POST1);
check('13 refused', $result, ['ok' => false, 'status' => null, 'error' => 'remote_unreachable']);
check('13 no row', count($modx->outbounds), 0);
check('13 one GET only', count($recorded), 1);

echo "--- 14. delivery failure: no row ---\n";
$recorded = [];

[$modx, $actor, $svc] = makeOutboundEnv([
    jsonResponse(remoteObjectDoc(POST1, BOB)),
    jsonResponse(remoteActorDoc($bobKeys, BOB, BOB_INBOX)),
    new Response(500),
], $recorded);
$result = $svc->sendLike($actor, POST1);
check('14 refused', $result, ['ok' => false, 'status' => 500, 'error' => 'remote_unreachable']);
check('14 no row', count($modx->outbounds), 0);

// transport exception instead of a status
$recorded = [];
[$modx, $actor, $svc] = makeOutboundEnv([
    jsonResponse(remoteObjectDoc(POST1, BOB)),
    jsonResponse(remoteActorDoc($bobKeys, BOB, BOB_INBOX)),
    new ConnectException('cURL error 28: Connection timed out', new Request('POST', BOB_INBOX)),
], $recorded);
$result = $svc->sendLike($actor, POST1);
check('14 transport failure', $result, ['ok' => false, 'status' => null, 'error' => 'remote_unreachable']);
check('14 no row', count($modx->outbounds), 0);

echo "--- 15. RemoteObject: cache hit, canonical id + attributedTo helpers ---\n";
$recorded = [];

$client = makeClient([jsonResponse(remoteObjectDoc(POST1, BOB))], $recorded);
$modx = new FakeModx();
$modx->config = ['site_url' => 'https://social.mysite.tld/'];
$modx->cacheManager = new FakeCacheManager();
$remote = new RemoteObject($modx, $client);

$doc = $remote->fetch(POST1);
check('15 doc fetched', $doc['id'], POST1);
check('15 one GET', count($recorded), 1);
check('15 GET accept header', $recorded[0]->getHeaderLine('accept'), 'application/activity+json');
$doc2 = $remote->fetch(POST1);
check('15 second fetch served from cache', $doc2, $doc);
check('15 still one GET', count($recorded), 1);
check('15 cache key', array_keys($modx->cacheManager->store), ['objects/' . md5(POST1)]);

check('15 canonicalUri prefers the doc id', RemoteObject::canonicalUri($doc, POST1_ALIAS), POST1);
check('15 canonicalUri falls back to the requested URL', RemoteObject::canonicalUri(['type' => 'Note'], POST1_ALIAS), POST1_ALIAS);
check('15 canonicalUri on null doc', RemoteObject::canonicalUri(null, POST1), POST1);
check('15 attributedTo', RemoteObject::attributedTo($doc), BOB);
check('15 attributedTo falls back to actor', RemoteObject::attributedTo(['actor' => BOB]), BOB);
check('15 attributedTo on null', RemoteObject::attributedTo(null), null);

echo "--- 16. RemoteObject: non-AP, 404, invalid JSON, transport error -> null ---\n";
$recorded = [];

$client = makeClient([jsonResponse(['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => POST1, 'type' => 'Collection'])], $recorded);
$modx = new FakeModx();
$modx->cacheManager = new FakeCacheManager();
$remote = new RemoteObject($modx, $client);
check('16 no attributedTo -> null', $remote->fetch(POST1), null);
check('16 nothing cached for a rejected doc', $modx->cacheManager->store, []);

$recorded = [];
$client = makeClient([new Response(404)], $recorded);
$modx = new FakeModx();
$modx->cacheManager = new FakeCacheManager();
$remote = new RemoteObject($modx, $client);
check('16 404 -> null', $remote->fetch(POST1), null);

$recorded = [];
$client = makeClient([new Response(200, [], 'not json at all')], $recorded);
$modx = new FakeModx();
$modx->cacheManager = new FakeCacheManager();
$remote = new RemoteObject($modx, $client);
check('16 invalid JSON -> null', $remote->fetch(POST1), null);

$recorded = [];
$client = makeClient([new ConnectException('cURL error 6: could not resolve host', new Request('GET', POST1))], $recorded);
$modx = new FakeModx();
$modx->cacheManager = new FakeCacheManager();
$remote = new RemoteObject($modx, $client);
check('16 transport error -> null', $remote->fetch(POST1), null);

echo "--- 17. liked collection: data and paging from the store ---\n";
$recorded = [];

[$modx, $actor, $svc] = makeOutboundEnv([
    jsonResponse(remoteObjectDoc(POST1, BOB)),
    jsonResponse(remoteActorDoc($bobKeys, BOB, BOB_INBOX)),
    new Response(202),
], $recorded);
$svc->sendLike($actor, POST1); // createdon = now, so it sorts last
// a Like of another actor and an Announce never appear in alice's liked
addOutboundRow($modx, ['actor' => 2, 'type' => 'Like', 'object' => 'https://other.example/p1', 'remoteactor' => BOB, 'payload' => '{}', 'createdon' => 1001]);
addOutboundRow($modx, ['actor' => 1, 'type' => 'Announce', 'object' => 'https://other.example/p2', 'remoteactor' => BOB, 'payload' => '{}', 'createdon' => 1002]);
// + 11 more Likes of alice for paging (12 in total)
for ($i = 2; $i <= 12; $i++) {
    addOutboundRow($modx, ['actor' => 1, 'type' => 'Like', 'object' => "https://remote.example/users/bob/posts/{$i}", 'remoteactor' => BOB, 'payload' => '{}', 'createdon' => 1000 + $i]);
}

$liked = makeLiked($modx);

$collection = bodyOf($liked->get(getLikedRequest()));
check('17 collection shape', [
    $collection['@context'],
    $collection['id'],
    $collection['type'],
    $collection['totalItems'],
    $collection['first'],
], [
    'https://www.w3.org/ns/activitystreams',
    OWNER . '/liked',
    'OrderedCollection',
    12,
    OWNER . '/liked?page=1',
]);

$page1 = bodyOf($liked->get(getLikedRequest(1)));
check('17 page shape', [
    $page1['type'],
    $page1['id'],
    $page1['partOf'],
    $page1['totalItems'],
    $page1['next'],
], [
    'OrderedCollectionPage',
    OWNER . '/liked',
    OWNER . '/liked',
    12,
    OWNER . '/liked?page=2',
]);
check('17 page 1 has 10 items', count($page1['orderedItems']), 10);
check('17 first item is the oldest stored Like id', $page1['orderedItems'][0], OWNER . '#likes/' . md5('https://remote.example/users/bob/posts/2'));
check('17 items are Like ids only', count(array_filter($page1['orderedItems'], fn($item) => str_starts_with($item, OWNER . '#likes/'))), 10);
check('17 no prev on page 1', isset($page1['prev']), false);

$page2 = bodyOf($liked->get(getLikedRequest(2)));
check('17 page 2 has 2 items', count($page2['orderedItems']), 2);
check('17 page 2 ends with the just-sent Like id', $page2['orderedItems'][1], OWNER . '#likes/' . md5(POST1));
check('17 page 2 prev', $page2['prev'], OWNER . '/liked?page=1');
check('17 no next on page 2', isset($page2['next']), false);

// unknown alias -> 404
$thrown = null;
try {
    $liked404 = makeLiked($modx);
    $request = new ServerRequest('GET', LIKED_URL);
    $request = $request->withAttribute('alias', 'ghost');
    $liked404->get($request);
} catch (Throwable $e) {
    $thrown = $e;
}
check('17 unknown alias throws not found', $thrown !== null, true);

echo "--- 18. every error key has a lexicon string ---\n";
$lexiconFile = __DIR__ . '/../lexicon/en/default.inc.php';
$lexicon = (static function () use ($lexiconFile): array {
    require $lexiconFile;
    return $_lang;
})();
$keys = ['already_liked', 'already_announced', 'blocked_host', 'remote_unreachable', 'placeholder_base', 'not_ready', 'not_found', 'undo_failed', 'save_failed'];
$missing = array_values(array_filter($keys, fn($key) => !isset($lexicon['activitypub.remote_err_' . $key])));
check('18 all service error keys covered', $missing, []);
$managerKeys = ['activitypub.manage.remote', 'activitypub.manage.remote_desc', 'activitypub.remote.object_url', 'activitypub.remote.like', 'activitypub.remote.boost', 'activitypub.remote.undo', 'activitypub.remote.like_confirm', 'activitypub.remote.boost_confirm', 'activitypub.remote_undo_confirm', 'activitypub.remote_remove_confirm', 'activitypub.remote_remove_multiple_confirm', 'activitypub.remote_err_input', 'activitypub.remote_err_ns', 'activitypub.remote_err_nfs', 'activitypub.field.object', 'activitypub.field.remoteactor'];
$missing = array_values(array_filter($managerKeys, fn($key) => !isset($lexicon[$key])));
check('18 all manager keys covered', $missing, []);

echo "--- 19. gpm.yaml conformance: table registered, version bumped ---\n";
$yaml = file_get_contents(__DIR__ . '/../../../../_build/gpm.yaml');
check('19 version 0.6.1 in gpm.yaml', str_contains($yaml, 'version: 0.6.1'), true);
check('19 ap_outbound table registered', str_contains($yaml, 'MatDave\\ActivityPub\\Model\\Outbound'), true);
check('19 Service::VERSION matches', Service::VERSION, '0.6.1');
check('19 schema carries the table', str_contains(file_get_contents(__DIR__ . '/../schema/activitypub.mysql.schema.xml'), 'class="Outbound" table="ap_outbound"'), true);
check('19 metadata class_map carries Outbound', str_contains(file_get_contents(__DIR__ . '/../src/Model/metadata.mysql.php'), 'MatDave\\\\ActivityPub\\\\Model\\\\Outbound'), true);

echo $fail === 0 ? "\nALL CHECKS PASSED\n" : "\n{$fail} CHECK(S) FAILED\n";
exit($fail === 0 ? 0 : 1);

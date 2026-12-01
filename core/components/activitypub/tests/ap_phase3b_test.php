<?php
// Phase 3b harness: Delivery signing round-trip, inbox Follow/Undo, plugin seam,
// Posts/Post buildObject equivalence. Pattern follows ap_phase3_test.php.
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
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Inbox;
use MatDave\ActivityPub\Model\Activity;
use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Model\Follower;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Utils\ActivityBuilder;
use MatDave\ActivityPub\Utils\Delivery;
use MatDave\ActivityPub\Utils\Signatures\MessageSigner;
use MatDave\ActivityPub\Utils\Signatures\MessageVerifier;
use MODX\Revolution\modResource;
use MODX\Revolution\modUser;
use MODX\Revolution\modX;
use phpseclib3\Crypt\RSA;

const PLUGIN_PATH = __DIR__ . '/../elements/plugins/ActivityPub.php';
const OWNER = 'https://social.mysite.tld/activitypub/users/alice';
const BOB = 'https://remote.example/bob';
const INBOX_URL = 'https://social.mysite.tld/activitypub/users/alice/inbox';

// ---------- keys (real phpseclib, generated once) ----------

function makeKey(): array {
    $key = RSA::createKey(2048)->withHash('sha256');
    return ['private' => (string)$key, 'public' => (string)$key->getPublicKey()];
}
$aliceKeys = makeKey();
$bobKeys = makeKey();
$trudyKeys = makeKey();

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

// key generation is impossible
class BrokenKeyActor extends FakeActor {
    public function getPublicKey() { throw new RuntimeException('openssl unavailable'); }
}

// keypair "generated" but the private key never persists
class EmptyKeyActor extends FakeActor {
    public function getPublicKey() { $this->data['publickey'] = $this->data['publickey'] ?: 'PUB-PEM'; return 'PUB-PEM'; }
}

class FakeFollower extends Follower
{
    public FakeModx $modx;
    public bool $removed = false;
    public int $saved = 0;
    public array $data;
    public function __construct(array $data = []) { $this->data = $data; }
    public function set($k, $v = null, $vType = '') { $this->data[$k] = $v; return $this; }
    public function get($k, $format = null, $formatTemplate = null) { return $this->data[$k] ?? null; }
    public function save($cacheFlag = null) {
        $this->saved++;
        if (!isset($this->data['id'])) $this->data['id'] = 300 + count($this->modx->followers);
        $this->modx->followers[] = $this;
        return true;
    }
    public function remove($ancestors = [], $cacheFlag = true) {
        $this->removed = true;
        $this->modx->followers = array_values(array_filter($this->modx->followers, fn($f) => $f !== $this));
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

class FakeResource extends modResource
{
    public $context_key = 'web';
    public array $data;
    public ?string $tv = null;
    public function __construct(array $data = []) { $this->data = $data; }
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
    public function __construct(public array $tables = ['modx_ap_actor', 'modx_ap_activity', 'modx_ap_follower']) {}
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
    public array $users = [];
    public array $logs = [];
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
    public function getCount($className, $criteria = null) {
        if (is_a((string)$className, Activity::class, true)) {
            return count(array_filter($this->activities, fn($a) => $a->get('resource') == ($criteria['resource'] ?? null)));
        }
        if (str_ends_with((string)$className, 'modUser')) {
            return count(array_filter($this->users, fn($u) => $u->get('id') == ($criteria['id'] ?? null)));
        }
        if (is_a((string)$className, Actor::class, true)) {
            return count(array_filter($this->actors, fn($a) => $a->get('username') == ($criteria['username'] ?? null)));
        }
        return 0;
    }
    public function getObject($className, $criteria = null, $cacheFlag = true) {
        if (str_ends_with((string)$className, 'modUser')) {
            foreach ($this->users as $u) {
                if ($u->get('id') == ($criteria['id'] ?? null)) return $u;
            }
            return null;
        }
        if (is_a((string)$className, Actor::class, true)) {
            foreach ($this->actors as $a) {
                if (isset($criteria['user']) && $a->get('user') == $criteria['user']) return $a;
                if (isset($criteria['username']) && $a->get('username') == $criteria['username']) return $a;
            }
            return null;
        }
        if (is_a((string)$className, Follower::class, true)) {
            foreach ($this->followers as $f) {
                if ($f->get('actor') == ($criteria['actor'] ?? null) && $f->get('user') == ($criteria['user'] ?? null)) return $f;
            }
            return null;
        }
        return null;
    }
    public function newObject($className, $fields = []) {
        if (is_a((string)$className, Activity::class, true)) {
            $a = new $this->newActivityClass();
            $a->modx = $this;
            return $a;
        }
        if (is_a((string)$className, Follower::class, true)) {
            $f = new FakeFollower();
            $f->modx = $this;
            return $f;
        }
        $a = new FakeActor();
        $a->modx = $this;
        return $a;
    }
    public function getIterator($className, $criteria = null, $cacheFlag = true) {
        $matches = [];
        if (is_a((string)$className, Follower::class, true)) {
            foreach ($this->followers as $f) {
                if (isset($criteria['actor']) && $f->get('actor') != $criteria['actor']) continue;
                if (array_key_exists('approved', (array)$criteria) && $f->get('approved') != $criteria['approved']) continue;
                $matches[] = $f;
            }
        }
        return new ArrayIterator($matches);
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
    return makeServiceInstance(Service::class, $modx);
}

function makeServiceInstance(string $class, FakeModx $modx): Service {
    $svc = (new ReflectionClass($class))->newInstanceWithoutConstructor();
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

function makeResource(array $data = []): FakeResource {
    return new FakeResource($data + ['id' => 42, 'pagetitle' => 'Hello', 'description' => 'A page', 'publishedon' => 1000, 'editedon' => 2000, 'published' => 1, 'deleted' => 0, 'createdby' => 2]);
}

function makeActivityRow(array $data = [], ?FakeResource $resource = null): FakeActivity {
    $row = new FakeActivity($data + ['id' => 7, 'action' => 'Create', 'type' => 'Note', 'resource' => 42, 'actor' => 1, 'createdon' => 500]);
    if ($resource !== null) $row->data['_resource'] = $resource;
    return $row;
}

function freshModx(): FakeModx {
    $m = new FakeModx();
    $m->config = ['site_url' => 'https://social.mysite.tld/', 'activitypub.attribution' => 'site', 'activitypub.site_user' => 1, 'activitypub.nodeName' => 'Test Site'];
    $m->users = [makeUser(1, 'admin'), makeUser(2, 'jane')];
    $m->event->name = 'OnDocFormSave';
    $m->services->items['activitypub'] = makeService($m);
    return $m;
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

function jsonResponse(array $doc): Response {
    return new Response(200, ['Content-Type' => 'application/activity+json'], json_encode($doc));
}

/** A signed ServerRequest as a remote server would deliver it to our inbox. */
function signedInboxRequest(string $url, array $activity, string $keyId, string $privatePem, ?string $alias = null): ServerRequest {
    $request = new ServerRequest('POST', $url, ['Content-Type' => 'application/activity+json'], json_encode($activity));
    $request = $request->withParsedBody($activity);
    if ($alias !== null) $request = $request->withAttribute('alias', $alias);
    return (new MessageSigner())->sign($request, $keyId, $privatePem);
}

function makeActor(FakeModx $modx, array $keys, string $username, int $id = 1, int $manual = 0): FakeActor {
    $actor = new FakeActor(['id' => $id, 'username' => $username, 'privatekey' => $keys['private'], 'publickey' => $keys['public'], 'manuallyApprovesFollowers' => $manual]);
    $actor->modx = $modx;
    return $actor;
}

function addFollowerRow(FakeModx $modx, int $actorId, string $user, array $extra = []): FakeFollower {
    $row = new FakeFollower($extra + ['actor' => $actorId, 'user' => $user, 'approved' => 1, 'createdon' => 100]);
    $row->modx = $modx;
    $row->save();
    return $row;
}

function makeInboxEnv(array $responses, array &$recorded, array $keys, string $username = 'alice', int $manual = 0): array {
    $modx = new FakeModx();
    $modx->config = ['site_url' => 'https://social.mysite.tld/'];
    $actor = makeActor($modx, $keys, $username, 1, $manual);
    $modx->actors[] = $actor;
    $inbox = new Inbox(
        $modx,
        new FakeFactory(),
        new Configuration(['base_path_manage' => '/activitypub']),
        makeClient($responses, $recorded),
        new HttpFactory(),
    );
    return [$modx, $actor, $inbox];
}

function makeDeliveryEnv(array $responses, array &$recorded, array $keys, array $config = []): array {
    $modx = new FakeModx();
    $modx->config = ['site_url' => 'https://social.mysite.tld/'];
    $actor = makeActor($modx, $keys, 'alice', 1);
    $modx->actors[] = $actor;
    $delivery = new Delivery($modx, makeClient($responses, $recorded), $config);
    return [$modx, $actor, $delivery];
}

function postsOf(array $recorded): array {
    return array_values(array_filter($recorded, fn($r) => $r->getMethod() === 'POST'));
}

// =====================================================================
echo "--- 1. round-trip: deliverToInbox signs, MessageVerifier verifies ---\n";
$recorded = [];

$recorded = [];
$modx = new FakeModx();
$modx->config = ['site_url' => 'https://social.mysite.tld/'];
$actor = makeActor($modx, $aliceKeys, 'alice', 1);
$modx->actors[] = $actor;
$delivery = new Delivery($modx, makeClient([new Response(202)], $recorded));

$doc = [
    '@context' => ActivityBuilder::CONTEXT,
    'id' => OWNER . '/posts/7/activity',
    'type' => 'Create',
    'actor' => OWNER,
    'to' => ['https://www.w3.org/ns/activitystreams#Public'],
];
$result = $delivery->deliverToInbox('https://remote.example/inbox', $doc, $actor);
check('1 result shape', $result, ['ok' => true, 'status' => 202, 'error' => null]);

$signed = $recorded[0];
check('1 method/uri', [$signed->getMethod(), (string)$signed->getUri()], ['POST', 'https://remote.example/inbox']);
check('1 content-type', $signed->getHeaderLine('content-type'), 'application/activity+json');
check('1 digest matches body', base64_encode(hash('sha256', (string)$signed->getBody(), true)), substr($signed->getHeaderLine('digest'), 8));
preg_match_all('/([\w]+)="([^"]+)"/', $signed->getHeaderLine('signature'), $m, PREG_PATTERN_ORDER);
$sigParts = array_combine($m[1], $m[2]);
check('1 signed headers', explode(' ', $sigParts['headers'] ?? ''), ['(request-target)', 'host', 'date', 'digest', 'content-type']);
check('1 keyId', $sigParts['keyId'] ?? '', OWNER . '#main-key');
check('1 verifier accepts signature', (new MessageVerifier())->verify($signed, $aliceKeys['public']), true);
check('1 verifier rejects wrong key', (new MessageVerifier())->verifySignature($signed, $trudyKeys['public']), false);

echo "--- 2. follow flow: row created + exact Accept + signed reply ---\n";
$recorded = [];

$followActivity = [
    '@context' => 'https://www.w3.org/ns/activitystreams',
    'id' => BOB . '#follows/1',
    'type' => 'Follow',
    'actor' => BOB,
    'object' => OWNER,
];
$bobDoc = remoteActorDoc($bobKeys, BOB, BOB . '/inbox');
[$modx, $actor, $inbox] = makeInboxEnv([jsonResponse($bobDoc), jsonResponse($bobDoc), new Response(202)], $recorded, $aliceKeys);
$resp = $inbox->post(signedInboxRequest(INBOX_URL, $followActivity, BOB . '#main-key', $bobKeys['private'], 'alice'));
$body = json_decode((string)$resp->getBody(), true);
check('2 success true', $body['success'], true);
check('2 one follower row', count($modx->followers), 1);
$row = $modx->followers[0];
check('2 row actor fk', $row->get('actor'), 1);
check('2 row user', $row->get('user'), BOB);
check('2 row approved (manual=0)', $row->get('approved'), 1);
check('2 row createdon set', (int)$row->get('createdon') > 0, true);

$posts = postsOf($recorded);
check('2 exactly one POST', count($posts), 1);
$accept = json_decode((string)$posts[0]->getBody(), true);
check('2 Accept exact shape', $accept, [
    '@context' => ActivityBuilder::CONTEXT,
    'id' => OWNER . '#accepts/followers/' . md5(BOB),
    'type' => 'Accept',
    'actor' => OWNER,
    'object' => ['type' => 'Follow', 'actor' => BOB, 'object' => OWNER],
    'to' => [BOB],
]);
check('2 Accept posted to follower inbox', (string)$posts[0]->getUri(), BOB . '/inbox');
check('2 Accept content-type', $posts[0]->getHeaderLine('content-type'), 'application/activity+json');
check('2 Accept signature verifies with local actor key', (new MessageVerifier())->verify($posts[0], $aliceKeys['public']), true);

echo "--- 3. repeat follow: no duplicate row, Accept re-sent ---\n";
$recorded = [];

[$modx, $actor, $inbox] = makeInboxEnv([jsonResponse($bobDoc), jsonResponse($bobDoc), new Response(202), jsonResponse($bobDoc), jsonResponse($bobDoc), new Response(202)], $recorded, $aliceKeys);
$inbox->post(signedInboxRequest(INBOX_URL, $followActivity, BOB . '#main-key', $bobKeys['private'], 'alice'));
$row = $modx->followers[0];
$inbox->post(signedInboxRequest(INBOX_URL, $followActivity, BOB . '#main-key', $bobKeys['private'], 'alice'));
check('3 still one row', count($modx->followers), 1);
check('3 row not re-saved', $row->saved, 1);
check('3 row kept', $modx->followers[0] === $row, true);
check('3 Accept re-sent', count(postsOf($recorded)), 2);

echo "--- 4. unverified follow: no row ---\n";
$recorded = [];

[$modx, $actor, $inbox] = makeInboxEnv([jsonResponse($bobDoc)], $recorded, $aliceKeys);
$resp = $inbox->post(signedInboxRequest(INBOX_URL, $followActivity, BOB . '#main-key', $trudyKeys['private'], 'alice'));
check('4 success false', json_decode((string)$resp->getBody(), true)['success'], false);
check('4 no row', count($modx->followers), 0);
check('4 no Accept POST', count(postsOf($recorded)), 0);

echo "--- 5. follow on manual-approval actor: approved 0 ---\n";
$recorded = [];

$followLocked = $followActivity;
$followLocked['object'] = 'https://social.mysite.tld/activitypub/users/locked';
[$modx, $actor, $inbox] = makeInboxEnv([jsonResponse($bobDoc), jsonResponse($bobDoc), new Response(202)], $recorded, $aliceKeys, 'locked', 1);
$resp = $inbox->post(signedInboxRequest('https://social.mysite.tld/activitypub/users/locked/inbox', $followLocked, BOB . '#main-key', $bobKeys['private'], 'locked'));
check('5 success true', json_decode((string)$resp->getBody(), true)['success'], true);
check('5 approved 0', $modx->followers[0]->get('approved'), 0);
check('5 row user', $modx->followers[0]->get('user'), BOB);

echo "--- 6. follow with embedded object, no route alias ---\n";
$recorded = [];

$followEmbedded = $followActivity;
$followEmbedded['object'] = ['type' => 'Person', 'id' => OWNER];
[$modx, $actor, $inbox] = makeInboxEnv([jsonResponse($bobDoc), jsonResponse($bobDoc), new Response(202)], $recorded, $aliceKeys);
$resp = $inbox->post(signedInboxRequest(INBOX_URL, $followEmbedded, BOB . '#main-key', $bobKeys['private']));
check('6 success true', json_decode((string)$resp->getBody(), true)['success'], true);
check('6 row actor fk', $modx->followers[0]->get('actor'), 1);

echo "--- 7. follow actor/document id mismatch: no row ---\n";
$recorded = [];

// document claims a different id but still serves the key the request was signed with
$spoofDoc = remoteActorDoc($bobKeys, BOB, BOB . '/inbox');
$spoofDoc['id'] = 'https://remote.example/other';
[$modx, $actor, $inbox] = makeInboxEnv([jsonResponse($spoofDoc), jsonResponse($spoofDoc)], $recorded, $aliceKeys);
$resp = $inbox->post(signedInboxRequest(INBOX_URL, $followActivity, BOB . '#main-key', $bobKeys['private'], 'alice'));
check('7 success false', json_decode((string)$resp->getBody(), true)['success'], false);
check('7 no row', count($modx->followers), 0);
check('7 mismatch WARN logged', count(array_filter($modx->logs, fn($l) => $l[0] === modX::LOG_LEVEL_WARN && str_contains($l[1], 'does not match the fetched remote actor'))), 1);

echo "--- 8. follow when remote actor fetch fails: no row ---\n";
$recorded = [];

[$modx, $actor, $inbox] = makeInboxEnv([jsonResponse($bobDoc), new Response(500)], $recorded, $aliceKeys);
$resp = $inbox->post(signedInboxRequest(INBOX_URL, $followActivity, BOB . '#main-key', $bobKeys['private'], 'alice'));
check('8 success false', json_decode((string)$resp->getBody(), true)['success'], false);
check('8 no row', count($modx->followers), 0);
check('8 fetch WARN logged', count(array_filter($modx->logs, fn($l) => $l[0] === modX::LOG_LEVEL_WARN && str_contains($l[1], 'fetch of remote actor'))), 1);

echo "--- 9. follow for unknown local actor ---\n";
$recorded = [];

[$modx, $actor, $inbox] = makeInboxEnv([jsonResponse($bobDoc)], $recorded, $aliceKeys);
$resp = $inbox->post(signedInboxRequest(INBOX_URL, $followActivity, BOB . '#main-key', $bobKeys['private'], 'ghost'));
check('9 success false', json_decode((string)$resp->getBody(), true)['success'], false);
check('9 no row', count($modx->followers), 0);

echo "--- 10. undo with embedded Follow: row removed ---\n";
$recorded = [];

$undoActivity = [
    '@context' => 'https://www.w3.org/ns/activitystreams',
    'id' => BOB . '#undo/1',
    'type' => 'Undo',
    'actor' => BOB,
    'object' => ['type' => 'Follow', 'actor' => BOB, 'object' => OWNER],
];
[$modx, $actor, $inbox] = makeInboxEnv([jsonResponse($bobDoc)], $recorded, $aliceKeys);
addFollowerRow($modx, 1, BOB);
$resp = $inbox->post(signedInboxRequest(INBOX_URL, $undoActivity, BOB . '#main-key', $bobKeys['private'], 'alice'));
check('10 success true', json_decode((string)$resp->getBody(), true)['success'], true);
check('10 row removed', count($modx->followers), 0);

echo "--- 11. undo with plain local-actor-URI object ---\n";
$recorded = [];

$undoPlain = $undoActivity;
$undoPlain['object'] = OWNER;
[$modx, $actor, $inbox] = makeInboxEnv([jsonResponse($bobDoc)], $recorded, $aliceKeys);
addFollowerRow($modx, 1, BOB);
$resp = $inbox->post(signedInboxRequest(INBOX_URL, $undoPlain, BOB . '#main-key', $bobKeys['private'], 'alice'));
check('11 success true', json_decode((string)$resp->getBody(), true)['success'], true);
check('11 row removed', count($modx->followers), 0);

echo "--- 12. undo actor mismatch: row kept ---\n";
$recorded = [];

$undoSpoof = [
    '@context' => 'https://www.w3.org/ns/activitystreams',
    'id' => BOB . '#undo/2',
    'type' => 'Undo',
    'actor' => BOB,
    'object' => ['type' => 'Follow', 'actor' => 'https://remote.example/trudy', 'object' => OWNER],
];
[$modx, $actor, $inbox] = makeInboxEnv([jsonResponse($bobDoc)], $recorded, $aliceKeys);
$row = addFollowerRow($modx, 1, BOB);
$resp = $inbox->post(signedInboxRequest(INBOX_URL, $undoSpoof, BOB . '#main-key', $bobKeys['private'], 'alice'));
check('12 success false', json_decode((string)$resp->getBody(), true)['success'], false);
check('12 row kept', count($modx->followers), 1);
check('12 row not removed', $row->removed, false);

echo "--- 13. undo of a non-Follow object: ignored ---\n";
$recorded = [];

$undoLike = $undoActivity;
$undoLike['object'] = ['type' => 'Like', 'actor' => BOB, 'object' => OWNER . '/posts/7'];
[$modx, $actor, $inbox] = makeInboxEnv([jsonResponse($bobDoc)], $recorded, $aliceKeys);
$row = addFollowerRow($modx, 1, BOB);
$resp = $inbox->post(signedInboxRequest(INBOX_URL, $undoLike, BOB . '#main-key', $bobKeys['private'], 'alice'));
check('13 success false', json_decode((string)$resp->getBody(), true)['success'], false);
check('13 row kept', $row->removed, false);
check('13 unhandled WARN logged', count(array_filter($modx->logs, fn($l) => $l[0] === modX::LOG_LEVEL_WARN && str_contains($l[1], 'unhandled undo type Like'))), 1);

echo "--- 14. undo for unknown follower: idempotent success ---\n";
$recorded = [];

[$modx, $actor, $inbox] = makeInboxEnv([jsonResponse($bobDoc)], $recorded, $aliceKeys);
$resp = $inbox->post(signedInboxRequest(INBOX_URL, $undoActivity, BOB . '#main-key', $bobKeys['private'], 'alice'));
check('14 success true', json_decode((string)$resp->getBody(), true)['success'], true);
check('14 still no rows', count($modx->followers), 0);

echo "--- 15. delivery: shared inboxes deduped, preferred over personal ---\n";
$recorded = [];

$si1 = 'https://mastodon.test/inbox';
$si2 = 'https://misskey.test/inbox';
$fakePem = "-----BEGIN PUBLIC KEY-----\nDUMMY\n-----END PUBLIC KEY-----";
$docs = array_map(
    fn($d) => jsonResponse($d),
    [
        remoteActorDoc(['public' => $fakePem], 'https://mastodon.test/users/1', 'https://mastodon.test/users/1/inbox', $si1),
        remoteActorDoc(['public' => $fakePem], 'https://mastodon.test/users/2', 'https://mastodon.test/users/2/inbox', $si1),
        remoteActorDoc(['public' => $fakePem], 'https://misskey.test/users/3', 'https://misskey.test/users/3/inbox', $si2),
    ],
);
[$modx, $actor, $delivery] = makeDeliveryEnv(array_merge($docs, [new Response(202), new Response(202)]), $recorded, $aliceKeys);
addFollowerRow($modx, 1, 'https://mastodon.test/users/1');
addFollowerRow($modx, 1, 'https://mastodon.test/users/2');
addFollowerRow($modx, 1, 'https://misskey.test/users/3');
$results = $delivery->deliver(makeActivityRow(['actor' => 1]), $actor);
check('15 two inbox results', array_keys($results), [$si1, $si2]);
check('15 result shape', $results[$si1], ['ok' => true, 'status' => 202, 'error' => null]);
check('15 exactly two POSTs', count(postsOf($recorded)), 2);
check('15 POST uris (shared, deduped)', array_map(fn($r) => (string)$r->getUri(), postsOf($recorded)), [$si1, $si2]);
check('15 GETs for all 3 follower docs', count($recorded), 5);
$payload = json_decode((string)postsOf($recorded)[0]->getBody(), true);
check('15 payload is the built activity', [$payload['id'], $payload['type'], $payload['actor']], [OWNER . '/posts/7/activity', 'Create', OWNER]);
check('15 payload object built', $payload['object']['id'], OWNER . '/posts/7');
check('15 payload audience', $payload['cc'], [OWNER . '/followers']);

echo "--- 16. delivery: directly addressed audience ---\n";
$recorded = [];

[$modx, $actor, $delivery] = makeDeliveryEnv([jsonResponse(remoteActorDoc(['public' => $fakePem], 'https://direct.example/carol', 'https://direct.example/carol/inbox')), new Response(200)], $recorded, $aliceKeys);
$activity = makeActivityRow([
    'actor' => 1,
    'to' => json_encode(['https://www.w3.org/ns/activitystreams#Public', 'https://direct.example/carol']),
]);
$results = $delivery->deliver($activity, $actor);
check('16 direct result', $results, ['https://direct.example/carol/inbox' => ['ok' => true, 'status' => 200, 'error' => null]]);

echo "--- 17. delivery: recipients override ---\n";
$recorded = [];

[$modx, $actor, $delivery] = makeDeliveryEnv([jsonResponse(remoteActorDoc(['public' => $fakePem], 'https://direct.example/dave', 'https://direct.example/dave/inbox')), new Response(204)], $recorded, $aliceKeys);
$results = $delivery->deliver(makeActivityRow(['actor' => 1]), $actor, null, ['https://direct.example/dave']);
check('17 recipients override result', $results, ['https://direct.example/dave/inbox' => ['ok' => true, 'status' => 204, 'error' => null]]);

echo "--- 18. delivery: 500 and timeout both logged as failures ---\n";
$recorded = [];

[$modx, $actor, $delivery] = makeDeliveryEnv([
    jsonResponse(remoteActorDoc(['public' => $fakePem], 'https://a.test/u1', 'https://a.test/u1/inbox')),
    jsonResponse(remoteActorDoc(['public' => $fakePem], 'https://b.test/u2', 'https://b.test/u2/inbox')),
    new Response(500),
    new ConnectException('cURL error 28: Connection timed out after 10000 milliseconds', new Request('POST', 'https://b.test/u2/inbox')),
], $recorded, $aliceKeys);
addFollowerRow($modx, 1, 'https://a.test/u1');
addFollowerRow($modx, 1, 'https://b.test/u2');
$results = $delivery->deliver(makeActivityRow(['actor' => 1]), $actor);
check('18 500 failure', $results['https://a.test/u1/inbox'], ['ok' => false, 'status' => 500, 'error' => 'HTTP status 500']);
check('18 timeout failure', $results['https://b.test/u2/inbox'], ['ok' => false, 'status' => null, 'error' => 'cURL error 28: Connection timed out after 10000 milliseconds']);
check('18 no retries (2 POSTs only)', count(postsOf($recorded)), 2);
check('18 WARN logged for 500', count(array_filter($modx->logs, fn($l) => $l[0] === modX::LOG_LEVEL_WARN && str_contains($l[1], 'https://a.test/u1/inbox'))), 1);

echo "--- 19. delivery: no followers, no HTTP ---\n";
$recorded = [];

[$modx, $actor, $delivery] = makeDeliveryEnv([], $recorded, $aliceKeys);
$results = $delivery->deliver(makeActivityRow(['actor' => 1]), $actor);
check('19 empty result', $results, []);
check('19 no HTTP', $recorded, []);

echo "--- 20. delivery: budget exceeded skips remaining POSTs ---\n";
$recorded = [];

[$modx, $actor, $delivery] = makeDeliveryEnv([
    jsonResponse(remoteActorDoc(['public' => $fakePem], 'https://a.test/u1', 'https://a.test/u1/inbox')),
    jsonResponse(remoteActorDoc(['public' => $fakePem], 'https://b.test/u2', 'https://b.test/u2/inbox')),
], $recorded, $aliceKeys, ['budget' => -1.0]);
addFollowerRow($modx, 1, 'https://a.test/u1');
addFollowerRow($modx, 1, 'https://b.test/u2');
$results = $delivery->deliver(makeActivityRow(['actor' => 1]), $actor);
check('20 both skipped', $results, [
    'https://a.test/u1/inbox' => ['ok' => false, 'status' => null, 'error' => 'delivery budget exceeded'],
    'https://b.test/u2/inbox' => ['ok' => false, 'status' => null, 'error' => 'delivery budget exceeded'],
]);
check('20 no POSTs', count(postsOf($recorded)), 0);
check('20 budget WARN logged', count(array_filter($modx->logs, fn($l) => $l[0] === modX::LOG_LEVEL_WARN && str_contains($l[1], 'delivery budget exceeded'))), 1);

echo "--- 21. delivery: key generation impossible ---\n";
$recorded = [];

$modx = new FakeModx();
$modx->config = ['site_url' => 'https://social.mysite.tld/'];
$actor = new BrokenKeyActor(['id' => 1, 'username' => 'alice']);
$actor->modx = $modx;
$delivery = new Delivery($modx, makeClient([], $recorded));
$results = $delivery->deliver(makeActivityRow(['actor' => 1]), $actor);
check('21 global failure entry', $results, [OWNER => ['ok' => false, 'status' => null, 'error' => 'actor private key unavailable']]);
check('21 no HTTP', $recorded, []);
check('21 ERROR logged', count(array_filter($modx->logs, fn($l) => $l[0] === modX::LOG_LEVEL_ERROR && str_contains($l[1], 'keypair'))), 1);

// private key column empty although the keypair "exists"
$recorded2 = [];
$modx2 = new FakeModx();
$modx2->config = ['site_url' => 'https://social.mysite.tld/'];
$actor2 = new EmptyKeyActor(['id' => 1, 'username' => 'alice']);
$actor2->modx = $modx2;
$delivery2 = new Delivery($modx2, makeClient([], $recorded2));
$results2 = $delivery2->deliver(makeActivityRow(['actor' => 1]), $actor2);
check('21 empty privatekey failure', $results2, [OWNER => ['ok' => false, 'status' => null, 'error' => 'actor private key unavailable']]);
check('21 empty privatekey ERROR', count(array_filter($modx2->logs, fn($l) => $l[0] === modX::LOG_LEVEL_ERROR && str_contains($l[1], 'no private key'))), 1);

echo "--- 22. service: deliverActivity delegates and caches the Delivery ---\n";
$recorded = [];

$modx = new FakeModx();
$modx->config = ['site_url' => 'https://social.mysite.tld/'];
$actor = makeActor($modx, $aliceKeys, 'alice', 1);
$svc = makeService($modx);
$ref = new ReflectionProperty(Service::class, 'delivery');
check('22 no followers, no doc override', $svc->deliverActivity(makeActivityRow(['actor' => 1]), $actor), []);
check('22 delivery lazily created', $ref->getValue($svc) instanceof Delivery, true);
check('22 second call still works', $svc->deliverActivity(makeActivityRow(['actor' => 1]), $actor), []);

// injected delivery: results pass through unchanged
$svc2 = makeService($modx);
$svc2Delivery = new Delivery($modx, makeClient([jsonResponse(remoteActorDoc($aliceKeys, 'https://mastodon.test/u1', 'https://mastodon.test/u1/inbox')), new Response(202)], $recorded));
$ref->setValue($svc2, $svc2Delivery);
addFollowerRow($modx, 1, 'https://mastodon.test/u1');
check('22 injected delivery result', $svc2->deliverActivity(makeActivityRow(['actor' => 1]), $actor), ['https://mastodon.test/u1/inbox' => ['ok' => true, 'status' => 202, 'error' => null]]);

echo "--- 23. plugin: delivery attached at the seam ---\n";
$recorded = [];

class RecordingService extends Service
{
    public array $delivered = [];
    public function deliverActivity(Activity $activity, Actor $actor, ?array $activityDoc = null, ?array $recipients = null): array {
        $this->delivered[] = [$activity, $actor];
        return [];
    }
}

class ThrowingDeliveryService extends Service
{
    public function deliverActivity(Activity $activity, Actor $actor, ?array $activityDoc = null, ?array $recipients = null): array {
        throw new RuntimeException('remote inboxes unreachable');
    }
}

// Create/Update/Delete each deliver the just-saved row
$m = freshModx();
$recording = makeServiceInstance(RecordingService::class, $m);
$m->services->items['activitypub'] = $recording;
$resource = makeResource(['createdby' => 2]);
runPluginEvent($m, ['mode' => 'new', 'id' => 42, 'resource' => $resource]);
check('23 Create delivered', count($recording->delivered), 1);
check('23 delivered row is the saved row', $recording->delivered[0][0] === $m->activities[0], true);
check('23 delivered actor is the site actor', $recording->delivered[0][1] === $m->actors[0], true);
runPluginEvent($m, ['mode' => 'upd', 'id' => 42, 'resource' => $resource]);
check('23 Update delivered', $recording->delivered[1][0]->get('action'), 'Update');
$resource->set('deleted', 1);
$m->event->name = 'OnDocFormDelete';
runPluginEvent($m, ['id' => 42, 'resource' => $resource]);
check('23 Delete (tombstone) delivered', $recording->delivered[2][0]->get('action'), 'Delete');
check('23 tombstone type delivered', $recording->delivered[2][0]->get('type'), 'Tombstone');
check('23 three rows saved', count($m->activities), 3);

// never-published doc: no row, no delivery
$m = freshModx();
$recording = makeServiceInstance(RecordingService::class, $m);
$m->services->items['activitypub'] = $recording;
runPluginEvent($m, ['mode' => 'new', 'id' => 42, 'resource' => makeResource(['published' => 0, 'createdby' => 2])]);
check('23 no delivery without a row', count($recording->delivered), 0);

// a throwing Delivery must not abort the save
$m = freshModx();
$m->services->items['activitypub'] = makeServiceInstance(ThrowingDeliveryService::class, $m);
runPluginEvent($m, ['mode' => 'new', 'id' => 42, 'resource' => makeResource(['createdby' => 2])]);
check('23 row saved despite delivery crash', count($m->activities), 1);
check('23 delivery ERROR logged', count(array_filter($m->logs, fn($l) => $l[0] === modX::LOG_LEVEL_ERROR && str_contains($l[1], 'unable to deliver'))), 1);

// real end-to-end: plugin -> service -> Delivery -> signed POST
$m = freshModx();
$endToEnd = makeService($m);
$m->services->items['activitypub'] = $endToEnd;
$siteActor = $endToEnd->ensureSiteActor();
addFollowerRow($m, (int)$siteActor->get('id'), 'https://mastodon.test/u9');
$e2eDelivery = new Delivery($m, makeClient([jsonResponse(remoteActorDoc($bobKeys, 'https://mastodon.test/u9', 'https://mastodon.test/u9/inbox')), new Response(202)], $recorded));
$ref->setValue($endToEnd, $e2eDelivery);
runPluginEvent($m, ['mode' => 'new', 'id' => 42, 'resource' => makeResource(['createdby' => 2])]);
check('23 e2e row saved', count($m->activities), 1);
$e2ePosts = postsOf($recorded);
check('23 e2e one POST', count($e2ePosts), 1);
check('23 e2e POST to follower inbox', (string)$e2ePosts[0]->getUri(), 'https://mastodon.test/u9/inbox');
$e2ePayload = json_decode((string)$e2ePosts[0]->getBody(), true);
check('23 e2e payload activity', [$e2ePayload['type'], $e2ePayload['actor']], ['Create', 'https://social.mysite.tld/activitypub/users/test-site']);
check('23 e2e payload signed', (new MessageVerifier())->verify($e2ePosts[0], $m->actors[0]->get('publickey')), true);

echo "--- 24. Posts/Post refactor: buildObject equals the old inline logic ---\n";
$recorded = [];

function oldPostObject(FakeActivity $activity, string $owner, FakeModx $modx, FakeResource $resource): array {
    if ($resource->get('published') && !$resource->get('deleted')) {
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
    return $object;
}

$scenarios = [
    'published Create' => [makeActivityRow(['action' => 'Create'], makeResource()), makeResource()],
    'published Update' => [makeActivityRow(['action' => 'Update'], makeResource()), makeResource()],
    'published, cultureKey' => [makeActivityRow(['action' => 'Create'], makeResource()), makeResource(), ['cultureKey' => 'de']],
    'resource unpublished (tombstone)' => [makeActivityRow(['action' => 'Update'], makeResource(['published' => 0])), makeResource(['published' => 0])],
    'resource deleted (tombstone)' => [makeActivityRow(['action' => 'Update'], makeResource(['deleted' => 1])), makeResource(['deleted' => 1])],
];
foreach ($scenarios as $label => [$row, $resource24, $config]) {
    $m24 = new FakeModx();
    $m24->config = $config ?? [];
    $new = (new ActivityBuilder($m24))->buildObject($row, OWNER);
    // Phase 4b added the reply/like/share collections to a published object
    $old = oldPostObject($row, OWNER, $m24, $resource24);
    $collections = [];
    foreach (['replies', 'likes', 'shares'] as $collection) {
        $collections[$collection] = $new[$collection] ?? null;
        unset($new[$collection]);
    }
    check('24 ' . $label, $new, $old);
    if (isset($old['content'])) {
        foreach (['replies', 'likes', 'shares'] as $collection) {
            check('24 ' . $label . ' ' . $collection, $collections[$collection], [
                'type' => 'Collection',
                'totalItems' => 0,
                'first' => OWNER . '/posts/7/' . $collection,
            ]);
        }
    } else {
        check('24 ' . $label . ' no collections on a tombstone', array_values(array_filter($collections)), []);
    }
}

echo $fail === 0 ? "\nALL CHECKS PASSED\n" : "\n{$fail} CHECK(S) FAILED\n";
exit($fail === 0 ? 0 : 1);

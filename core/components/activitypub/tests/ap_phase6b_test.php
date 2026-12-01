<?php
// Phase 6b harness: mention and hashtag parsing out of outbound content
// (Mention/Hashtag tags, linked HTML, cc addressing) and the
// activitypub.blocklist enforcement at the inbox and in delivery.
// Pattern follows ap_phase4c_test.php; the mention-free builder output is
// asserted byte-identical against the pre-6b shape.
require __DIR__ . '/../vendor/autoload.php';

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use MatDave\ActivityPub\Api\Configuration;
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Inbox;
use MatDave\ActivityPub\Model\Activity;
use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Model\Follower;
use MatDave\ActivityPub\Model\Inbound;
use MatDave\ActivityPub\Utils\ActivityBuilder;
use MatDave\ActivityPub\Utils\Blocklist;
use MatDave\ActivityPub\Utils\Mentions;
use MatDave\ActivityPub\Utils\Signatures\MessageSigner;
use MODX\Revolution\modResource;
use MODX\Revolution\modX;
use phpseclib3\Crypt\RSA;

const OWNER = 'https://social.mysite.tld/activitypub/users/alice';
const POST7 = OWNER . '/posts/7';
const INBOX_URL = 'https://social.mysite.tld/activitypub/users/alice/inbox';
const BOB_URI = 'https://remote.example/users/bob';
const TRUDY_URI = 'https://evil.test/users/trudy';
const EVIL_BLOCKLIST = "evil.test\nspam.example";

// ---------- keys (real phpseclib) ----------

function makeKey(): array {
    $key = RSA::createKey(2048)->withHash('sha256');
    return ['private' => (string)$key, 'public' => (string)$key->getPublicKey()];
}
$aliceKeys = makeKey();
$bobKeys = makeKey();
$trudyKeys = makeKey();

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
    public array $data;
    public function __construct(array $data = []) { $this->data = $data; }
    public function set($k, $v = null, $vType = '') { $this->data[$k] = $v; return $this; }
    public function get($k, $format = null, $formatTemplate = null) { return $this->data[$k] ?? null; }
    public function save($cacheFlag = null) { return true; }
}

class FakeInbound extends Inbound
{
    public FakeModx $modx;
    public array $data = ['actor' => '', 'type' => '', 'remoteid' => null, 'target' => null, 'resource' => null, 'payload' => '', 'createdon' => 0];
    public function __construct(array $data = []) { $this->data = $data + $this->data; }
    public function set($k, $v = null, $vType = '') { $this->data[$k] = $v; return $this; }
    public function get($k, $format = null, $formatTemplate = null) { return $this->data[$k] ?? null; }
    public function save($cacheFlag = null) {
        if (!isset($this->data['id'])) $this->data['id'] = 500 + count($this->modx->inbounds);
        $this->modx->inbounds[] = $this;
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
    public function getOne($alias, $criteria = null, $cacheFlag = true) {
        if ($alias !== 'Resource') {
            return null;
        }
        return $this->modx->resources[(int)$this->get('resource')] ?? null;
    }
    public function formatTime(string $date): string { return 'ISO(' . $date . ')'; }
    public function parseContent(): string { return $this->data['_content'] ?? 'CONTENT-' . $this->get('resource'); }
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
    public function sortby($column, $direction = 'ASC') { return $this; }
    public function limit($limit, $offset = 0) { return $this; }
    public function select($columns) { return $this; }
    public function groupby($column, $direction = '') { return $this; }

    private static function matchRows(array $rows, $criteria): array {
        if (is_array($criteria)) {
            return array_values(array_filter($rows, fn($row) => !array_diff_assoc(
                array_map(fn($v) => (string)$v, $criteria),
                array_map(fn($v) => (string)$row->get($v), array_keys($criteria))
            )));
        }
        return array_values($rows);
    }

    /** The grouped count query of the collections, over the stored inbounds. */
    public function prepare($bindings = [], $byValue = true, $cacheFlag = null) {
        $rows = self::matchRows($this->modx->inbounds, ['actor' => 0]);
        $this->stmt = new FakeStatement();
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
    public function newQuery($class, $criteria = null, $cacheFlag = true) { return new FakeQuery($this); }
    public function getCount($className, $criteria = null) {
        if (is_a((string)$className, Inbound::class, true)) {
            return count(self::matchRows($this->inbounds, $criteria));
        }
        if (is_a((string)$className, Follower::class, true)) {
            return count(self::matchRows($this->followers, $criteria));
        }
        return 0;
    }
    public function getObject($className, $criteria = null, $cacheFlag = true) {
        $rows = match (true) {
            is_a((string)$className, Inbound::class, true) => $this->inbounds,
            is_a((string)$className, Follower::class, true) => $this->followers,
            is_a((string)$className, Activity::class, true) => $this->activities,
            is_a((string)$className, modResource::class, true) => array_values($this->resources),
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
            is_a((string)$className, Actor::class, true) => $this->actors,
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

    private static function matchRows(array $rows, $criteria): array {
        if ($criteria instanceof FakeQuery) {
            return array_values($rows);
        }
        if (is_array($criteria)) {
            return array_values(array_filter($rows, function ($row) use ($criteria) {
                foreach ($criteria as $key => $value) {
                    if ($row->get($key) != $value) return false;
                }
                return true;
            }));
        }
        return array_values($rows);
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

function webfingerResponse(array $links = []): Response {
    return new Response(200, ['Content-Type' => 'application/jrd+json'], json_encode([
        'subject' => 'acct:bob@remote.example',
        'links' => $links,
    ]));
}

const SELF_LINK = ['rel' => 'self', 'type' => 'application/activity+json', 'href' => BOB_URI];

function remoteActorDoc(array $keys, string $uri, string $inbox): array {
    return [
        '@context' => 'https://www.w3.org/ns/activitystreams',
        'id' => $uri,
        'type' => 'Person',
        'inbox' => $inbox,
        'publicKey' => ['id' => $uri . '#main-key', 'owner' => $uri, 'publicKeyPem' => $keys['public']],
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

function plainInboxRequest(array $activity): ServerRequest {
    $request = new ServerRequest('POST', INBOX_URL, ['Content-Type' => 'application/activity+json'], json_encode($activity));
    return $request->withParsedBody($activity)->withAttribute('alias', 'alice');
}

function bodyOf($response): array {
    return json_decode((string)$response->getBody(), true);
}

function makeActor(FakeModx $modx, array $keys, string $username, int $id): FakeActor {
    $actor = new FakeActor(['id' => $id, 'username' => $username, 'privatekey' => $keys['private'], 'publickey' => $keys['public'], 'manuallyApprovesFollowers' => 0]);
    $actor->modx = $modx;
    return $actor;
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

function addFollowerRow(FakeModx $modx, int $actorId, string $user): FakeFollower {
    $row = new FakeFollower(['actor' => $actorId, 'user' => $user, 'approved' => 1, 'createdon' => 100]);
    $row->modx = $modx;
    $modx->followers[] = $row;
    return $row;
}

/** Fresh builder environment: alice publishes post 7 on resource 42. */
function makeBuilderEnv(string $blocklist = '') {
    $modx = new FakeModx();
    $modx->config = ['site_url' => 'https://social.mysite.tld/'];
    if ($blocklist !== '') {
        $modx->config[Blocklist::SETTING] = $blocklist;
    }
    $modx->fakeCache = new FakeCacheManager();
    $modx->cacheManager = $modx->fakeCache;
    $modx->actors[] = makeActor($modx, $GLOBALS['aliceKeys'], 'alice', 1);
    $modx->actors[] = makeActor($modx, $GLOBALS['aliceKeys'], 'carol', 2);
    addActivityRow($modx, ['id' => 7, 'action' => 'Create', 'type' => 'Note', 'resource' => 42, 'actor' => 1, 'public' => 1, 'createdon' => 500]);
    addResourceRow($modx, 42);
    return $modx;
}

function makeInboxEnv(array $responses, array &$recorded, string $blocklist = ''): array {
    $modx = new FakeModx();
    $modx->config = ['site_url' => 'https://social.mysite.tld/'];
    if ($blocklist !== '') {
        $modx->config[Blocklist::SETTING] = $blocklist;
    }
    $modx->fakeCache = new FakeCacheManager();
    $modx->cacheManager = $modx->fakeCache;
    $modx->actors[] = makeActor($modx, $GLOBALS['aliceKeys'], 'alice', 1);
    addActivityRow($modx, ['id' => 7, 'action' => 'Create', 'type' => 'Note', 'resource' => 42, 'actor' => 1, 'public' => 1, 'createdon' => 500]);
    addResourceRow($modx, 42);
    $config = new Configuration(['base_path_manage' => '/activitypub']);
    $inbox = new Inbox($modx, new FakeFactory(), $config, makeClient($responses, $recorded), new HttpFactory());
    return [$modx, $inbox];
}

function makeDeliveryEnv(array $responses, array &$recorded, string $blocklist = ''): array {
    $modx = new FakeModx();
    $modx->config = ['site_url' => 'https://social.mysite.tld/'];
    if ($blocklist !== '') {
        $modx->config[Blocklist::SETTING] = $blocklist;
    }
    $modx->fakeCache = new FakeCacheManager();
    $modx->cacheManager = $modx->fakeCache;
    $actor = makeActor($modx, $GLOBALS['aliceKeys'], 'alice', 1);
    $modx->actors[] = $actor;
    addActivityRow($modx, ['id' => 7, 'action' => 'Create', 'type' => 'Note', 'resource' => 42, 'actor' => 1, 'public' => 1, 'createdon' => 500]);
    addResourceRow($modx, 42);
    $delivery = new \MatDave\ActivityPub\Utils\Delivery($modx, makeClient($responses, $recorded));
    return [$modx, $actor, $delivery];
}

function postsOf(array $recorded): array {
    return array_values(array_filter($recorded, fn($r) => $r->getMethod() === 'POST'));
}

function infoLogs(FakeModx $modx): array {
    return array_values(array_map(fn($l) => $l[1], array_filter($modx->logs, fn($l) => $l[0] === modX::LOG_LEVEL_INFO)));
}

/** The builder output for a plain row exactly as it looked before Phase 6b. */
function referenceBuild(FakeActivity $activity, string $owner, FakeModx $modx): array {
    $status = [
        'id' => $owner . '/posts/' . $activity->id . '/activity',
        'type' => $activity->get('action'),
        'actor' => $owner,
        'published' => $activity->formatTime($activity->get('createdon')),
        'to' => ['https://www.w3.org/ns/activitystreams#Public'],
        'cc' => [$owner . '/followers'],
    ];
    if ($activity->get('resource')) {
        $resource = $activity->getOne('Resource');
        if (!empty($resource) && $resource->get('published') && !$resource->get('deleted')) {
            $noteDate = ($activity->get('action') == 'Create') ?
                $resource->get('publishedon') :
                $resource->get('editedon');
            $lang = $modx->getOption('cultureKey', [], '');
            $content = $activity->parseContent();
            $object = [
                'id' => $owner . '/posts/' . $activity->get('id'),
                'type' => $activity->get('type'),
                'url' => $modx->makeUrl($activity->get('resource'), $resource->context_key, '', 'full'),
                'name' => $resource->get('pagetitle'),
                'summary' => $resource->get('description'),
                'content' => $content,
                'published' => $activity->formatTime($noteDate),
                'sensitive' => $activity->get('sensitive'),
            ];
            if ($lang) {
                $object['contentMap'] = [$lang => $content];
            }
            if (in_array($activity->get('action'), ['Create', 'Update'], true)) {
                foreach (['replies', 'likes', 'shares'] as $collection) {
                    $object[$collection] = [
                        'type' => 'Collection',
                        'totalItems' => 0,
                        'first' => $owner . '/posts/' . $activity->get('id') . '/' . $collection,
                    ];
                }
            }
        } else {
            $object = [
                'id' => $owner . '/posts/' . $activity->get('id'),
                'type' => $activity->get('type'),
                'published' => $activity->formatTime($activity->get('createdon')),
            ];
        }
        $status['object'] = $object;
    }
    return $status;
}

// =====================================================================
echo "--- 1. blocklist: parsing and matching ---\n";

$modx = new FakeModx();
$modx->config = ['site_url' => 'https://social.mysite.tld/'];
$blocklist = new Blocklist($modx);

$modx->config[Blocklist::SETTING] = "evil.test\nspam.example, https://blockme.test/path";
check('1.1 exact host matches', $blocklist->isBlocked('https://evil.test/users/bob'), true);
check('1.2 subdomain matches', $blocklist->isBlocked('https://sub.evil.test/users/bob'), true);
check('1.3 deep subdomain matches', $blocklist->isBlocked('https://a.b.evil.test/x'), true);
check('1.4 notevil.test does not match', $blocklist->isBlocked('https://notevil.test/users/bob'), false);
check('1.5 eviltests.test does not match', $blocklist->isBlocked('https://eviltests.test/users/bob'), false);
check('1.6 second entry matches', $blocklist->isBlocked('https://spam.example/inbox'), true);
check('1.7 entry with scheme and path matches', $blocklist->isBlocked('https://blockme.test/inbox'), true);
check('1.8 unlisted host passes', $blocklist->isBlocked('https://remote.example/users/bob'), false);
check('1.9 a uri without a host is never blocked', $blocklist->isBlocked('/activitypub/users/alice'), false);
check('1.10 port is ignored', $blocklist->isBlocked('https://evil.test:8443/inbox'), true);

$modx->config[Blocklist::SETTING] = '@evil.test, @mara@handle.test, EVIL2.TEST';
check('1.11 @host entry', $blocklist->isBlocked('https://evil.test/users/bob'), true);
check('1.12 @user@host entry', $blocklist->isBlocked('https://mara.handle.test/users/mara'), true);
check('1.13 case-insensitive entry and host', $blocklist->isBlocked('https://Sub.Evil2.Test/x'), true);
check('1.14 an @user@host entry blocks the whole host', $blocklist->isBlocked('https://handle.test/users/other'), true);

$modx->config[Blocklist::SETTING] = '';
check('1.15 empty setting blocks nothing', $blocklist->isBlocked('https://evil.test/users/bob'), false);

// the setting is re-read on every call: a changed value takes effect at once
$modx->config[Blocklist::SETTING] = 'first.test';
check('1.16 setting change picked up (blocked)', $blocklist->isBlocked('https://first.test/x'), true);
$modx->config[Blocklist::SETTING] = 'second.test';
check('1.17 setting change picked up (old host free)', $blocklist->isBlocked('https://first.test/x'), false);
check('1.18 setting change picked up (new host blocked)', $blocklist->isBlocked('https://second.test/x'), true);

check('1.19 parse drops junk', Blocklist::parse("evil.test,,  \nnot a host!@, *.wild.test, ok.test/path, trailing.test."), ['evil.test', 'ok.test', 'trailing.test']);

// =====================================================================
echo "--- 2. mentions: remote resolution through webfinger ---\n";

$recorded = [];
$modx = makeBuilderEnv();
$client = makeClient([webfingerResponse([SELF_LINK])], $recorded);
$mentions = new Mentions($modx, $client);
$out = $mentions->process('<p>hello @bob@remote.example</p>', 'https://social.mysite.tld/');
check('2.1 the mention is linked', $out['content'], '<p>hello <a href="' . BOB_URI . '" class="u-url mention">@<span>bob</span></a></p>');
check('2.2 the mention tag shape', $out['tags'], [['type' => 'Mention', 'href' => BOB_URI, 'name' => '@bob@remote.example']]);
check('2.3 the actor joins cc', $out['cc'], [BOB_URI]);
check('2.4 exactly one http call', count($recorded), 1);
check('2.5 it is the webfinger lookup', (string)$recorded[0]->getUri(), 'https://remote.example/.well-known/webfinger?resource=acct:bob@remote.example');
check('2.6 webfinger accept header', $recorded[0]->getHeaderLine('Accept'), 'application/jrd+json');
check('2.7 no actor document fetch', (string)$recorded[0]->getMethod(), 'GET');

// the resolved handle is cached: a second look needs no http and stays deduped
$recorded2 = [];
$mentions2 = new Mentions($modx, makeClient([], $recorded2));
$out2 = $mentions2->process('<p>@bob@remote.example and @bob@remote.example</p>', 'https://social.mysite.tld/');
check('2.8 both handles linked', $out2['content'], '<p><a href="' . BOB_URI . '" class="u-url mention">@<span>bob</span></a> and <a href="' . BOB_URI . '" class="u-url mention">@<span>bob</span></a></p>');
check('2.9 one tag for both handles', $out2['tags'], [['type' => 'Mention', 'href' => BOB_URI, 'name' => '@bob@remote.example']]);
check('2.10 one cc entry', $out2['cc'], [BOB_URI]);
check('2.11 the cache served the second lookup', count($recorded2), 0);

// a webfinger hit without an activity+json self link does not resolve
$recorded = [];
$modx2 = makeBuilderEnv();
$mentions3 = new Mentions($modx2, makeClient([webfingerResponse([['rel' => 'http://webfinger.net/rel/profile-page', 'type' => 'text/html', 'href' => 'https://remote.example/@bob']])], $recorded));
$out3 = $mentions3->process('<p>hey @bob@remote.example</p>', 'https://social.mysite.tld/');
check('2.12 no self link leaves the text', $out3['content'], '<p>hey @bob@remote.example</p>');
check('2.13 no tag', $out3['tags'], []);
check('2.14 no cc', $out3['cc'], []);
check('2.15 the miss is INFO logged', count(array_filter(infoLogs($modx2), fn($m) => str_contains($m, 'webfinger lookup of bob@remote.example'))), 1);

echo "--- 3. mentions: local resolution ---\n";

$recorded = [];
$modx = makeBuilderEnv();
$mentions = new Mentions($modx, makeClient([], $recorded));
$out = $mentions->process('<p>ping @Carol</p>', 'https://social.mysite.tld/');
check('3.1 the local mention is linked to the actor uri', $out['content'], '<p>ping <a href="https://social.mysite.tld/activitypub/users/carol" class="u-url mention">@<span>Carol</span></a></p>');
check('3.2 the tag name carries the site host', $out['tags'], [['type' => 'Mention', 'href' => 'https://social.mysite.tld/activitypub/users/carol', 'name' => '@Carol@social.mysite.tld']]);
check('3.3 the local actor joins cc', $out['cc'], ['https://social.mysite.tld/activitypub/users/carol']);
check('3.4 local mentions cost no http', count($recorded), 0);

$out = $mentions->process('<p>yo @nobody</p>', 'https://social.mysite.tld/');
check('3.5 an unknown local handle stays plain', $out['content'], '<p>yo @nobody</p>');
check('3.6 no tag, no cc', [$out['tags'], $out['cc']], [[], []]);
check('3.7 the miss is INFO logged', count(array_filter(infoLogs($modx), fn($m) => str_contains($m, '@nobody does not name a local actor'))), 1);

echo "--- 4. mentions: text that must never match ---\n";

$modx = makeBuilderEnv();
$mentions = new Mentions($modx, makeClient([], $recorded));
$safe = [
    'an email' => '<p>mail bob@example.com now</p>',
    'an email with dots' => '<p>(bob.smith@example.com)</p>',
    'a handle inside a url' => '<p>see https://mastodon.social/@bob@remote.example/123 ok</p>',
    'a handle in an attribute' => '<a href="https://x.test/@bob">profile</a>',
    'a handle inside a link text' => '<a href="https://x.test/">hi @bob@remote.example</a>',
    'a tag in an attribute' => '<img alt="#tag here" src="x.png">',
    'an entity hash' => '<p>&#35;tag</p>',
    'a one-char tag' => '<p>no #a match</p>',
    'a tag after alnum' => '<p>foo#bar</p>',
    'c sharp' => '<p>I write C# code</p>',
    'a tag inside a url' => '<p>open https://social.mysite.tld/#frag here</p>',
    'a tag in a url query' => '<p>https://social.mysite.tld/?p=1#frag</p>',
];
foreach ($safe as $label => $html) {
    $out = $mentions->process($html, 'https://social.mysite.tld/');
    check('4 ' . $label, $out['content'], $html);
    check('4 ' . $label . ' (no tags)', $out['tags'], []);
}
check('4 no http for any of them', count($recorded), 0);

echo "--- 5. mentions: hashtags ---\n";

$modx = makeBuilderEnv();
$mentions = new Mentions($modx, makeClient([], $recorded));
$out = $mentions->process('<p>great #café day</p>', 'https://social.mysite.tld/');
check('5.1 the tag is linked', $out['content'], '<p>great <a href="https://social.mysite.tld?tag=caf%C3%A9" class="hashtag" rel="tag">#<span>café</span></a> day</p>');
check('5.2 the hashtag tag shape', $out['tags'], [['type' => 'Hashtag', 'name' => '#café', 'href' => 'https://social.mysite.tld?tag=café']]);
check('5.3 hashtags never touch cc', $out['cc'], []);

$out = $mentions->process('#start and mid #sentence and (#paren) and #snake_case, #two#words', 'https://social.mysite.tld/');
check('5.4 the tags of the boundaries', $out['tags'], [
    ['type' => 'Hashtag', 'name' => '#start', 'href' => 'https://social.mysite.tld?tag=start'],
    ['type' => 'Hashtag', 'name' => '#sentence', 'href' => 'https://social.mysite.tld?tag=sentence'],
    ['type' => 'Hashtag', 'name' => '#paren', 'href' => 'https://social.mysite.tld?tag=paren'],
    ['type' => 'Hashtag', 'name' => '#snake_case', 'href' => 'https://social.mysite.tld?tag=snake_case'],
    ['type' => 'Hashtag', 'name' => '#two', 'href' => 'https://social.mysite.tld?tag=two'],
]);

$out = $mentions->process('<p>#one and #One and #one</p>', 'https://social.mysite.tld/');
check('5.5 same tag deduped case-insensitively', $out['tags'], [['type' => 'Hashtag', 'name' => '#one', 'href' => 'https://social.mysite.tld?tag=one']]);

$modx = makeBuilderEnv();
$mentions = new Mentions($modx, makeClient([webfingerResponse([SELF_LINK])], $recorded));
$out = $mentions->process('<p>a #one @bob@remote.example #two b</p>', 'https://social.mysite.tld/');
check('5.6 tags keep their order of appearance', array_column($out['tags'], 'name'), ['#one', '@bob@remote.example', '#two']);

echo "--- 6. mentions: the site url argument ---\n";

$modx = makeBuilderEnv();
$mentions = new Mentions($modx, makeClient([], $recorded));
$out = $mentions->process('<p>#tag</p>', fn() => 'https://sub.test/dir/');
check('6.1 a callable site url is used', $out['tags'], [['type' => 'Hashtag', 'name' => '#tag', 'href' => 'https://sub.test/dir?tag=tag']]);
check('6.2 the link keeps the subdirectory', $out['content'], '<p><a href="https://sub.test/dir?tag=tag" class="hashtag" rel="tag">#<span>tag</span></a></p>');

$out = $mentions->process('<p>plain</p>', 'https://social.mysite.tld/');
check('6.3 mention-free html is byte-identical', $out, ['content' => '<p>plain</p>', 'tags' => [], 'cc' => []]);

// =====================================================================
echo "--- 7. builder: mention-free output is byte-identical ---\n";

foreach ([
    'create' => ['action' => 'Create'],
    'update' => ['action' => 'Update'],
] as $label => $data) {
    $modx = makeBuilderEnv();
    $modx->config['cultureKey'] = 'en';
    $row = $modx->activities[0];
    $row->data = $data + $row->data;
    $builder = new ActivityBuilder($modx);
    $new = $builder->buildActivity($row, OWNER);
    $newNoCtx = $new;
    unset($newNoCtx['@context']);
    check('7 ' . $label . ' activity identical to the pre-6b build', $newNoCtx, referenceBuild($row, OWNER, $modx));
    check('7 ' . $label . ' @context is the builder constant', $new['@context'], ActivityBuilder::CONTEXT);
    check('7 ' . $label . ' no tag key on a plain object', array_key_exists('tag', $builder->buildObject($row, OWNER)), false);
}

$modx = makeBuilderEnv();
$row = $modx->activities[0];
$builder = new ActivityBuilder($modx);
$new = $builder->buildActivity($row, OWNER);
$newNoCtx = $new;
unset($newNoCtx['@context']);
check('7 tombstone identical to the pre-6b build', $newNoCtx, referenceBuild($row, OWNER, $modx));
$row->data = ['action' => 'Delete', 'type' => 'Tombstone'] + $row->data;
$modx->resources[42]->data['published'] = 0;
$new = $builder->buildActivity($row, OWNER);
$newNoCtx = $new;
unset($newNoCtx['@context']);
check('7 tombstone object identical to the pre-6b build', $newNoCtx, referenceBuild($row, OWNER, $modx));

// stored addressing still decodes the same way
$modx = makeBuilderEnv();
$row = $modx->activities[0];
$row->set('to', json_encode(['https://remote.example/bob']));
$row->set('cc', json_encode(['https://remote.example/bob/followers', 'https://www.w3.org/ns/activitystreams#Public']));
$builder = new ActivityBuilder($modx);
check('7 stored to kept', $builder->buildActivity($row, OWNER)['to'], ['https://remote.example/bob']);
check('7 stored cc kept', $builder->buildActivity($row, OWNER)['cc'], ['https://remote.example/bob/followers', 'https://www.w3.org/ns/activitystreams#Public']);

echo "--- 8. builder: a mention row ---\n";

$recorded = [];
$modx = makeBuilderEnv();
$row = $modx->activities[0];
$row->data['_content'] = '<p>hello @bob@remote.example</p>';
$builder = new ActivityBuilder($modx, null, new Mentions($modx, makeClient([webfingerResponse([SELF_LINK])], $recorded)));
$doc = $builder->buildActivity($row, OWNER);
check('8.1 the object content is linked', $doc['object']['content'], '<p>hello <a href="' . BOB_URI . '" class="u-url mention">@<span>bob</span></a></p>');
check('8.2 the object carries the tag', $doc['object']['tag'], [['type' => 'Mention', 'href' => BOB_URI, 'name' => '@bob@remote.example']]);
check('8.3 the mention target joins the stored cc', $doc['cc'], [OWNER . '/followers', BOB_URI]);
check('8.4 the stored to is untouched', $doc['to'], ['https://www.w3.org/ns/activitystreams#Public']);
check('8.5 one webfinger call per build', count($recorded), 1);
check('8.6 the object keeps its field order', array_slice(array_keys($doc['object']), 0, 8), ['id', 'type', 'url', 'name', 'summary', 'content', 'published', 'sensitive']);
check('8.7 the tag is the last object key', array_slice(array_keys($doc['object']), -1), ['tag']);

// a second build of the same row is stable (outbox item == posts/activity)
$doc2 = $builder->buildActivity($row, OWNER);
check('8.8 a repeated build is stable', $doc2, $doc);

echo "--- 9. builder: cc merge with stored values ---\n";

$recorded = [];
$modx = makeBuilderEnv();
$row = $modx->activities[0];
$row->data['_content'] = '<p>hello @bob@remote.example</p>';
$row->set('cc', json_encode([BOB_URI]));
$builder = new ActivityBuilder($modx, null, new Mentions($modx, makeClient([webfingerResponse([SELF_LINK])], $recorded)));
check('9.1 an already stored target is not duplicated', $builder->buildActivity($row, OWNER)['cc'], [BOB_URI]);

$modx = makeBuilderEnv();
$row = $modx->activities[0];
$row->data['_content'] = '<p>hello @bob@remote.example</p>';
$row->set('cc', json_encode(['https://direct.example/carol', OWNER . '/followers']));
$builder = new ActivityBuilder($modx, null, new Mentions($modx, makeClient([webfingerResponse([SELF_LINK])], $recorded)));
check('9.2 the mention is appended after the stored values', $builder->buildActivity($row, OWNER)['cc'], ['https://direct.example/carol', OWNER . '/followers', BOB_URI]);

echo "--- 10. builder: contentMap, hashtags and a mixed row ---\n";

$modx = makeBuilderEnv();
$modx->config['cultureKey'] = 'en';
$row = $modx->activities[0];
$row->data['_content'] = '<p>great #café day</p>';
$builder = new ActivityBuilder($modx, null, new Mentions($modx, makeClient([], $recorded)));
$doc = $builder->buildActivity($row, OWNER);
check('10.1 contentMap carries the linked content', $doc['object']['contentMap'], ['en' => '<p>great <a href="https://social.mysite.tld?tag=caf%C3%A9" class="hashtag" rel="tag">#<span>café</span></a> day</p>']);
check('10.2 the hashtag tag on the object', $doc['object']['tag'], [['type' => 'Hashtag', 'name' => '#café', 'href' => 'https://social.mysite.tld?tag=café']]);
check('10.3 hashtags do not change cc', $doc['cc'], [OWNER . '/followers']);

$modx = makeBuilderEnv();
$row = $modx->activities[0];
$row->data['_content'] = '<p>hi @bob@remote.example #tag</p>';
$builder = new ActivityBuilder($modx, null, new Mentions($modx, makeClient([webfingerResponse([SELF_LINK])], $recorded)));
$doc = $builder->buildActivity($row, OWNER);
check('10.4 tags in order of appearance', $doc['object']['tag'], [
    ['type' => 'Mention', 'href' => BOB_URI, 'name' => '@bob@remote.example'],
    ['type' => 'Hashtag', 'name' => '#tag', 'href' => 'https://social.mysite.tld?tag=tag'],
]);
check('10.5 the mixed cc', $doc['cc'], [OWNER . '/followers', BOB_URI]);

echo "--- 11. inbox: blocked hosts are refused before any http ---\n";

$recorded = [];
[$modx, $inbox] = makeInboxEnv([], $recorded, EVIL_BLOCKLIST);
$resp = $inbox->post(plainInboxRequest([
    '@context' => 'https://www.w3.org/ns/activitystreams',
    'id' => TRUDY_URI . '#likes/1',
    'type' => 'Like',
    'actor' => TRUDY_URI,
    'object' => POST7,
]));
check('11.1 the unsigned blocked request is a 403', $resp->getStatusCode(), 403);
$body = bodyOf($resp);
check('11.2 the body names the block', [$body['success'] ?? null, $body['error'] ?? null], [false, 'Blocked']);
check('11.3 zero http for the blocked actor', count($recorded), 0);
check('11.4 the refusal is WARN logged', count(array_filter($modx->logs, fn($l) => $l[0] === modX::LOG_LEVEL_WARN && str_contains($l[1], 'blocked actor'))), 1);

// even a perfectly signed activity from a blocked host never reaches the key fetch
$recorded = [];
[$modx, $inbox] = makeInboxEnv([], $recorded, EVIL_BLOCKLIST);
$resp = $inbox->post(signedInboxRequest(INBOX_URL, [
    '@context' => 'https://www.w3.org/ns/activitystreams',
    'id' => TRUDY_URI . '#likes/2',
    'type' => 'Like',
    'actor' => TRUDY_URI,
    'object' => POST7,
], TRUDY_URI . '#main-key', $trudyKeys['private']));
check('11.5 the signed blocked request is a 403', $resp->getStatusCode(), 403);
check('11.6 the body names the block', [bodyOf($resp)['success'] ?? null, bodyOf($resp)['error'] ?? null], [false, 'Blocked']);
check('11.7 zero http although the signature is valid', count($recorded), 0);

// the rest of the status matrix is untouched
$recorded = [];
[$modx, $inbox] = makeInboxEnv([], $recorded);
$resp = $inbox->post(plainInboxRequest(['type' => 'Like', 'actor' => TRUDY_URI, 'object' => POST7]));
check('11.8 without a blocklist an unsigned request is a 401', $resp->getStatusCode(), 401);

$recorded = [];
[$modx, $inbox] = makeInboxEnv([jsonResponse(remoteActorDoc($bobKeys, BOB_URI, BOB_URI . '/inbox'))], $recorded);
$resp = $inbox->post(signedInboxRequest(INBOX_URL, [
    '@context' => 'https://www.w3.org/ns/activitystreams',
    'id' => BOB_URI . '#likes/1',
    'type' => 'Like',
    'actor' => BOB_URI,
    'object' => POST7,
], BOB_URI . '#main-key', $bobKeys['private']));
check('11.9 an allowed actor is still accepted', $resp->getStatusCode(), 202);
check('11.10 the like is stored', count($modx->inbounds), 1);

$recorded = [];
[$modx, $inbox] = makeInboxEnv([], $recorded, '');
$resp = $inbox->post(signedInboxRequest(INBOX_URL, [
    '@context' => 'https://www.w3.org/ns/activitystreams',
    'id' => TRUDY_URI . '#likes/3',
    'type' => 'Like',
    'actor' => TRUDY_URI,
    'object' => POST7,
], TRUDY_URI . '#main-key', $trudyKeys['private']));
check('11.11 an empty blocklist never blocks', $resp->getStatusCode(), 401);
check('11.12 the flow proceeds to the key fetch', (string)$recorded[0]->getUri(), TRUDY_URI);

echo "--- 12. delivery: blocked recipients are skipped ---\n";

$recorded = [];
[$modx, $actor, $delivery] = makeDeliveryEnv([
    jsonResponse(remoteActorDoc($bobKeys, BOB_URI, BOB_URI . '/inbox')),
    new Response(202),
], $recorded, EVIL_BLOCKLIST);
addFollowerRow($modx, 1, BOB_URI);
addFollowerRow($modx, 1, TRUDY_URI);
$results = $delivery->deliver($modx->activities[0], $actor);
check('12.1 only the allowed inbox is posted to', array_keys($results), [BOB_URI . '/inbox']);
check('12.2 the post succeeded', $results[BOB_URI . '/inbox'], ['ok' => true, 'status' => 202, 'error' => null]);
check('12.3 no request reached the blocked host', count(array_filter($recorded, fn($r) => str_contains((string)$r->getUri(), 'evil.test'))), 0);
$infos = infoLogs($modx);
check('12.4 the skip is INFO logged', count(array_filter($infos, fn($m) => str_contains($m, 'skipping ' . TRUDY_URI))), 1);
check('12.5 the skipped count is reported', count(array_filter($infos, fn($m) => str_contains($m, '1 blocked recipient(s) skipped'))), 1);

// a batch of only blocked followers: nothing is fetched, nothing is posted
$recorded = [];
[$modx, $actor, $delivery] = makeDeliveryEnv([], $recorded, EVIL_BLOCKLIST);
addFollowerRow($modx, 1, TRUDY_URI);
addFollowerRow($modx, 1, 'https://spam.example/users/sven');
$results = $delivery->deliver($modx->activities[0], $actor);
check('12.6 an all-blocked batch has no results', $results, []);
check('12.7 an all-blocked batch sends nothing', count($recorded), 0);

// a directly addressed blocked recipient
$recorded = [];
[$modx, $actor, $delivery] = makeDeliveryEnv([], $recorded, EVIL_BLOCKLIST);
$results = $delivery->deliver($modx->activities[0], $actor, null, ['https://evil.test/carol']);
check('12.8 a blocked direct recipient is skipped', $results, []);
check('12.9 no http for the blocked direct recipient', count($recorded), 0);

// a shared inbox on a blocked host falls through to the personal inbox
$recorded = [];
[$modx, $actor, $delivery] = makeDeliveryEnv([
    jsonResponse(['id' => BOB_URI, 'type' => 'Person', 'inbox' => BOB_URI . '/inbox', 'endpoints' => ['sharedInbox' => 'https://evil.test/shared']]),
    new Response(202),
], $recorded, EVIL_BLOCKLIST);
addFollowerRow($modx, 1, BOB_URI);
$results = $delivery->deliver($modx->activities[0], $actor);
check('12.10 the personal inbox is used', array_keys($results), [BOB_URI . '/inbox']);

// every inbox candidate on a blocked host: no post at all
$recorded = [];
[$modx, $actor, $delivery] = makeDeliveryEnv([
    jsonResponse(['id' => BOB_URI, 'type' => 'Person', 'inbox' => 'https://evil.test/bob/inbox', 'endpoints' => ['sharedInbox' => 'https://evil.test/shared']]),
], $recorded, EVIL_BLOCKLIST);
addFollowerRow($modx, 1, BOB_URI);
$results = $delivery->deliver($modx->activities[0], $actor);
check('12.11 all candidates blocked, no post', $results, []);
check('12.12 nothing was sent', count(postsOf($recorded)), 0);

// the blocklist never breaks an unblocked delivery
$recorded = [];
[$modx, $actor, $delivery] = makeDeliveryEnv([
    jsonResponse(remoteActorDoc($bobKeys, BOB_URI, BOB_URI . '/inbox')),
    new Response(202),
], $recorded);
addFollowerRow($modx, 1, BOB_URI);
$results = $delivery->deliver($modx->activities[0], $actor);
check('12.13 unblocked delivery unchanged', $results, [BOB_URI . '/inbox' => ['ok' => true, 'status' => 202, 'error' => null]]);
check('12.14 no blocklist logging without blocks', count(array_filter(infoLogs($modx), fn($m) => str_contains($m, 'blocklist'))), 0);

echo "--- 13. the exact json of a mention row ---\n";

$modx = makeBuilderEnv();
$modx->config['cultureKey'] = 'en';
$row = $modx->activities[0];
$row->data['_content'] = '<p>hi @bob@remote.example #tag</p>';
$builder = new ActivityBuilder($modx, null, new Mentions($modx, makeClient([webfingerResponse([SELF_LINK])], $recorded)));
echo json_encode($builder->buildActivity($row, OWNER), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";

echo $fail === 0 ? "\nALL CHECKS PASSED\n" : "\n{$fail} CHECK(S) FAILED\n";
exit($fail === 0 ? 0 : 1);

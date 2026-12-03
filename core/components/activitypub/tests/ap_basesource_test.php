<?php
// Harness: the single owner-URI formula (0.6.0).
//
// Service::ownerUriFor() builds site_url + activitypub.base_path +
// /users/{username} and Service::usernameFromOwnerUri() parses such a URI
// back, strictly (scheme, host, port, site path and base path must match;
// anything else is null). Delivery (the keyIds of the signed POSTs), the
// inbox handlers (the Accept ids and the owner derivation) and
// TargetResolver all route through these two methods, so a changed
// activitypub.base_path moves the actor URIs, the keyIds and the inbox-owner
// derivation together — exercised here from both contexts.
//
// The ACTIVITYPUB_BASE_PATH env mirror (base_path_manage in
// config/settings.php) stays the Slim route boot only: it is a build-time
// constant of the boot and is asserted here to be untouched by the formula.
//
// Patterns follow ap_phase3b_test.php (the Delivery seam with the real
// signer and the recorded client).
require __DIR__ . '/../vendor/autoload.php';

use MatDave\ActivityPub\Api\Configuration;
use MatDave\ActivityPub\Model\Activity;
use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Service;
use MatDave\ActivityPub\Utils\Delivery;
use MatDave\ActivityPub\Utils\TargetResolver;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request as PsrRequest;
use GuzzleHttp\Psr7\Response;
use MODX\Revolution\modResource;
use MODX\Revolution\modUser;
use MODX\Revolution\modX;

const SITE = 'https://social.mysite.tld';
const PUBLIC_AUDIENCE = 'https://www.w3.org/ns/activitystreams#Public';

// ---------- fakes ----------

class FakeActor extends Actor
{
    public FakeModx $modx;
    public array $data = ['id' => null, 'type' => 'Person', 'user' => 0, 'manuallyApprovesFollowers' => 0, 'username' => '', 'fullname' => '', 'profile' => '', 'icon' => '', 'createdon' => 0, 'privatekey' => '', 'publickey' => ''];

    public function __construct(array $data = []) { $this->data = $data + $this->data; }

    public function set($k, $v = null, $vType = '') { $this->data[$k] = $v; return $this; }

    public function get($k, $format = null, $formatTemplate = null) { return $this->data[$k] ?? null; }

    public function save($cacheFlag = null) { return true; }

    public function getPublicKey(): string {
        return (string)($this->data['publickey'] ?? '');
    }
}

class FakeActivity extends Activity
{
    public FakeModx $modx;
    public array $data = ['id' => null, 'action' => 'Create', 'type' => 'Note', 'resource' => 0, 'actor' => 0, 'sensitive' => 0, 'public' => 1, 'to' => null, 'cc' => null, 'inReplyTo' => null, 'createdon' => 0];

    public function __construct(array $data = []) { $this->data = $data + $this->data; }

    public function set($k, $v = null, $vType = '') { $this->data[$k] = $v; return $this; }

    public function get($k, $format = null, $formatTemplate = null) { return $this->data[$k] ?? null; }

    public function formatTime(string $date): string { return 'ISO(' . $date . ')'; }
}

class FakeUser extends modUser
{
    public array $data = ['id' => null, 'username' => ''];

    public function __construct(array $data = []) { $this->data = $data + $this->data; }

    public function get($k, $format = null, $formatTemplate = null) { return $this->data[$k] ?? null; }
}

class FakeServices
{
    public array $items = [];
    public function get($id) { return $this->items[$id] ?? null; }
    public function has($id) { return isset($this->items[$id]); }
}

class FakePdo
{
    public function query($sql) { return false; }
}

class RecordedClient extends Client
{
    public array $requests = [];

    public function __construct(MockHandler $handler) {
        $stack = HandlerStack::create($handler);
        parent::__construct(['handler' => $stack]);
    }

    public function send(\Psr\Http\Message\RequestInterface $request, array $options = []): \Psr\Http\Message\ResponseInterface {
        $this->requests[] = $request;
        return new Response(202);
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
    public array $users = [];

    public function __construct() {
        $this->event = new stdClass();
        $this->event->name = '';
        $this->services = new FakeServices();
        $this->config = [];
        $this->pdo = new FakePdo();
    }

    public function log($level, $msg, $target = '', $def = '', $file = '', $line = '') {}

    public function getTableName($className, $includeDb = false) {
        $tables = [
            \MatDave\ActivityPub\Model\Actor::class => 'ap_actor',
            \MatDave\ActivityPub\Model\Activity::class => 'ap_activity',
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

function makeEnv(array $config = []): FakeModx {
    $m = new FakeModx();
    $m->config = array_merge([
        'site_url' => SITE . '/',
        'activitypub.base_path' => '/activitypub',
        'activitypub.attribution' => 'site',
        'activitypub.site_user' => 1,
    ], $config);
    $svc = (new ReflectionClass(Service::class))->newInstanceWithoutConstructor();
    $svc->modx = $m;
    $m->services->items['activitypub'] = $svc;
    return $m;
}

function service(FakeModx $m): Service {
    return $m->services->get('activitypub');
}

/** A real RSA keypair for the actor, PEM-encoded like the model stores it. */
function withKeys(FakeActor $actor): FakeActor {
    $private = \phpseclib3\Crypt\RSA::createKey(2048);
    $actor->data['privatekey'] = $private->toString('PKCS1');
    $actor->data['publickey'] = $private->getPublicKey()->toString('PKCS8');
    return $actor;
}

function keyIdOf(PsrRequest $request): ?string {
    $signature = $request->getHeaderLine('Signature');
    return preg_match('~keyId="([^"]+)"~', $signature, $m) ? $m[1] : null;
}

// =====================================================================
echo "--- 1. the build direction: ownerUriFor ---\n";

$m = makeEnv();
check('1 the default base builds the default owner', Service::ownerUriFor($m, 'alice'), SITE . '/activitypub/users/alice');
check('1 a missing setting falls back to the default', Service::ownerUriFor(makeEnv(['activitypub.base_path' => null]), 'alice'), SITE . '/activitypub/users/alice');
check('1 a setting without slashes normalizes', Service::ownerUriFor(makeEnv(['activitypub.base_path' => 'fed']), 'alice'), SITE . '/fed/users/alice');
check('1 a subdirectory site keeps its path', Service::ownerUriFor(makeEnv(['site_url' => SITE . '/blog/']), 'alice'), SITE . '/blog/activitypub/users/alice');

// the instance method is the same formula through the actor
$actor = new FakeActor(['id' => 1, 'username' => 'alice', 'user' => 1]);
$actor->modx = $m;
check('1 Service::ownerUri matches the static', service($m)->ownerUri($actor), SITE . '/activitypub/users/alice');
$m->config['activitypub.base_path'] = 'fed';
check('1 the changed setting moves the owner', service($m)->ownerUri($actor), SITE . '/fed/users/alice');

// =====================================================================
echo "--- 2. the parse direction: usernameFromOwnerUri ---\n";

$m = makeEnv();
check('2 the exact owner parses back', Service::usernameFromOwnerUri($m, SITE . '/activitypub/users/alice'), 'alice');
check('2 an owner under the changed setting parses back', Service::usernameFromOwnerUri(makeEnv(['activitypub.base_path' => 'fed']), SITE . '/fed/users/alice'), 'alice');
check('2 an owner of a subdirectory site parses back', Service::usernameFromOwnerUri(makeEnv(['site_url' => SITE . '/blog/']), SITE . '/blog/activitypub/users/alice'), 'alice');
check('2 the instance method matches the static', service($m)->ownerFromUri(SITE . '/activitypub/users/alice'), 'alice');

// anything not built by ownerUriFor is null
check('2 a different base path is null', Service::usernameFromOwnerUri($m, SITE . '/other/users/alice'), null);
check('2 a different host is null', Service::usernameFromOwnerUri($m, 'https://remote.example/activitypub/users/alice'), null);
check('2 a different scheme is null', Service::usernameFromOwnerUri($m, 'http://' . 'social.mysite.tld' . '/activitypub/users/alice'), null);
check('2 a port mismatch is null', Service::usernameFromOwnerUri($m, 'https://social.mysite.tld:8443/activitypub/users/alice'), null);
check('2 a trailing path is null', Service::usernameFromOwnerUri($m, SITE . '/activitypub/users/alice/followers'), null);
check('2 a bare alias is null (the inbox keeps its own fallback)', Service::usernameFromOwnerUri($m, 'alice'), null);
check('2 an empty value is null', Service::usernameFromOwnerUri($m, ''), null);
check('2 a garbage value is null', Service::usernameFromOwnerUri($m, 'not a uri'), null);

// the round trip: both directions against each other, on both bases
foreach ([['/activitypub', SITE], ['/fed', SITE], ['/activitypub', SITE . '/blog']] as [$base, $site]) {
    $env = makeEnv(['activitypub.base_path' => $base, 'site_url' => $site . '/']);
    $built = Service::ownerUriFor($env, 'alice');
    check("2 the round trip holds for $base on $site", Service::usernameFromOwnerUri($env, $built), 'alice');
}

// =====================================================================
echo "--- 3. the delivery context: the keyIds follow the setting ---\n";

$actor = withKeys(new FakeActor(['id' => 1, 'username' => 'alice', 'user' => 1]));
$handler = new MockHandler();
$client = new RecordedClient($handler);

$m = makeEnv();
$actor->modx = $m;
$m->actors[] = $actor;
$delivery = new Delivery($m, $client);
$delivery->deliverToInbox('https://remote.example/bob/inbox', ['@context' => 'https://www.w3.org/ns/activitystreams', 'type' => 'Accept'], $actor);
check('3 one signed POST was sent', count($client->requests), 1);
check('3 the keyId carries the default base', keyIdOf($client->requests[0] ?? null), SITE . '/activitypub/users/alice#main-key');

// the changed setting moves the keyId, with the SAME delivery code
$m2 = makeEnv(['activitypub.base_path' => 'fed']);
$actor2 = withKeys(new FakeActor(['id' => 2, 'username' => 'alice', 'user' => 1]));
$actor2->modx = $m2;
$m2->actors[] = $actor2;
$handler2 = new MockHandler();
$client2 = new RecordedClient($handler2);
$delivery2 = new Delivery($m2, $client2);
$delivery2->deliverToInbox('https://remote.example/bob/inbox', ['@context' => 'https://www.w3.org/ns/activitystreams', 'type' => 'Accept'], $actor2);
check('3 the keyId carries the changed base', keyIdOf($client2->requests[0] ?? null), SITE . '/fed/users/alice#main-key');
// and the new keyId parses back through the shared parser
check('3 the keyId owner parses back', Service::usernameFromOwnerUri($m2, rtrim(keyIdOf($client2->requests[0] ?? null) ?? '', '#main-key') === '' ? '' : substr(keyIdOf($client2->requests[0] ?? null) ?? '', 0, -strlen('#main-key'))), 'alice');

// =====================================================================
echo "--- 4. the inbox context: the owner derivation follows the setting ---\n";

$inbox = new \MatDave\ActivityPub\Api\Controllers\ActivityStream\Inbox(
    makeEnv(),
    new FakeFactory(),
    new Configuration(['base_path_manage' => '/activitypub']),
    new RecordedClient(new MockHandler()),
    new \GuzzleHttp\Psr7\HttpFactory()
);
$ref = new ReflectionClass($inbox);
$ownerUri = $ref->getMethod('ownerUri');
$ownerUri->setAccessible(true);
$parse = $ref->getMethod('localUsernameFromUri');
$parse->setAccessible(true);

$localActor = new FakeActor(['id' => 3, 'username' => 'site-admin', 'user' => 1]);
$localActor->modx = makeEnv();
check('4 the inbox owner uses the default base', $ownerUri->invoke($inbox, $localActor), SITE . '/activitypub/users/site-admin');
check('4 the inbox parses the owner back', $parse->invoke($inbox, SITE . '/activitypub/users/site-admin'), 'site-admin');

// the changed setting moves the inbox owner and the parse together
$inbox2 = new \MatDave\ActivityPub\Api\Controllers\ActivityStream\Inbox(
    makeEnv(['activitypub.base_path' => 'fed']),
    new FakeFactory(),
    new Configuration(['base_path_manage' => '/activitypub']),
    new RecordedClient(new MockHandler()),
    new \GuzzleHttp\Psr7\HttpFactory()
);
$localActor2 = new FakeActor(['id' => 4, 'username' => 'site-admin', 'user' => 1]);
$localActor2->modx = makeEnv(['activitypub.base_path' => 'fed']);
check('4 the inbox owner uses the changed base', $ownerUri->invoke($inbox2, $localActor2), SITE . '/fed/users/site-admin');
check('4 the inbox parses the changed owner back', $parse->invoke($inbox2, SITE . '/fed/users/site-admin'), 'site-admin');
check('4 the inbox rejects a stale-base owner', $parse->invoke($inbox2, SITE . '/activitypub/users/site-admin'), null);
check('4 the inbox keeps the bare-alias fallback', $parse->invoke($inbox2, 'site-admin'), 'site-admin');

// the Accept the inbox builds would address the same owner both sides: the
// ids of the built owner URI equal the ids the delivery signs
check('4 the inbox owner and the delivery owner agree', $ownerUri->invoke($inbox2, $localActor2), Service::ownerUriFor($localActor2->modx, 'site-admin'));

// =====================================================================
echo "--- 5. TargetResolver routes through the setting ---\n";

$env = makeEnv(['activitypub.base_path' => 'fed']);
$service = service($env);
$actor = new FakeActor(['id' => 5, 'username' => 'alice', 'user' => 1]);
$actor->modx = $env;
$env->actors[] = $actor;
$row = new FakeActivity(['id' => 9, 'action' => 'Create', 'type' => 'Note', 'resource' => 42, 'actor' => 5, 'createdon' => 500]);
$env->activities[] = $row;

$resolver = new TargetResolver($env);
check('5 the resolver owner uses the setting', $resolver->ownerUri($actor), SITE . '/fed/users/alice');
// resolving the canonical post URI of the row, built with the same formula
$built = $service->ownerUri($actor) . '/posts/9';
$resolved = $resolver->resolve($built);
check('5 the resolver parses the built URI back', $resolved === null ? null : (int)$resolved['activity']->get('id'), 9);
// a URI built for the default base does not resolve under the changed one
check('5 the resolver rejects a stale-base URI', $resolver->resolve(SITE . '/activitypub/users/alice/posts/9'), null);

// =====================================================================
echo "--- 6. the env mirror stays the Slim boot only ---\n";

$settingsFile = __DIR__ . '/../config/settings.php';
$settings = (string)file_get_contents($settingsFile);
check('6 the mirror reads the env in settings.php only', [
    str_contains($settings, 'ACTIVITYPUB_BASE_PATH'),
    str_contains($settings, 'base_path_manage'),
], [true, true]);
// nothing else consumes the env: grep the source for the mirror
$hits = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__), FilesystemIterator::SKIP_DOTS)) as $file) {
    if ($file->isFile() && str_ends_with($file->getFilename(), '.php') && !str_contains($file->getPathname(), '/vendor/') && !str_contains($file->getPathname(), '/tests/')) {
        $content = (string)file_get_contents($file->getPathname());
// nothing else consumes the mirror: only settings.php READS the env (the
// other files only mention it in docblocks and setting descriptions)
        if (str_contains($content, "\$_ENV['ACTIVITYPUB_BASE_PATH']")
            || str_contains($content, "\$_SERVER['ACTIVITYPUB_BASE_PATH']")
        ) {
            $hits[] = $file->getPathname();
        }
    }
}
check('6 the mirror is read in config/settings.php alone', $hits, [dirname(__DIR__) . '/config/settings.php']);
// the formula reads the setting, not the mirror
check('6 ownerUriFor reads the setting', str_contains((string)file_get_contents(__DIR__ . '/../src/Service.php'), "getOption('activitypub.base_path'"), true);

echo $fail === 0 ? "\nALL CHECKS PASSED\n" : "\n{$fail} CHECK(S) FAILED\n";
exit($fail === 0 ? 0 : 1);

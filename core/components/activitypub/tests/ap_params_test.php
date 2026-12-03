<?php
// Params harness: Restful::getParams() reads query parameters from both the
// parsed query-params array and the raw request URI query, so a host that
// drops the query string before PHP (rewrite without QSA) cannot hide ?page
// or ?resource from the API. modX::protect() html-encodes the CGI query
// string on every modX instantiation, so the front controller restores it
// from the request URI before Slim builds the request — section 5 exercises
// that restore over the real slim/psr7 stack. Pattern follows
// ap_phase3b_test.php.
require __DIR__ . '/../vendor/autoload.php';

use GuzzleHttp\Psr7\ServerRequest;
use MatDave\ActivityPub\Api\Configuration;
use MatDave\ActivityPub\Api\Controllers\ActivityStream\Outbox;
use MatDave\ActivityPub\Api\Controllers\Restful;
use MatDave\ActivityPub\Api\Controllers\WebFinger\Resource;
use MatDave\ActivityPub\Api\Exceptions\RestfulException;
use MatDave\ActivityPub\Model\Activity;
use MatDave\ActivityPub\Model\Actor;
use MatDave\ActivityPub\Utils\FederationRequest;
use MatDave\ActivityPub\Utils\FederationResponse;
use MatDave\ActivityPub\Utils\RequestEnvironment;
use MODX\Revolution\modRequest;
use MODX\Revolution\modResponse;
use MODX\Revolution\modX;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\Factory\UriFactory;
use Slim\Psr7\Headers;
use Slim\Psr7\Request as SlimRequest;

const SITE = 'https://social.mysite.tld';
const BASE = SITE . '/activitypub';
const OWNER = BASE . '/users/alice';

// ---------- fakes ----------

class FakeActor extends Actor
{
    public array $data = ['fullname' => '', 'privatekey' => '', 'publickey' => '', 'profile' => '', 'icon' => '', 'manuallyApprovesFollowers' => 0];
    public function __construct(array $data = []) { $this->data = $data + $this->data; }
    public function set($k, $v = null, $vType = '') { $this->data[$k] = $v; return $this; }
    public function get($k, $format = null, $formatTemplate = null) { return $this->data[$k] ?? null; }
    public function __get($name) { return $this->data[$name] ?? null; }
    public function save($cacheFlag = null) { return true; }
}

class FakeActivity extends Activity
{
    public array $data = ['sensitive' => 0, 'public' => 0, 'to' => null, 'cc' => null, 'inReplyTo' => null, 'action' => null, 'type' => null, 'resource' => 0, 'actor' => 0, 'createdon' => 0];
    public function __construct(array $data = []) { $this->data = $data + $this->data; }
    public function set($k, $v = null, $vType = '') { $this->data[$k] = $v; return $this; }
    public function get($k, $format = null, $formatTemplate = null) { return $this->data[$k] ?? null; }
    public function formatTime(string $date): string { return 'ISO(' . $date . ')'; }
}

/** The xPDOQuery calls the Outbox makes, answered against the fake rows. */
class FakeQuery
{
    public array $calls = [];
    public ?string $sortby = null;
    public string $sortdir = 'ASC';
    public int $limit = 0;
    public int $offset = 0;

    public function where($conditions, $conjunction = 'AND') { $this->calls[] = (array)$conditions; return $this; }
    public function orCondition($conditions) { return $this->where($conditions, 'OR'); }
    public function sortby($column, $direction = 'ASC') { $this->sortby = $column; $this->sortdir = $direction; return $this; }
    public function limit($limit, $offset = 0) { $this->limit = (int)$limit; $this->offset = (int)$offset; return $this; }
    public function select($columns) { return $this; }
    public function groupby($column, $direction = '') { return $this; }

    public function apply(array $rows): array {
        $kept = array_values(array_filter($rows, fn($row) => $this->matches($row)));
        if ($this->sortby !== null) {
            usort($kept, fn($a, $b) => $this->sortdir === 'DESC'
                ? $b->get($this->sortby) <=> $a->get($this->sortby)
                : $a->get($this->sortby) <=> $b->get($this->sortby));
        }
        return $this->limit > 0 ? array_slice($kept, $this->offset, $this->limit) : array_slice($kept, $this->offset);
    }

    private function matches($row): bool {
        foreach ($this->calls as $conds) {
            foreach ($conds as $key => $value) {
                $parts = explode(':', (string)$key);
                $ok = ($parts[1] ?? '=') === 'IN'
                    ? in_array($row->get($parts[0]), (array)$value)
                    : $row->get($parts[0]) == $value;
                if (!$ok) return false;
            }
        }
        return true;
    }
}

class FakeModx extends modX
{
    public array $actors = [];
    public array $activities = [];
    public array $logs = [];

    public function __construct() {
        $this->event = new stdClass();
        $this->event->name = '';
        $this->config = [];
    }
    public function log($level, $msg, $target = '', $def = '', $file = '', $line = '') { $this->logs[] = [$level, $msg]; }
    public function getOption($key, $options = null, $default = null, $skipEmpty = false) {
        if ($options !== null && array_key_exists($key, $options)) return $options[$key];
        return $this->config[$key] ?? $default;
    }
    public function newQuery($className, $criteria = null, $cacheFlag = true) { return new FakeQuery(); }
    public function getCount($className, $criteria = null) {
        return $criteria instanceof FakeQuery ? count($criteria->apply($this->activities)) : 0;
    }
    public function getIterator($className, $criteria = null, $cacheFlag = true) {
        $rows = $criteria instanceof FakeQuery ? $criteria->apply($this->activities) : $this->activities;
        return new ArrayIterator($rows);
    }
    public function getObject($className, $criteria = null, $cacheFlag = true) {
        if (is_a((string)$className, Actor::class, true)) {
            foreach ($this->actors as $actor) {
                if ($actor->get('username') == ($criteria['username'] ?? null)) return $actor;
            }
        }
        return null;
    }
}

class FakeFactory implements \DI\FactoryInterface
{
    public function make(string $name, array $parameters = []): mixed { return new $name(); }
}

/** A concrete Restful that exposes getParams for direct assertion. */
class ParamsController extends Restful
{
    public function params(ServerRequestInterface $request, array $defaultParams = [], array $paramsCast = [], array $paramLimits = []): array
    {
        return $this->getParams($request, $defaultParams, $paramsCast, $paramLimits);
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

function makeConfig(): Configuration {
    return new Configuration(['base_path_manage' => '/activitypub']);
}

function freshModx(): FakeModx {
    $modx = new FakeModx();
    $modx->config = ['site_url' => SITE . '/'];
    $modx->actors[] = new FakeActor(['id' => 1, 'username' => 'alice']);
    return $modx;
}

function addActivityRow(FakeModx $modx, array $data = []): FakeActivity {
    $row = new FakeActivity($data + ['id' => 7, 'action' => 'Delete', 'type' => 'Tombstone', 'resource' => 0, 'actor' => 1, 'public' => 1, 'createdon' => 500]);
    $modx->activities[] = $row;
    return $row;
}

/** The proxied-host shape: the URI still carries the query, PHP's array does not. */
function strippedRequest(string $url): ServerRequest {
    return (new ServerRequest('GET', $url))->withQueryParams([]);
}

function bodyOf($response): array {
    return json_decode((string)$response->getBody(), true);
}

/** The body between the braces of one method, for the string-level guards. */
function methodBody(string $php, string $method): string {
    if (!preg_match("~function {$method}\(.*?\)\s*\{~s", $php, $m)) {
        return '';
    }
    $start = (int)strpos($php, $m[0]) + strlen($m[0]);
    for ($i = $start, $depth = 1; $depth > 0 && $i < strlen($php); $i++) {
        if ($php[$i] === '{') $depth++;
        elseif ($php[$i] === '}') $depth--;
    }
    return substr($php, $start, $i - $start - 1);
}

$controller = new ParamsController(freshModx(), new FakeFactory(), makeConfig());
$limitDefaults = ['page' => 1];
$limitCasts = ['page' => 'int'];

// =====================================================================
echo "--- 1. the merge order: defaults < URI query < \$_GET < path segment ---\n";

check('1.1 defaults stand without any query', $controller->params(strippedRequest(OWNER . '/outbox'), $limitDefaults, $limitCasts), ['page' => 1]);

$uriOnly = strippedRequest(OWNER . '/outbox?page=1');
check('1.2 page=1 from the URI query alone', $controller->params($uriOnly, $limitDefaults, $limitCasts), ['page' => 1]);

$both = (new ServerRequest('GET', OWNER . '/outbox?page=1'))->withQueryParams(['page' => '1']);
check('1.3 both sources agree, one value', $controller->params($both, $limitDefaults, $limitCasts), ['page' => 1]);

$disagree = (new ServerRequest('GET', OWNER . '/outbox?page=1'))->withQueryParams(['page' => '2']);
check('1.4 $_GET still wins over the URI fallback', $controller->params($disagree, $limitDefaults, $limitCasts), ['page' => 2]);

$segment = $disagree->withAttribute('params', 'page:3');
check('1.5 a path segment overrides both', $controller->params($segment, $limitDefaults, $limitCasts), ['page' => 3]);

$mixed = strippedRequest(OWNER . '/posts?limit=5');
check('1.6 the URI query only fills what it carries', $controller->params($mixed, ['page' => 1, 'limit' => 0], ['page' => 'int', 'limit' => 'int']), ['page' => 1, 'limit' => 5]);

echo "--- 2. limits and casts behave the same on the URI source ---\n";

try {
    $controller->params($uriOnly, $limitDefaults, $limitCasts, ['page' => ['min' => 2]]);
    check('2.1 a min limit still rejects the URI page', false, true);
} catch (RestfulException $e) {
    check('2.1 a min limit still rejects the URI page', $e->getStatusCode(), 400);
}

try {
    $controller->params($uriOnly, $limitDefaults, $limitCasts, ['page' => ['max' => 0]]);
    check('2.2 a max limit still rejects the URI page', false, true);
} catch (RestfulException $e) {
    check('2.2 a max limit still rejects the URI page', $e->getStatusCode(), 400);
}

try {
    $controller->params($uriOnly, [], ['page' => 'nonsense']);
    check('2.3 a broken cast is still a 500', false, true);
} catch (RestfulException $e) {
    check('2.3 a broken cast is still a 500', $e->getStatusCode(), 500);
}

echo "--- 3. the outbox pages from the URI query alone ---\n";

$modx = freshModx();
addActivityRow($modx);
$outbox = new Outbox($modx, new FakeFactory(), makeConfig());

$base = bodyOf($outbox->get(strippedRequest(OWNER . '/outbox')->withAttribute('alias', 'alice')));
check('3.1 the base collection without any query', [$base['type'], $base['id'], $base['first']], ['OrderedCollection', OWNER . '/outbox', OWNER . '/outbox?page=1']);

$pageBody = bodyOf($outbox->get(strippedRequest(OWNER . '/outbox?page=1')->withAttribute('alias', 'alice')));
check('3.2 the URI ?page=1 takes the page branch', $pageBody['type'], 'OrderedCollectionPage');
check('3.2 the page id carries the page', $pageBody['id'], OWNER . '/outbox?page=1');
check('3.2 the page belongs to the collection', $pageBody['partOf'], OWNER . '/outbox');
check('3.2 the page item shape', $pageBody['orderedItems'][0], [
    '@context' => \MatDave\ActivityPub\Utils\ActivityBuilder::CONTEXT,
    'id' => OWNER . '/posts/7/activity',
    'type' => 'Delete',
    'actor' => OWNER,
    'published' => 'ISO(500)',
    'to' => ['https://www.w3.org/ns/activitystreams#Public'],
    'cc' => [OWNER . '/followers'],
]);

$bothBody = bodyOf($outbox->get((new ServerRequest('GET', OWNER . '/outbox?page=1'))->withQueryParams(['page' => '1'])->withAttribute('alias', 'alice')));
check('3.3 the same page when $_GET is populated too', $bothBody, $pageBody);

$segmentBody = bodyOf($outbox->get((new ServerRequest('GET', OWNER . '/outbox?page=1'))->withQueryParams(['page' => '1'])->withAttribute('alias', 'alice')->withAttribute('params', 'page:2')));
check('3.4 the path segment still pages to 2', [$segmentBody['type'], $segmentBody['id']], ['OrderedCollectionPage', OWNER . '/outbox?page=2']);
check('3.4 the page 2 prev link', $segmentBody['prev'], OWNER . '/outbox?page=1');

echo "--- 4. WebFinger resolves the resource from the URI query ---\n";

$wf = new Resource(freshModx(), new FakeFactory(), makeConfig());
$acct = 'acct:alice@social.mysite.tld';

try {
    $body = bodyOf($wf->get(strippedRequest(BASE . '/webfinger?resource=' . $acct)));
    check('4.1 the subject resolves', $body['subject'], $acct);
    check('4.1 the alias points at the actor', $body['aliases'], [BASE . '/users/alice']);
    check('4.1 the self link', $body['links'][0], ['rel' => 'self', 'type' => 'application/activity+json', 'href' => BASE . '/users/alice']);
    check('4.1 the subscribe template', $body['links'][1]['template'], BASE . '/authorize_interactions?uri={uri}');
} catch (RestfulException $e) {
    check('4.1 the resource resolves without a 400', false, ['status' => $e->getStatusCode()]);
}

$bothWf = bodyOf($wf->get((new ServerRequest('GET', BASE . '/webfinger?resource=' . $acct))->withQueryParams(['resource' => $acct])));
check('4.2 the same JRD when $_GET is populated too', $bothWf, $body);

try {
    $wf->get(strippedRequest(BASE . '/webfinger?resource='));
    check('4.3 an empty resource still 400s', false, true);
} catch (RestfulException $e) {
    check('4.3 an empty resource still 400s', [$e->getStatusCode(), $e->getBody()['error']], [400, 'Resource is required']);
}

$ghost = new Resource(freshModx(), new FakeFactory(), makeConfig());
try {
    $ghost->get(strippedRequest(BASE . '/webfinger?resource=acct:ghost@social.mysite.tld'));
    check('4.4 an unknown actor still 404s', false, true);
} catch (RestfulException $e) {
    check('4.4 an unknown actor still 404s', [$e->getStatusCode(), $e->getBody()['error']], [404, 'Actor not found']);
}

// =====================================================================
echo "--- 5. the front controller restores QUERY_STRING from REQUEST_URI ---\n";

// modX::protect() html-encodes the CGI query string on every modX
// instantiation (modX::loadConfig()): once through the manager boot, again
// when the front controller's own modX resolves. With the host's FURL rebuild
// (index.php?q=…&args) the encoded query parses as keys like amp;page, so
// bootstrap.php restores QUERY_STRING verbatim from the request URI, which
// protect() never touches.

$savedServer = $_SERVER;
$cleanUri = OWNER . '/outbox?page=1&activitypub_debug=1';
$cleanQuery = 'page=1&activitypub_debug=1';
// what protect() sees on a live install: the FURL query rebuilt with q= first
$mangledSingle = 'q=/activitypub/users/alice/outbox&amp;page=1&amp;activitypub_debug=1';
$mangledDouble = 'q=/activitypub/users/alice/outbox&amp;amp;page=1&amp;amp;activitypub_debug=1';

/** The PSR-7 request slim/psr7 builds from the superglobals. */
function globalsRequest(): SlimRequest {
    return new SlimRequest(
        'GET',
        (new UriFactory())->createFromGlobals($_SERVER),
        Headers::createFromGlobals(),
        [],
        $_SERVER,
        (new StreamFactory())->createStream()
    );
}

/** parse_str over the built URI's query — the keys the controllers see. */
function uriQueryKeys(SlimRequest $request): array {
    parse_str($request->getUri()->getQuery(), $params);
    return array_keys($params);
}

$_SERVER['REQUEST_URI'] = $cleanUri;
$_SERVER['QUERY_STRING'] = $mangledSingle;
RequestEnvironment::restoreQueryString();
check('5.1 the single-encoded query is restored verbatim', $_SERVER['QUERY_STRING'], $cleanQuery);

$_SERVER['QUERY_STRING'] = $mangledDouble;
RequestEnvironment::restoreQueryString();
check('5.2 the double-encoded query is restored verbatim too', $_SERVER['QUERY_STRING'], $cleanQuery);

$_SERVER['QUERY_STRING'] = $mangledSingle;
$_SERVER['REQUEST_URI'] = OWNER . '/outbox';
RequestEnvironment::restoreQueryString();
check('5.3 a REQUEST_URI without a query leaves QUERY_STRING alone', $_SERVER['QUERY_STRING'], $mangledSingle);

// end to end: the request Slim builds from the mutated superglobals
$_SERVER['REQUEST_URI'] = $cleanUri;
$_SERVER['QUERY_STRING'] = $mangledSingle;
check('5.4 without the restore page arrives as amp;page', uriQueryKeys(globalsRequest()), ['q', 'amp;page', 'amp;activitypub_debug']);

RequestEnvironment::restoreQueryString();
$request = globalsRequest();
check('5.5 the restored request parses clean keys', uriQueryKeys($request), ['page', 'activitypub_debug']);

$_SERVER['QUERY_STRING'] = $mangledDouble;
RequestEnvironment::restoreQueryString();
$request = globalsRequest();
check('5.6 the double-encoded variant ends clean the same way', uriQueryKeys($request), ['page', 'activitypub_debug']);
check('5.7 getQueryParams() reads the restored values', $request->getQueryParams(), ['page' => '1', 'activitypub_debug' => '1']);
check('5.8 Restful::getParams() pages from the restored query', $controller->params($request, $limitDefaults, $limitCasts), ['page' => 1, 'activitypub_debug' => '1']);

$_SERVER = $savedServer;

// =====================================================================
echo "--- 6. the DI modX carries a request service ---\n";

// the front controller's modX is built by the DI factory without
// handleRequest(), so modX::$request stays null (modX.php:86) and the first
// request-aware internal — makeUrl() in the outbox page branch — dies with
// "Call to a member function getParameters() on null". The factory must call
// getRequest() itself; a fake modX cannot execute the factory, so the guard
// is structural.

$dependencies = (string)file_get_contents(__DIR__ . '/../config/dependencies.php');
preg_match("~modX::class => function \(ContainerInterface \\\$c\) \{(.*?)\},~s", $dependencies, $mFactory);
$factoryBody = $mFactory[1] ?? '';
check('6.1 the DI modX factory builds the request service after initialize', [
    preg_match("~\\\$modx->initialize\('web'\);~", $factoryBody),
    preg_match("~\\\$modx->getRequest\(\);~", $factoryBody),
    preg_match("~\\\$modx->initialize\('web'\);.*\\\$modx->getRequest\(\);~s", $factoryBody),
], [1, 1, 1]);

// =====================================================================
echo "--- 7. the neutral front-end request/response of the API ---\n";

// parsed site content renders through the full MODX parser in the API
// context: site snippets read headers and may redirect, and a redirect would
// end the API request outright. The DI modX therefore carries a modRequest/
// modResponse pair with those behaviors neutralized (the mediascanner
// scanRequest/scanResponse pattern) — structural checks here, the fake modX
// cannot run the real parser.

check('7.1 the neutral pair exists and extends the MODX front-end pair', [
    is_a(FederationRequest::class, modRequest::class, true),
    is_a(FederationResponse::class, modResponse::class, true),
], [true, true]);

$neutral = fn (string $class) => (new ReflectionClass($class))->newInstanceWithoutConstructor();
$request = $neutral(FederationRequest::class);
$response = $neutral(FederationResponse::class);
check('7.2 the neutral behaviors answer without touching the API request', [
    $request->getHeaders(),
    $request->getHeaders(true),
    $response->outputContent(),
    $response->sendRedirect('https://social.mysite.tld/other'),
    $response->checkPreview(),
], [[], [], null, null, true]);

$responsePhp = (string)file_get_contents(__DIR__ . '/../src/Utils/FederationResponse.php');
check('7.3 the neutral response carries no HTTP layer and no terminal call', [
    str_contains(methodBody($responsePhp, 'outputContent'), 'header('),
    str_contains(methodBody($responsePhp, 'outputContent'), 'exit'),
    str_contains(methodBody($responsePhp, 'sendRedirect'), 'header('),
    str_contains(methodBody($responsePhp, 'sendRedirect'), 'exit'),
], [false, false, false, false]);

check('7.4 the DI modX is wired with the neutral pair after getRequest()', [
    strpos($dependencies, 'FederationRequest', (int)strpos($dependencies, '$modx->getRequest();')) !== false,
    strpos($dependencies, 'FederationResponse', (int)strpos($dependencies, '$modx->getRequest();')) !== false,
    str_contains($dependencies, '$modx->request = new FederationRequest($modx);'),
    str_contains($dependencies, '$modx->response = new FederationResponse($modx);'),
], [true, true, true, true]);

echo $fail === 0 ? "\nALL CHECKS PASSED\n" : "\n{$fail} CHECK(S) FAILED\n";
exit($fail === 0 ? 0 : 1);

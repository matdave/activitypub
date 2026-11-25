<?php
// Harness for MatDave\ActivityPub\Service phase-2 methods with stubbed xPDO/modX
require __DIR__ . '/../vendor/autoload.php';

class FakeActor extends \MatDave\ActivityPub\Model\Actor
{
    public array $data = ['profile' => '', 'icon' => '', 'privatekey' => '', 'publickey' => '', 'manuallyApprovesFollowers' => 0, 'fullname' => ''];
    public int $saved = 0;
    public FakeModx $modx;
    public function __construct(array $data = []) { $this->data = $data + $this->data; }
    public function set($k, $v = null, $vType = '') { $this->data[$k] = $v; return $this; }
    public function get($k, $format = null, $formatTemplate = null) { return $this->data[$k] ?? null; }
    public function save($cacheFlag = null) {
        $this->saved++;
        if (($this->data['username'] ?? '') === 'failme') return false;
        $this->modx->actors[] = $this;
        return true;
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

class FakeModx
{
    public array $config = [];
    public array $actors = [];
    public array $users = [];
    public array $logs = [];
    public FakePdo $pdo;
    public function __construct() { $this->pdo = new FakePdo(); }
    public function log($level, $msg) { $this->logs[] = [$level, $msg]; }
    public function getTableName($className, $includeDb = false) {
        $tables = [
            \MatDave\ActivityPub\Model\Actor::class => 'ap_actor',
            \MatDave\ActivityPub\Model\Activity::class => 'ap_activity',
            \MatDave\ActivityPub\Model\Follower::class => 'ap_follower',
        ];
        $table = $tables[$className] ?? null;
        return $table === null ? null : '`modx_' . $table . '`';
    }
    public function getOption($k) { return $this->config[$k] ?? null; }
    public function getCount($class, $criteria) {
        if (str_ends_with($class, 'modUser')) {
            return count(array_filter($this->users, fn($u) => ($u['id'] ?? null) == ($criteria['id'] ?? null)));
        }
        return count(array_filter($this->actors, fn($a) => $a->get('username') == ($criteria['username'] ?? null)));
    }
    public function getObject($class, $criteria) {
        foreach ($this->actors as $a) {
            if (isset($criteria['user']) && $a->get('user') == $criteria['user']) return $a;
            if (isset($criteria['username']) && $a->get('username') == $criteria['username']) return $a;
        }
        return null;
    }
    public function newObject($class) {
        $a = new FakeActor();
        $a->modx = $this;
        return $a;
    }
}

function makeService(FakeModx $modx) {
    $svc = (new ReflectionClass('MatDave\ActivityPub\Service'))->newInstanceWithoutConstructor();
    $svc->modx = $modx;
    return $svc;
}
function makeUser(int $id, string $username) {
    return new class($id, $username) extends \MODX\Revolution\modUser {
        public function __construct(public int $uid, public string $uname) {}
        public function get($k, $format = null, $formatTemplate = null) {
            return $k === 'id' ? $this->uid : $this->uname;
        }
    };
}
$fail = 0;
function check(string $label, $actual, $expected) {
    global $fail;
    $ok = $actual === $expected;
    if (!$ok) $fail++;
    printf("%s %s => %s%s\n", $ok ? 'PASS' : 'FAIL', $label, var_export($actual, true), $ok ? '' : " (expected " . var_export($expected, true) . ")");
}

// --- 1. site actor creation + idempotency
$m = new FakeModx();
$m->config = ['activitypub.nodeName' => 'My Cool Site!', 'activitypub.attribution' => 'author'];
$m->users = [['id' => 1], ['id' => 2]];
$svc = makeService($m);
$a1 = $svc->ensureSiteActor();
check('1a created username', $a1->get('username'), 'my-cool-site');
check('1b fullname raw', $a1->get('fullname'), 'My Cool Site!');
check('1c type', $a1->get('type'), 'Person');
check('1d manuallyApprovesFollowers', $a1->get('manuallyApprovesFollowers'), 0);
check('1e user', $a1->get('user'), 1);
check('1f profile empty', $a1->get('profile'), '');
check('1g no keys generated', $a1->get('privatekey') === '' && $a1->get('publickey') === '', true);
$a2 = $svc->ensureSiteActor();
check('1h idempotent same instance', $a2 === $a1, true);
check('1i saved exactly once', $a1->saved, 1);

// --- 2. nodeName missing / unusable -> main fallback
$m = new FakeModx();
$m->users = [['id' => 1]];
$svc = makeService($m);
check('2a nodeName missing', $svc->ensureSiteActor()->get('username'), 'main');
$m = new FakeModx();
$m->config = ['activitypub.nodeName' => '!!! ###'];
$m->users = [['id' => 1]];
$svc = makeService($m);
check('2b fully stripped', $svc->ensureSiteActor()->get('username'), 'main');
check('2c fullname raw kept', $svc->ensureSiteActor()->get('fullname'), '!!! ###');

// --- 3. username collision suffix + INFO
$m = new FakeModx();
$m->config = ['activitypub.nodeName' => 'main'];
$m->users = [['id' => 1]];
$seed = new FakeActor(); $seed->modx = $m; $seed->set('user', 9)->set('username', 'main');
$m->actors = [$seed];
$svc = makeService($m);
check('3a suffixed', $svc->ensureSiteActor()->get('username'), 'main-2');
// identity is stable afterwards, even though main-2 is now also claimed by another user
$seed2 = new FakeActor(); $seed2->modx = $m; $seed2->set('user', 10)->set('username', 'main-2');
$m->actors[] = $seed2;
check('3b stable after creation', $svc->ensureSiteActor()->get('username'), 'main-2');
check('3c INFO logged', count(array_filter($m->logs, fn($l) => str_contains($l[1], 'is taken'))), 1);
// fresh store with main + main-2 both claimed before first create
$m = new FakeModx();
$m->config = ['activitypub.nodeName' => 'main'];
$m->users = [['id' => 1]];
$seed = new FakeActor(); $seed->modx = $m; $seed->set('user', 9)->set('username', 'main');
$seed2 = new FakeActor(); $seed2->modx = $m; $seed2->set('user', 10)->set('username', 'main-2');
$m->actors = [$seed, $seed2];
$svc = makeService($m);
check('3d double suffix', $svc->ensureSiteActor()->get('username'), 'main-3');

// --- 4. site user missing -> WARN + null
$m = new FakeModx();
$m->config = ['activitypub.nodeName' => 'x', 'activitypub.site_user' => '77'];
$m->users = [['id' => 1]];
$svc = makeService($m);
check('4a null returned', $svc->ensureSiteActor(), null);
$warns = array_filter($m->logs, fn($l) => $l[0] === \MODX\Revolution\modX::LOG_LEVEL_WARN && str_contains($l[1], 'site user 77'));
check('4b WARN logged', count($warns) === 1, true);

// --- 5. user actor creation + idempotency + collision with site actor
$m = new FakeModx();
$m->config = ['activitypub.nodeName' => 'main'];
$m->users = [['id' => 1], ['id' => 2]];
$svc = makeService($m);
$site = $svc->ensureSiteActor(); // main
$u = $svc->ensureUserActor(makeUser(2, 'Jane.Doe!!'));
check('5a slug', $u->get('username'), 'jane-doe');
check('5b user id', $u->get('user'), 2);
check('5c type', $u->get('type'), 'Person');
check('5d fullname empty', $u->get('fullname'), '');
$u2 = $svc->ensureUserActor(makeUser(2, 'ignored'));
check('5e idempotent same instance', $u2 === $u, true);
check('5f no extra saves', $u->saved, 1);
// collision: another user whose slug collides with jane-doe
$u3 = $svc->ensureUserActor(makeUser(3, 'jane doe'));
check('5g collision suffix', $u3->get('username'), 'jane-doe-2');
// user slug colliding with site actor username
$u4 = $svc->ensureUserActor(makeUser(4, 'MAIN'));
check('5h collides with site actor', $u4->get('username'), 'main-2');

// --- 6. getAttribution
$m = new FakeModx();
$svc = makeService($m);
check('6a default', $svc->getAttribution(), 'site');
$m->config = ['activitypub.attribution' => 'author_with_fallback'];
check('6b valid value', $svc->getAttribution(), 'author_with_fallback');
$m->config = ['activitypub.attribution' => 'bogus'];
check('6c invalid -> site', $svc->getAttribution(), 'site');
$warns = array_filter($m->logs, fn($l) => $l[0] === \MODX\Revolution\modX::LOG_LEVEL_WARN && str_contains($l[1], 'invalid activitypub.attribution'));
check('6d WARN logged', count($warns) === 1, true);

// --- 7. save failure -> ERROR + null
$m = new FakeModx();
$m->config = ['activitypub.nodeName' => 'failme'];
$m->users = [['id' => 1]];
$svc = makeService($m);
check('7a save fail -> null', $svc->ensureSiteActor(), null);
$errs = array_filter($m->logs, fn($l) => $l[0] === \MODX\Revolution\modX::LOG_LEVEL_ERROR);
check('7b ERROR logged', count($errs) >= 1, true);

// --- 8. all DB writes go through save()
check('8 saves counted', $a1->saved + $u->saved, 2);

echo $fail === 0 ? "\nALL CHECKS PASSED\n" : "\n{$fail} CHECK(S) FAILED\n";
exit($fail === 0 ? 0 : 1);

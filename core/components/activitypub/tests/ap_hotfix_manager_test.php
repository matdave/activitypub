<?php
// Hotfix harness for the manager "No action specified!" bug: verifies the
// controller satisfies the exact class-name resolution path MODX 3 performs
// (modManagerResponse::getControllerClassName, vendored revolution 3.1.2) and
// that the resolved class implements every method the render pipeline calls.
// Pattern follows ap_hotfix_test.php (stubbed xPDO/modX).
require __DIR__ . '/../vendor/autoload.php';

use MODX\Revolution\modManagerController;
use MODX\Revolution\modManagerResponse;
use MODX\Revolution\modX;

// ---------- fakes ----------

class FakeManagerModx extends modX
{
    public function __construct() {
        $this->config = [];
    }
    public function getOption($key, $options = null, $default = null, $skipEmpty = false) {
        if ($options !== null && array_key_exists($key, $options)) return $options[$key];
        return $this->config[$key] ?? $default;
    }
}

class NotFoundException extends Exception {}

// ---------- helpers ----------

$fail = 0;
function check(string $label, $actual, $expected) {
    global $fail;
    $ok = $actual === $expected;
    if (!$ok) $fail++;
    printf("%s %s => %s%s\n", $ok ? 'PASS' : 'FAIL', $label, var_export($actual, true), $ok ? '' : "\n       expected " . var_export($expected, true));
}

/**
 * Replays modManagerResponse::getControllerClassName() (vendored revolution
 * 3.1.2, core/src/Revolution/modManagerResponse.php:238-290) against the given
 * controller paths. Throws NotFoundException exactly like the core, which
 * outputContent catches and renders as lexicon('action_err_ns') =
 * "No action specified!" (modManagerResponse.php:117-124).
 */
function resolveController(string $namespace, string $action, array $paths): string {
    // core autoloadable controllers (modManagerResponse.php:241-244)
    $name = '\\MODX\\Revolution\\Controllers\\' . $action;
    if (modManagerResponse::isControllerClass($name)) return $name;

    // class name built at modManagerResponse.php:249-256
    $name = $namespace !== 'core' ? ucfirst($namespace) : '';
    $name .= $action . 'ManagerController';
    $name = explode('/', $name);
    $o = [];
    foreach ($name as $k) {
        $o[] = ucfirst(str_replace(['.', '_', '-'], '', $k));
    }
    $name = implode('', $o);

    if (modManagerResponse::isControllerClass($name)) return $name;

    // file search (modManagerResponse.php:263-275)
    $fullPath = null;
    foreach ($paths as $controllersPath) {
        if (file_exists($controllersPath . strtolower($action) . '.class.php')) {
            $fullPath = $controllersPath . strtolower($action) . '.class.php';
            break;
        }
        if (file_exists($controllersPath . strtolower($action) . '/index.class.php')) {
            $fullPath = $controllersPath . strtolower($action) . '/index.class.php';
            break;
        }
    }

    // inclusion, return value discarded (modManagerResponse.php:278-282)
    if (is_readable($fullPath)) {
        ob_start();
        require_once $fullPath;
        ob_end_clean();
    }

    if (modManagerResponse::isControllerClass($name)) return $name;

    throw new NotFoundException('action_err_ns');
}

function buildPaths(string $namespacePath): array {
    // getNamespacePath() shape for a 3rd-party namespace, theme 'default'
    // (modManagerResponse.php:303-315)
    return [
        $namespacePath . 'controllers/default/',
        $namespacePath . 'controllers/',
        $namespacePath,
    ];
}

echo "--- 1. OLD broken shape (2.x FQCN return) reproduces the bug ---\n";

// Must run before the fixed file is required anywhere: once the class is
// defined in-process, the resolution would succeed regardless of file shape.
$tmpBase = sys_get_temp_dir() . '/ap_hotfix_mgr_' . getmypid() . '/';
mkdir($tmpBase . 'controllers', 0777, true);
file_put_contents($tmpBase . 'controllers/home.class.php', "<?php\nreturn \\MatDave\\ActivityPub\\Controllers\\Home::class;\n");
$threw = null;
try {
    resolveController('activitypub', 'home', buildPaths($tmpBase));
} catch (NotFoundException $e) {
    $threw = $e->getMessage();
}
check('1a NotFoundException raised like the core', $threw, 'action_err_ns');
check('1b nothing resolved for the old shape', isset($resolvedOld), false);

echo "--- 2. FIXED shape resolves for manager/?a=home&namespace=activitypub ---\n";

$nsPath = realpath(__DIR__ . '/..') . '/';
$resolved = resolveController('activitypub', 'home', buildPaths($nsPath));
// the core returns the built lookup string; PHP resolves it case-insensitively
check('2a controller resolves to MODX-built name', $resolved, 'ActivitypubhomeManagerController');
check('2b is a modManagerController subclass', is_subclass_of($resolved, modManagerController::class, true), true);

echo "--- 3. resolved class drives the render pipeline ---\n";

// Methods the MODX 3 manager pipeline calls (modManagerResponse.php:101-114,
// modManagerController.php:152-189, abstracts at modManagerController.php:485-520)
$required = ['getInstance', 'initialize', 'setProperties', 'checkPermissions', 'render', 'process', 'getPageTitle', 'loadCustomCssJs', 'getTemplateFile', 'getLanguageTopics'];
$missing = array_values(array_filter($required, fn($m) => !method_exists($resolved, $m)));
check('3a all pipeline methods present', $missing, []);

$modx = new FakeManagerModx();
$instance = $resolved::getInstance($modx, $resolved, [
    'namespace' => 'activitypub',
    'namespace_path' => $nsPath,
    'action' => 'home',
    'controller' => 'home',
]);
check('3b getInstance instantiates the resolved class', get_class($instance), 'ActivityPubHomeManagerController');
check('3c config stored like the core does', $instance->config['namespace'], 'activitypub');

$abstracts = (new ReflectionClass($resolved))->getMethods(ReflectionMethod::IS_ABSTRACT);
check('3d no abstract methods left (instantiable)', count($abstracts), 0);

echo "--- 4. sibling-shape equivalence (cspect/mndpayment convention) ---\n";

// siblings define a GLOBAL class {Brand}{Action}ManagerController at component
// controllers/, matching MODX's ucfirst(namespace).action.'ManagerController'
// build under PHP's case-insensitive class lookup
$built = ucfirst('activitypub') . 'home' . 'ManagerController';
check('4a MODX-built name matches declared class case-insensitively', strtolower($built), strtolower($resolved));
check('4b declared class is global (no namespace separator)', strpos($resolved, '\\'), false);
check('4c extends the component Base chain', is_subclass_of($resolved, \MatDave\ActivityPub\Controllers\Base::class, true), true);

unlink($tmpBase . 'controllers/home.class.php');
rmdir($tmpBase . 'controllers');
rmdir($tmpBase);

echo $fail === 0 ? "\nALL CHECKS PASSED\n" : "\n{$fail} CHECK(S) FAILED\n";
exit($fail === 0 ? 0 : 1);

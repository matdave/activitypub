<?php

namespace MatDave\ActivityPub\Tests\Unit\Install;

use MODX\Revolution\modManagerController;
use MODX\Revolution\modManagerResponse;
use PHPUnit\Framework\TestCase;

/**
 * The core's resolution failure: outputContent catches it and renders
 * lexicon('action_err_ns') = "No action specified!".
 */
class NotFoundException extends \Exception
{
}

/**
 * The manager controller resolution of MODX 3 — the exact class-name
 * resolution path modManagerResponse::getControllerClassName() performs
 * (vendored revolution 3.1.2). The old MODX 2.x shape (returning the
 * controller FQCN from the controller file) reproduces the "No action
 * specified!" bug (a NotFoundException, rendered as lexicon('action_err_ns'));
 * the shipped shape resolves to ActivityPubHomeManagerController, the
 * resolved class extends the component base chain, is instantiable and
 * carries every method the render pipeline calls.
 *
 * Port of tests/ap_hotfix_manager_test.php — one test method per old
 * check(), the old label named in a comment on the matching assertion.
 */
final class ControllerResolutionTest extends TestCase
{
    private static function namespacePath(): string
    {
        return realpath(__DIR__ . '/../../..') . '/';
    }

    /**
     * Replays modManagerResponse::getControllerClassName() (vendored
     * revolution 3.1.2, modManagerResponse.php:238-290) against the given
     * controller paths. Throws NotFoundException exactly like the core,
     * which outputContent catches and renders as lexicon('action_err_ns') =
     * "No action specified!" (modManagerResponse.php:117-124).
     */
    private static function resolveController(string $namespace, string $action, array $paths): string
    {
        // core autoloadable controllers (modManagerResponse.php:241-244)
        $name = '\\MODX\\Revolution\\Controllers\\' . $action;
        if (modManagerResponse::isControllerClass($name)) {
            return $name;
        }

        // class name built at modManagerResponse.php:249-256
        $name = $namespace !== 'core' ? ucfirst($namespace) : '';
        $name .= $action . 'ManagerController';
        $name = explode('/', $name);
        $o = [];
        foreach ($name as $k) {
            $o[] = ucfirst(str_replace(['.', '_', '-'], '', $k));
        }
        $name = implode('', $o);

        if (modManagerResponse::isControllerClass($name)) {
            return $name;
        }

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
        if ($fullPath !== null && is_readable($fullPath)) {
            ob_start();
            require_once $fullPath;
            ob_end_clean();
        }

        if (modManagerResponse::isControllerClass($name)) {
            return $name;
        }

        throw new NotFoundException('action_err_ns');
    }

    /** getNamespacePath() shape for a 3rd-party namespace, theme 'default'. */
    private static function buildPaths(string $namespacePath): array
    {
        return [
            $namespacePath . 'controllers/default/',
            $namespacePath . 'controllers/',
            $namespacePath,
        ];
    }

    /**
     * 1a NotFoundException raised like the core + 1b nothing resolved for
     * the old shape. The shipped controller file must not have been required
     * yet: once the global class is defined in-process, the resolution
     * would succeed regardless of the file shape. This test is declared
     * first on purpose (PHPUnit runs a class in declaration order) and
     * guards its own precondition, so a re-ordered run fails loudly instead
     * of passing vacuously.
     */
    public function test_old_shape_reproduces_the_no_action_bug(): void
    {
        // 1b precondition — the fixed file (declared class) is not loaded yet
        self::assertFalse(
            class_exists('ActivitypubhomeManagerController', false),
            'the shipped controller file was required earlier in this process; the old-shape check must run first',
        );

        $tmpBase = sys_get_temp_dir() . '/ap_hotfix_mgr_' . getmypid() . '/';
        mkdir($tmpBase . 'controllers', 0777, true);
        file_put_contents($tmpBase . 'controllers/home.class.php', "<?php\nreturn \\MatDave\\ActivityPub\\Controllers\\Home::class;\n");

        $threw = null;
        try {
            self::resolveController('activitypub', 'home', self::buildPaths($tmpBase));
        } catch (NotFoundException $e) {
            $threw = $e->getMessage();
        }
        // 1a
        self::assertSame('action_err_ns', $threw);

        unlink($tmpBase . 'controllers/home.class.php');
        rmdir($tmpBase . 'controllers');
        rmdir($tmpBase);
    }

    // --- 2. FIXED shape resolves for manager/?a=home&namespace=activitypub ---

    /** 2a controller resolves to MODX-built name */
    public function test_controller_resolves_to_modx_built_name(): void
    {
        $resolved = self::resolveController('activitypub', 'home', self::buildPaths(self::namespacePath()));
        self::assertSame('ActivitypubhomeManagerController', $resolved);
    }

    /** 2b is a modManagerController subclass */
    public function test_resolved_is_a_modmanagercontroller_subclass(): void
    {
        $resolved = self::resolveController('activitypub', 'home', self::buildPaths(self::namespacePath()));
        self::assertTrue(is_subclass_of($resolved, modManagerController::class, true));
    }

    // --- 3. resolved class drives the render pipeline -----------------------

    /** 3a all pipeline methods present */
    public function test_all_pipeline_methods_present(): void
    {
        $resolved = self::resolveController('activitypub', 'home', self::buildPaths(self::namespacePath()));
        // Methods the MODX 3 manager pipeline calls (modManagerResponse.php:101-114,
        // modManagerController.php:152-189, abstracts at modManagerController.php:485-520)
        $required = ['getInstance', 'initialize', 'setProperties', 'checkPermissions', 'render', 'process', 'getPageTitle', 'loadCustomCssJs', 'getTemplateFile', 'getLanguageTopics'];
        $missing = array_values(array_filter($required, fn ($m) => !method_exists($resolved, $m)));
        self::assertSame([], $missing);
    }

    /** 3b getInstance instantiates the resolved class */
    public function test_getinstance_instantiates_the_resolved_class(): void
    {
        $resolved = self::resolveController('activitypub', 'home', self::buildPaths(self::namespacePath()));
        $modx = new \MatDave\ActivityPub\Tests\Support\BareModx();
        $instance = $resolved::getInstance($modx, $resolved, [
            'namespace' => 'activitypub',
            'namespace_path' => self::namespacePath(),
            'action' => 'home',
            'controller' => 'home',
        ]);
        self::assertSame('ActivityPubHomeManagerController', get_class($instance));
    }

    /** 3c config stored like the core does */
    public function test_config_stored_like_the_core_does(): void
    {
        $resolved = self::resolveController('activitypub', 'home', self::buildPaths(self::namespacePath()));
        $modx = new \MatDave\ActivityPub\Tests\Support\BareModx();
        $instance = $resolved::getInstance($modx, $resolved, [
            'namespace' => 'activitypub',
            'namespace_path' => self::namespacePath(),
            'action' => 'home',
            'controller' => 'home',
        ]);
        self::assertSame('activitypub', $instance->config['namespace']);
    }

    /** 3d no abstract methods left (instantiable) */
    public function test_no_abstract_methods_left(): void
    {
        $resolved = self::resolveController('activitypub', 'home', self::buildPaths(self::namespacePath()));
        $abstracts = (new \ReflectionClass($resolved))->getMethods(\ReflectionMethod::IS_ABSTRACT);
        self::assertSame([], $abstracts);
    }

    // --- 4. sibling-shape equivalence (cspect/mndpayment convention) --------

    /** 4a MODX-built name matches declared class case-insensitively */
    public function test_modx_built_name_matches_declared_class_case_insensitively(): void
    {
        $resolved = self::resolveController('activitypub', 'home', self::buildPaths(self::namespacePath()));
        $built = ucfirst('activitypub') . 'home' . 'ManagerController';
        self::assertSame(strtolower($built), strtolower($resolved));
    }

    /** 4b declared class is global (no namespace separator) */
    public function test_declared_class_is_global(): void
    {
        $resolved = self::resolveController('activitypub', 'home', self::buildPaths(self::namespacePath()));
        self::assertFalse(str_contains($resolved, '\\'));
    }

    /** 4c extends the component Base chain */
    public function test_extends_the_component_base_chain(): void
    {
        $resolved = self::resolveController('activitypub', 'home', self::buildPaths(self::namespacePath()));
        self::assertTrue(is_subclass_of($resolved, \MatDave\ActivityPub\Controllers\Base::class, true));
    }
}

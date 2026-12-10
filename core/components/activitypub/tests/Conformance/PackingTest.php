<?php

namespace MatDave\ActivityPub\Tests\Conformance;

use PHPUnit\Framework\TestCase;

/**
 * The GPM script packing over _build/scripts/*.gpm.php, mirroring the patched
 * pipeline of GPM PR #189 — getGPMScriptContent()'s extraction regex carries
 * the (*ANYCRLF) modifier, so `use` lines hoist to the packed header from
 * CRLF scripts too. The per-script checks are pipeline-neutral: whatever a
 * script imports is asserted hoisted to the header, and no `use` statement
 * survives outside the header (a closure capture in the body is legal,
 * token-counted), so a script MAY carry `use` — with the pack lint-green,
 * the script embedded verbatim and both packed and standalone lint included.
 * The synthetic CRLF regression fixture (two top-level imports + a closure
 * `use ($modx)` capture) pins the patched behavior — both imports hoisted,
 * the capture preserved, the pack lint-green — with the pre-#189 regex kept
 * as the documented contrast (it extracts none of the CRLF imports; that old
 * failure — `ParseError: unexpected token "use"` inside the wrapper —
 * aborted the 0.6.0 transport install, and pre-#189 builders still fatal on
 * CRLF+`use` scripts, while the FQCN repo scripts carry no `use` and stay
 * safe under both pipelines).
 *
 * Port of tests/ap_packing_test.php — one test method per old check(), the
 * old label named in a comment on the matching assertion.
 */
final class PackingTest extends TestCase
{
    private const SCRIPTS_DIR = __DIR__ . '/../../../../../_build/scripts';
    // GPM PR #189: Build.php getGPMScriptContent() gains the (*ANYCRLF) modifier
    private const PATCHED_USE_REGEX = '/(*ANYCRLF)^[[:blank:]]*use ([^;]+);[[:blank:]]*$/m';
    // the pre-#189 regex, kept only for the documented contrast check
    private const UNPATCHED_USE_REGEX = '/^[[:blank:]]*use ([^;]+);[[:blank:]]*$/m';
    private static string $packDir;

    public static function setUpBeforeClass(): void
    {
        self::$packDir = sys_get_temp_dir() . '/ap_packing_test_' . getmypid();
        if (!is_dir(self::$packDir)) {
            mkdir(self::$packDir, 0700, true);
        }
    }

    public static function tearDownAfterClass(): void
    {
        foreach (glob(self::$packDir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir(self::$packDir);
    }

    // ---------- GPM 3.x packing, verbatim (Build.php getGPMScriptContent + gpm_script.tpl) ----------

    /** @return array{content: string, imports: string[]} */
    private static function gpmScriptContent(string $scriptPath, string $useRegex = self::PATCHED_USE_REGEX): array
    {
        $content = file_get_contents($scriptPath);
        $content = trim($content);

        if (strncmp($content, '<?', 2) == 0) {
            $content = substr($content, 2);
            if (strncmp($content, 'php', 3) == 0) {
                $content = substr($content, 3);
            }
        }

        if (substr($content, -2, 2) == '?>') {
            $content = substr($content, 0, -2);
        }

        $content = trim($content, " \n\r\0\x0B");

        $imports = [];
        $content = preg_replace_callback($useRegex, function ($matches) use (&$imports) {
            $imports[trim($matches[1])] = true;
            return '';
        }, $content);
        $content = preg_replace('/^\n{2,}$/m', '', $content);

        return [
            'content' => $content,
            'imports' => array_keys($imports),
        ];
    }

    private static function renderPacked(string $lowCaseName, array $script): string
    {
        $out = "<?php\n";
        $out .= "/**\n *\n * THIS SCRIPT IS AUTOMATICALLY GENERATED, NO CHANGES WILL APPLY\n *\n";
        $out .= " * @package {$lowCaseName}\n * @subpackage build\n *\n";
        $out .= " * @var \\xPDO\\Transport\\xPDOTransport \$transport\n * @var array \$object\n * @var array \$options\n */\n";
        foreach ($script['imports'] as $import) {
            $out .= "use {$import};\n";
        }
        $out .= "\nreturn (function () {\n";
        $out .= "    {$script['content']}\n";
        $out .= "})()(\$transport->xpdo, \$options[xPDOTransport::PACKAGE_ACTION], \$options, \$object);\n";
        return $out;
    }

    private static function lintExitCode(string $file): int
    {
        $out = [];
        exec(sprintf('%s -l %s 2>&1', escapeshellarg(PHP_BINARY), escapeshellarg($file)), $out, $code);
        return $code;
    }

    /** GPM's own regex is blind to CRLF, so this detector does not depend on the line ending. */
    private static function countUseStatements(string $source): int
    {
        return (int)preg_match_all('/^[ \t]*use\s[^;\r\n]*;/m', $source);
    }

    /** Token-level, so a docblock mentioning `use` cannot false-positive it. */
    private static function countUseTokens(string $php): int
    {
        // a fragment without an opening tag tokenizes as one inline-HTML blob
        if (!str_starts_with(ltrim($php), '<' . '?')) {
            $php = '<?php ' . $php;
        }
        $count = 0;
        foreach (token_get_all($php) as $token) {
            if (is_array($token) && $token[0] === T_USE) {
                $count++;
            }
        }
        return $count;
    }

    /** The packed shape splits header (hoisted imports) from body (the wrapped script). */
    private static function packedHeaderBody(string $packed): array
    {
        $parts = explode("\nreturn (function () {\n", $packed, 2);
        return [$parts[0], $parts[1] ?? ''];
    }

    /** Any T_USE left in the body must be a closure capture (`use (`), never a top-level statement. */
    private static function bodyUseIsCaptureOnly(string $php): bool
    {
        if (!str_starts_with(ltrim($php), '<' . '?')) {
            $php = '<?php ' . $php;
        }
        $tokens = token_get_all($php);
        $count = count($tokens);
        foreach ($tokens as $i => $token) {
            if (!is_array($token) || $token[0] !== T_USE) {
                continue;
            }
            for ($j = $i + 1; $j < $count; $j++) {
                $next = $tokens[$j];
                if (is_array($next) && in_array($next[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }
                if ($next === '(') {
                    break;
                }
                return false;
            }
        }
        return true;
    }

    /** @return string[] the shipped *.gpm.php scripts */
    public static function shippedScriptsProvider(): array
    {
        $scripts = glob(self::SCRIPTS_DIR . '/*.gpm.php');
        sort($scripts);
        return array_map(fn (string $path) => [$path], $scripts);
    }

    /** 1 the build ships gpm scripts */
    public function test_the_build_ships_gpm_scripts(): void
    {
        self::assertGreaterThanOrEqual(2, count(self::shippedScriptsProvider()));
    }

    /**
     * @dataProvider shippedScriptsProvider
     */
    public function test_script_packs_clean(string $path): void
    {
        $name = basename($path);
        $extracted = self::gpmScriptContent($path);
        $packed = self::renderPacked('activitypub', $extracted);
        $packedFile = self::$packDir . '/packed_' . $name;
        file_put_contents($packedFile, $packed);
        [$header, $body] = self::packedHeaderBody($packed);

        // 1 {name} hoists its imports to the packed header
        self::assertSame(
            array_fill(0, count($extracted['imports']), true),
            array_map(fn (string $import): bool => str_contains($header, "use {$import};"), $extracted['imports']),
        );
        // 1 {name} keeps no use statement outside the header
        self::assertTrue(self::bodyUseIsCaptureOnly($body), $name);
        // 1 {name} packs to lint-clean output
        self::assertSame(0, self::lintExitCode($packedFile), $name);
        // 1 {name} is embedded in the pack verbatim
        self::assertStringContainsString($extracted['content'], $packed, $name);
        // 1 {name} lints standalone (the GPM dev context)
        self::assertSame(0, self::lintExitCode($path), $name);
    }

    /** 2 the pack opens with the generated header */
    public function test_the_pack_opens_with_the_generated_header(): void
    {
        $extracted = self::gpmScriptContent(self::shippedScriptsProvider()[0][0]);
        $packed = self::renderPacked('activitypub', $extracted);
        self::assertStringStartsWith(
            "<?php\n/**\n *\n * THIS SCRIPT IS AUTOMATICALLY GENERATED, NO CHANGES WILL APPLY\n *\n",
            $packed,
        );
    }

    /** 2 the pack wraps in the invoked closure */
    public function test_the_pack_wraps_in_the_invoked_closure(): void
    {
        $extracted = self::gpmScriptContent(self::shippedScriptsProvider()[0][0]);
        $packed = self::renderPacked('activitypub', $extracted);
        self::assertStringContainsString("\nreturn (function () {\n    ", $packed);
        self::assertStringContainsString("\n})()(\$transport->xpdo, \$options[xPDOTransport::PACKAGE_ACTION], \$options, \$object);\n", $packed);
    }

    /** The maintainer's fixture: a CRLF script with two top-level imports and a closure capture. */
    private static function writeCrlfFixture(): array
    {
        $synthetic = "<?php\n\nuse MODX\\Revolution\\modX;\nuse MatDave\\ActivityPub\\Service;\n\nreturn new class() {\n    public function __invoke(\\MODX\\Revolution\\modX \$modx, \$action)\n    {\n        \$fn = function () use (\$modx) {\n            return \$modx;\n        };\n        \$fn();\n        return true;\n    }\n};\n";

        $crlfFile = self::$packDir . '/fixture_crlf.gpm.php';
        file_put_contents($crlfFile, str_replace("\n", "\r\n", $synthetic));

        return [$synthetic, $crlfFile];
    }

    /** 3 the fixture is CRLF */
    public function test_the_fixture_is_crlf(): void
    {
        [, $crlfFile] = self::writeCrlfFixture();
        self::assertStringContainsString("\r\n", (string)file_get_contents($crlfFile));
    }

    /** 3 the fixture carries two top-level uses */
    public function test_the_fixture_carries_two_top_level_uses(): void
    {
        [$synthetic] = self::writeCrlfFixture();
        self::assertSame(2, self::countUseStatements($synthetic));
    }

    /** 3 under the pre-#189 regex GPM extracts none of it on CRLF */
    public function test_pre_189_regex_extracts_none_of_the_crlf_imports(): void
    {
        [, $crlfFile] = self::writeCrlfFixture();
        self::assertSame(0, count(self::gpmScriptContent($crlfFile, self::UNPATCHED_USE_REGEX)['imports']));
    }

    /** 3 the patched pipeline extracts exactly the two imports */
    public function test_patched_pipeline_extracts_exactly_the_two_imports(): void
    {
        [, $crlfFile] = self::writeCrlfFixture();
        self::assertSame(['MODX\Revolution\modX', 'MatDave\ActivityPub\Service'], self::gpmScriptContent($crlfFile)['imports']);
    }

    /** 3 both imports are hoisted to the packed header */
    public function test_both_imports_are_hoisted_to_the_packed_header(): void
    {
        [, $crlfFile] = self::writeCrlfFixture();
        $packed = self::renderPacked('activitypub', self::gpmScriptContent($crlfFile));
        [$header] = self::packedHeaderBody($packed);
        self::assertStringContainsString('use MODX\Revolution\modX;', $header);
        self::assertStringContainsString('use MatDave\ActivityPub\Service;', $header);
    }

    /** 3 the closure capture is preserved in the body */
    public function test_the_closure_capture_is_preserved_in_the_body(): void
    {
        [, $crlfFile] = self::writeCrlfFixture();
        $packed = self::renderPacked('activitypub', self::gpmScriptContent($crlfFile));
        [, $body] = self::packedHeaderBody($packed);
        self::assertStringContainsString('use ($modx)', $body);
        self::assertSame(1, self::countUseTokens($body));
    }

    /** 3 no use statement survives outside the header */
    public function test_no_use_statement_survives_outside_the_header(): void
    {
        [, $crlfFile] = self::writeCrlfFixture();
        $packed = self::renderPacked('activitypub', self::gpmScriptContent($crlfFile));
        [, $body] = self::packedHeaderBody($packed);
        self::assertTrue(self::bodyUseIsCaptureOnly($body));
    }

    /** 3 the CRLF pack lints green */
    public function test_the_crlf_pack_lints_green(): void
    {
        [, $crlfFile] = self::writeCrlfFixture();
        $packedCrlfFile = self::$packDir . '/packed_fixture_crlf.php';
        file_put_contents($packedCrlfFile, self::renderPacked('activitypub', self::gpmScriptContent($crlfFile)));
        self::assertSame(0, self::lintExitCode($packedCrlfFile));
    }
}

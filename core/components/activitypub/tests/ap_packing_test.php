<?php
// Harness: the GPM script packing (0.6.1 — mirrors GPM PR #189).
//
// GPM 3.x packs every *.gpm.php script by stripping its top-level `use`
// statements and wrapping the rest in `return (function () { ... })()(...)`.
// Since GPM PR #189 (github.com/theboxer/Git-Package-Management/pull/189)
// the extraction regex carries the (*ANYCRLF) modifier, so `use` lines are
// hoisted to the packed header from CRLF scripts too — this harness mirrors
// that patched pipeline. Pre-#189 builders still fatal on a CRLF script
// carrying top-level `use` (`ParseError: unexpected token "use"` — the exact
// fatal that aborted the 0.6.0 transport install); the three repo scripts
// carry no `use` at all, so they stay safe under both pipelines. The
// per-script checks are pipeline-neutral: whatever a script imports must be
// hoisted to the packed header and no `use` statement may survive outside
// the header (a closure capture inside the body is legal), so a script MAY
// carry `use`. The synthetic CRLF fixture (two top-level imports plus a
// closure capture) pins the patched behavior permanently.
require __DIR__ . '/../vendor/autoload.php';

const SCRIPTS_DIR = __DIR__ . '/../../../../_build/scripts';
// GPM PR #189: Build.php getGPMScriptContent() gains the (*ANYCRLF) modifier
const PATCHED_USE_REGEX = '/(*ANYCRLF)^[[:blank:]]*use ([^;]+);[[:blank:]]*$/m';
// the pre-#189 regex, kept only for the documented contrast check
const UNPATCHED_USE_REGEX = '/^[[:blank:]]*use ([^;]+);[[:blank:]]*$/m';

// ---------- GPM 3.x packing, verbatim (Build.php getGPMScriptContent + gpm_script.tpl) ----------

function gpmScriptContent(string $scriptPath, string $useRegex = PATCHED_USE_REGEX): array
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

function renderPacked(string $lowCaseName, array $script): string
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

// ---------- helpers ----------

$fail = 0;
function check(string $label, $actual, $expected) {
    global $fail;
    $ok = $actual === $expected;
    if (!$ok) $fail++;
    printf("%s %s => %s%s\n", $ok ? 'PASS' : 'FAIL', $label, var_export($actual, true), $ok ? '' : "\n       expected " . var_export($expected, true));
}

function lintExitCode(string $file): int
{
    $out = [];
    exec(sprintf('%s -l %s 2>&1', escapeshellarg(PHP_BINARY), escapeshellarg($file)), $out, $code);
    return $code;
}

// GPM's own regex is blind to CRLF, so "nothing extracted" alone proves
// nothing on a CRLF file — this detector does not depend on the line ending
function countUseStatements(string $source): int
{
    return (int)preg_match_all('/^[ \t]*use\s[^;\r\n]*;/m', $source);
}

// token-level, so a docblock mentioning `use` cannot false-positive it
function countUseTokens(string $php): int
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

// the packed shape splits header (hoisted imports) from body (the wrapped
// script) at the wrapper opening the gpm_script.tpl template emits
function packedHeaderBody(string $packed): array
{
    $parts = explode("\nreturn (function () {\n", $packed, 2);
    return [$parts[0], $parts[1] ?? ''];
}

// any T_USE left in the body must be a closure capture (`use (`), never a
// top-level statement — a top-level use in the body is the exact shape that
// fatals the packed vehicle
function bodyUseIsCaptureOnly(string $php): bool
{
    // same fragment hazard as countUseTokens: no opening tag, no PHP tokens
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

$packDir = sys_get_temp_dir() . '/ap_packing_test';
if (!is_dir($packDir)) {
    mkdir($packDir, 0700, true);
}

// =====================================================================
echo "--- 1. the shipped scripts pack clean ---\n";

$scripts = glob(SCRIPTS_DIR . '/*.gpm.php');
sort($scripts);
check('1 the build ships gpm scripts', count($scripts) >= 2, true);

foreach ($scripts as $path) {
    $name = basename($path);
    $extracted = gpmScriptContent($path);
    $packed = renderPacked('activitypub', $extracted);
    $packedFile = $packDir . '/packed_' . $name;
    file_put_contents($packedFile, $packed);
    [$header, $body] = packedHeaderBody($packed);

    // pipeline-neutral: whatever the script imports must land in the header,
    // and the body may only carry closure captures
    check("1 {$name} hoists its imports to the packed header",
        array_map(fn (string $import): bool => str_contains($header, "use {$import};"), $extracted['imports']),
        array_fill(0, count($extracted['imports']), true));
    check("1 {$name} keeps no use statement outside the header", bodyUseIsCaptureOnly($body), true);
    check("1 {$name} packs to lint-clean output", lintExitCode($packedFile), 0);
    check("1 {$name} is embedded in the pack verbatim", str_contains($packed, $extracted['content']), true);
    check("1 {$name} lints standalone (the GPM dev context)", lintExitCode($path), 0);
}

// =====================================================================
echo "--- 2. the packed shape is the GPM template ---\n";

check('2 the pack opens with the generated header', str_starts_with($packed, "<?php\n/**\n *\n * THIS SCRIPT IS AUTOMATICALLY GENERATED, NO CHANGES WILL APPLY\n *\n"), true);
check('2 the pack wraps in the invoked closure', str_contains($packed, "\nreturn (function () {\n    ") && str_contains($packed, "\n})()(\$transport->xpdo, \$options[xPDOTransport::PACKAGE_ACTION], \$options, \$object);\n"), true);

// =====================================================================
echo "--- 3. the CRLF/use regression fixture (GPM PR #189) ---\n";

// the maintainer's fixture: a CRLF script with two top-level imports and a
// closure capture — the patched pipeline must hoist both imports to the
// packed header, keep the capture in the body and lint green. The pre-#189
// regex stays as the documented contrast: on CRLF it extracts none of it,
// which is the shape that aborted the 0.6.0 transport install.
$synthetic = "<?php\n\nuse MODX\\Revolution\\modX;\nuse MatDave\\ActivityPub\\Service;\n\nreturn new class() {\n    public function __invoke(\\MODX\\Revolution\\modX \$modx, \$action)\n    {\n        \$fn = function () use (\$modx) {\n            return \$modx;\n        };\n        \$fn();\n        return true;\n    }\n};\n";

$crlfFile = $packDir . '/fixture_crlf.gpm.php';
file_put_contents($crlfFile, str_replace("\n", "\r\n", $synthetic));

$extractedCrlf = gpmScriptContent($crlfFile);
$packedCrlf = renderPacked('activitypub', $extractedCrlf);
$packedCrlfFile = $packDir . '/packed_fixture_crlf.php';
file_put_contents($packedCrlfFile, $packedCrlf);
[$header, $body] = packedHeaderBody($packedCrlf);

check('3 the fixture is CRLF', str_contains((string)file_get_contents($crlfFile), "\r\n"), true);
check('3 the fixture carries two top-level uses', countUseStatements($synthetic), 2);
check('3 under the pre-#189 regex GPM extracts none of it on CRLF', count(gpmScriptContent($crlfFile, UNPATCHED_USE_REGEX)['imports']), 0);
check('3 the patched pipeline extracts exactly the two imports', $extractedCrlf['imports'], ['MODX\Revolution\modX', 'MatDave\ActivityPub\Service']);
check('3 both imports are hoisted to the packed header', [
    str_contains($header, 'use MODX\Revolution\modX;'),
    str_contains($header, 'use MatDave\ActivityPub\Service;'),
], [true, true]);
check('3 the closure capture is preserved in the body', [
    str_contains($body, 'use ($modx)'),
    countUseTokens($body),
], [true, 1]);
check('3 no use statement survives outside the header', bodyUseIsCaptureOnly($body), true);
check('3 the CRLF pack lints green', lintExitCode($packedCrlfFile), 0);

echo $fail === 0 ? "\nALL CHECKS PASSED\n" : "\n{$fail} CHECK(S) FAILED\n";
exit($fail === 0 ? 0 : 1);

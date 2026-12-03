<?php
// Element naming guard.
//
// MODX's parser resolves an element call by looking the name up in the
// database, but it first strips everything from the first ':' (or '@') of the
// tag: modParser::realname() (vendored revolution 3.1.2,
// core/src/Revolution/modParser.php:599-610) splits the name on ':' and keeps
// the first part, then splits that on '@' and keeps the first part again.
//
//   [[activitypub:backfill]]  ->  the parser looks up a snippet named
//                                  'activitypub', finds nothing, and prints
//                                  the raw tag back.
//
// The colon is MODX's separator for output filters and property sets
// (modElement::getPropertySet(), core/src/Revolution/modElement.php:725-752:
// [[ElementName@PropertySetName:FilterCommand=...]]), so it can never be part
// of an element name.
//
// This harness parses _build/gpm.yaml and fails when an element name carries a
// ':' or an '@', so the convention cannot regress.
require __DIR__ . '/../vendor/autoload.php';

use MODX\Revolution\modParser;

// ---------- helpers ----------

$fail = 0;
function check(string $label, $actual, $expected)
{
    global $fail;
    $ok = $actual === $expected;
    if (!$ok) {
        $fail++;
    }
    printf(
        "%s %s => %s%s\n",
        $ok ? 'PASS' : 'FAIL',
        $label,
        var_export($actual, true),
        $ok ? '' : "\n       expected " . var_export($expected, true)
    );
}

/**
 * A reader for the subset of YAML the GPM config uses: nested mappings,
 * sequences of mappings, sequences of scalars, quoted and plain scalars.
 * Not a general YAML parser, but enough to read _build/gpm.yaml reliably.
 *
 * @return array
 */
function readYaml(string $file): array
{
    $lines = [];
    foreach (file($file, FILE_IGNORE_NEW_LINES) as $no => $raw) {
        $text = stripComment(rtrim($raw));
        if (trim($text) === '') {
            continue;
        }
        if (preg_match('/^\t+/', $text)) {
            throw new RuntimeException('tab indentation on line ' . ($no + 1));
        }
        $lines[] = ['indent' => strlen($text) - strlen(ltrim($text, ' ')), 'text' => trim($text)];
    }

    $i = 0;
    $data = parseBlock($lines, $i, 0);

    return is_array($data) ? $data : [];
}

function stripComment(string $line): string
{
    $quote = null;
    for ($i = 0, $len = strlen($line); $i < $len; $i++) {
        $char = $line[$i];
        if ($quote !== null) {
            if ($char === $quote) {
                $quote = null;
            }
            continue;
        }
        if ($char === "'" || $char === '"') {
            $quote = $char;
            continue;
        }
        if ($char === '#' && ($i === 0 || $line[$i - 1] === ' ')) {
            return substr($line, 0, $i);
        }
    }

    return $line;
}

function parseBlock(array $lines, int &$i, int $indent)
{
    if (!isset($lines[$i])) {
        return null;
    }

    return str_starts_with($lines[$i]['text'], '-')
        ? parseSequence($lines, $i, $indent)
        : parseMapping($lines, $i, $indent);
}

function parseMapping(array $lines, int &$i, int $indent): array
{
    $map = [];
    while (isset($lines[$i]) && $lines[$i]['indent'] === $indent && !str_starts_with($lines[$i]['text'], '-')) {
        [$key, $value] = splitKey($lines[$i]['text']);
        $i++;
        if ($value === '') {
            $map[$key] = isset($lines[$i]) && $lines[$i]['indent'] > $indent
                ? parseBlock($lines, $i, $lines[$i]['indent'])
                : null;
        } else {
            $map[$key] = scalar($value);
        }
    }

    return $map;
}

function parseSequence(array $lines, int &$i, int $indent): array
{
    $items = [];
    while (isset($lines[$i]) && $lines[$i]['indent'] === $indent && str_starts_with($lines[$i]['text'], '-')) {
        $after = substr($lines[$i]['text'], 1);
        $rest = ltrim($after);
        if ($rest === '') {
            $i++;
            $items[] = isset($lines[$i]) && $lines[$i]['indent'] > $indent
                ? parseBlock($lines, $i, $lines[$i]['indent'])
                : null;
            continue;
        }
        if (isKeyLine($rest)) {
            // the first key of the item sits on the dash line: rewrite it as a
            // mapping entry at its own column and read the item from there
            $lines[$i] = ['indent' => $indent + 1 + (strlen($after) - strlen($rest)), 'text' => $rest];
            $items[] = parseMapping($lines, $i, $lines[$i]['indent']);
            continue;
        }
        $i++;
        $items[] = scalar($rest);
    }

    return $items;
}

function isKeyLine(string $text): bool
{
    return (bool)preg_match('/^[^:#]+:( |$)/', $text);
}

function splitKey(string $text): array
{
    if (!preg_match('/^([^:#]+):(.*)$/s', $text, $matches)) {
        return [$text, ''];
    }

    return [trim($matches[1]), trim($matches[2])];
}

function scalar(string $value)
{
    $value = trim($value);
    if (strlen($value) >= 2) {
        $first = $value[0];
        if (($first === "'" || $first === '"') && str_ends_with($value, $first)) {
            return substr($value, 1, -1);
        }
    }

    return $value;
}

// ---------- the config ----------

$repoRoot = dirname(__DIR__, 4);
$gpmFile = $repoRoot . '/_build/gpm.yaml';

echo "--- 1. the GPM config parses ---\n";

check('1a the config file exists', is_file($gpmFile), true);
$config = [];
$parseError = null;
if (is_file($gpmFile)) {
    try {
        $config = readYaml($gpmFile);
    } catch (Throwable $e) {
        $parseError = $e->getMessage();
    }
}
check('1b the config parses', $parseError, null);
check('1c the config is a mapping', is_array($config) && !empty($config), true);

$snippets = is_array($config['snippets'] ?? null) ? $config['snippets'] : [];
$plugins = is_array($config['plugins'] ?? null) ? $config['plugins'] : [];
$tvs = is_array($config['tvs'] ?? null) ? $config['tvs'] : [];
$menus = is_array($config['menus'] ?? null) ? $config['menus'] : [];
$chunks = is_array($config['chunks'] ?? null) ? $config['chunks'] : [];

check('1d the snippets section is read', count($snippets) > 0, true);
check('1e the plugins section is read', count($plugins) > 0, true);
check('1f the tvs section is gone since 0.6.0', count($tvs), 0);
check('1g the menus section is read', count($menus) > 0, true);
check('1h the build scripts ship the migration', ($config['build']['scriptsBefore'] ?? []) === ['migrate.gpm.php'], true);

// ---------- the inventory ----------

// the key that carries the element name, per GPM section
$sections = [
    'snippets' => ['items' => $snippets, 'key' => 'name'],
    'plugins' => ['items' => $plugins, 'key' => 'name'],
    'tvs' => ['items' => $tvs, 'key' => 'name'],
    'menus' => ['items' => $menus, 'key' => 'text'],
    'chunks' => ['items' => $chunks, 'key' => 'name'],
];

$inventory = [];
foreach ($sections as $section => $sectionData) {
    foreach ($sectionData['items'] as $item) {
        if (!is_array($item)) {
            continue;
        }
        $name = (string)($item[$sectionData['key']] ?? '');
        $inventory[] = ['section' => $section, 'name' => $name, 'item' => $item];
    }
}

echo "\n--- 2. the element name inventory ---\n";
foreach ($inventory as $entry) {
    printf("  %-9s %s\n", $entry['section'] . ':', $entry['name']);
}
echo "\n";

check('2a every element name is listed', count($inventory) > 0, true);

// ---------- the guard ----------

echo "--- 3. no element name carries a ':' or an '@' ---\n";

$offenders = [];
foreach ($inventory as $entry) {
    foreach ([':', '@'] as $reserved) {
        if (str_contains($entry['name'], $reserved)) {
            $offenders[] = $entry['section'] . ' "' . $entry['name'] . '" contains "' . $reserved . '"';
        }
    }
}

if ($offenders !== []) {
    echo "\n";
    foreach ($offenders as $offender) {
        echo "  BROKEN ELEMENT NAME: " . $offender . "\n";
    }
    echo "\n  MODX splits an element call on ':' (modParser::realname()), so a name\n";
    echo "  with a colon is unreachable from a template, a snippet or a cron job.\n";
    echo "  Rename the element in camelCase (activitypubBackfill, not\n";
    echo "  activitypub:backfill) and update _build/gpm.yaml, the lexicon and the\n";
    echo "  README together.\n\n";
}

check('3a no element name contains a colon or an @', $offenders, []);

// ---------- the backfill snippet ----------

echo "--- 4. the backfill snippet ---\n";

$backfill = null;
foreach ($snippets as $snippet) {
    if (is_array($snippet) && ($snippet['file'] ?? '') === 'backfill.php') {
        $backfill = $snippet;
        break;
    }
}

check('4a the backfill snippet is registered', $backfill !== null, true);
check('4b the backfill snippet is named activitypubBackfill', $backfill['name'] ?? null, 'activitypubBackfill');
check('4c the snippet name has no colon', str_contains((string)($backfill['name'] ?? ''), ':'), false);

// GPM reads the source from the file key, relative to elements/snippets/
// (GPM\Config\Parts\Element\Element::generator()); the name key is what lands
// in the database, the file key only picks the source file.
$snippetFile = $repoRoot . '/core/components/activitypub/elements/snippets/' . ($backfill['file'] ?? '');
check('4d the snippet file resolves', is_file($snippetFile), true);

$pluginFile = $repoRoot . '/core/components/activitypub/elements/plugins/ActivityPub.php';
check('4e the plugin file resolves', is_file($pluginFile), true);
check('4f the plugin is named ActivityPub', $plugins[0]['name'] ?? null, 'ActivityPub');

// ---------- why the convention exists ----------

echo "--- 5. the parser splits the name (the reason for the rule) ---\n";

$parser = (new ReflectionClass(modParser::class))->newInstanceWithoutConstructor();
check('5a a colon name is truncated by the parser', $parser->realname('activitypub:backfill'), 'activitypub');
check('5b the camelCase name survives the parser', $parser->realname('activitypubBackfill'), 'activitypubBackfill');
check('5c the plugin name survives the parser', $parser->realname('ActivityPub'), 'ActivityPub');

// ---------- the documentation ----------

echo "--- 6. the name is consistent across the repo ---\n";

$readme = file_get_contents($repoRoot . '/README.md');
check('6a the README calls the snippet by its new name', (bool)preg_match('/\[\[!?activitypubBackfill/', $readme), true);
check('6b the README calls no colon-named element', (bool)preg_match('/\[\[!?[A-Za-z0-9_]+:[A-Za-z0-9_]+/', $readme), false);

$lexicon = file_get_contents($repoRoot . '/core/components/activitypub/lexicon/en/default.inc.php');
check('6c the lexicon names the snippet', str_contains($lexicon, 'activitypubBackfill'), true);
check('6d the lexicon names no colon-named element', (bool)preg_match('/activitypub:[A-Za-z0-9_]+/', $lexicon), false);

echo $fail === 0 ? "\nALL CHECKS PASSED\n" : "\n{$fail} CHECK(S) FAILED\n";
exit($fail === 0 ? 0 : 1);

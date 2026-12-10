<?php

namespace MatDave\ActivityPub\Tests\Conformance;

use MatDave\ActivityPub\Tests\Support\GpmYaml;
use MODX\Revolution\modParser;
use PHPUnit\Framework\TestCase;

/**
 * The element naming convention: _build/gpm.yaml is parsed and every element
 * name (snippets, plugins, menus, chunks) is checked for a `:` or an `@`,
 * the build carries no TVs since 0.6.0, the backfill snippet is checked to
 * be named `activitypubBackfill`, the snippet and plugin source files are
 * checked to resolve, and the parser itself is asked to truncate a colon
 * name — the reason the rule exists.
 *
 * MODX's parser resolves an element call by looking the name up in the
 * database, but it first strips everything from the first ':' (or '@') of
 * the tag: modParser::realname() splits the name on ':' and keeps the first
 * part, then splits that on '@' and keeps the first part again. The colon is
 * MODX's separator for output filters and property sets, so it can never be
 * part of an element name.
 *
 * Port of tests/ap_element_naming_test.php — one test method per old
 * check(), the old label named in a comment on the matching assertion.
 */
final class GpmYamlElementsTest extends TestCase
{
    private static function repoRoot(): string
    {
        return dirname(__DIR__, 5);
    }

    private static function gpmFile(): string
    {
        return self::repoRoot() . '/_build/gpm.yaml';
    }

    /** The parsed gpm.yaml, or null when the file is missing or unreadable. */
    private static function config(): ?array
    {
        if (!is_file(self::gpmFile())) {
            return null;
        }
        try {
            return GpmYaml::readYaml(self::gpmFile());
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * The element inventory of the config: one entry per section item,
     * the key that carries the element name per GPM section.
     */
    private static function inventory(array $config): array
    {
        $sections = [
            'snippets' => ['items' => $config['snippets'] ?? [], 'key' => 'name'],
            'plugins' => ['items' => $config['plugins'] ?? [], 'key' => 'name'],
            'tvs' => ['items' => $config['tvs'] ?? [], 'key' => 'name'],
            'menus' => ['items' => $config['menus'] ?? [], 'key' => 'text'],
            'chunks' => ['items' => $config['chunks'] ?? [], 'key' => 'name'],
        ];

        $inventory = [];
        foreach ($sections as $section => $sectionData) {
            foreach ((array)$sectionData['items'] as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $inventory[] = ['section' => $section, 'name' => (string)($item[$sectionData['key']] ?? ''), 'item' => $item];
            }
        }
        return $inventory;
    }

    // --- 1. the GPM config parses ----------------------------------------

    /** 1a the config file exists */
    public function test_the_config_file_exists(): void
    {
        self::assertFileExists(self::gpmFile());
    }

    /** 1b the config parses */
    public function test_the_config_parses(): void
    {
        self::assertNotNull(self::config());
    }

    /** 1c the config is a mapping */
    public function test_the_config_is_a_mapping(): void
    {
        $config = self::config();
        self::assertIsArray($config);
        self::assertNotEmpty($config);
    }

    /** 1d the snippets section is read */
    public function test_the_snippets_section_is_read(): void
    {
        self::assertGreaterThan(0, count((array)(self::config()['snippets'] ?? [])));
    }

    /** 1e the plugins section is read */
    public function test_the_plugins_section_is_read(): void
    {
        self::assertGreaterThan(0, count((array)(self::config()['plugins'] ?? [])));
    }

    /** 1f the tvs section is gone since 0.6.0 */
    public function test_the_tvs_section_is_gone_since_060(): void
    {
        self::assertSame(0, count((array)(self::config()['tvs'] ?? [])));
    }

    /** 1g the menus section is read */
    public function test_the_menus_section_is_read(): void
    {
        self::assertGreaterThan(0, count((array)(self::config()['menus'] ?? [])));
    }

    // --- 2. the element name inventory ------------------------------------

    /** 2a every element name is listed */
    public function test_every_element_name_is_listed(): void
    {
        self::assertGreaterThan(0, count(self::inventory(self::config())));
    }

    // --- 3. no element name carries a ':' or an '@' ------------------------

    /** 3a no element name contains a colon or an @ */
    public function test_no_element_name_contains_a_colon_or_an_at(): void
    {
        $offenders = [];
        foreach (self::inventory(self::config()) as $entry) {
            foreach ([':', '@'] as $reserved) {
                if (str_contains($entry['name'], $reserved)) {
                    $offenders[] = $entry['section'] . ' "' . $entry['name'] . '" contains "' . $reserved . '"';
                }
            }
        }
        self::assertSame([], $offenders, implode("\n", $offenders));
    }

    // --- 4. the backfill snippet -------------------------------------------

    /** The registered backfill snippet entry of the config, null when absent. */
    private static function backfillSnippet(): ?array
    {
        foreach ((array)(self::config()['snippets'] ?? []) as $snippet) {
            if (is_array($snippet) && ($snippet['file'] ?? '') === 'backfill.php') {
                return $snippet;
            }
        }
        return null;
    }

    /** 4a the backfill snippet is registered */
    public function test_the_backfill_snippet_is_registered(): void
    {
        self::assertNotNull(self::backfillSnippet());
    }

    /** 4b the backfill snippet is named activitypubBackfill */
    public function test_the_backfill_snippet_is_named_activitypubBackfill(): void
    {
        self::assertSame('activitypubBackfill', self::backfillSnippet()['name'] ?? null);
    }

    /** 4c the snippet name has no colon */
    public function test_the_snippet_name_has_no_colon(): void
    {
        self::assertStringNotContainsString(':', (string)(self::backfillSnippet()['name'] ?? ''));
    }

    /** 4d the snippet file resolves (the GPM file key, not the element name) */
    public function test_the_snippet_file_resolves(): void
    {
        $snippetFile = self::repoRoot() . '/core/components/activitypub/elements/snippets/' . (self::backfillSnippet()['file'] ?? '');
        self::assertFileExists($snippetFile);
    }

    /** 4e the plugin file resolves */
    public function test_the_plugin_file_resolves(): void
    {
        self::assertFileExists(self::repoRoot() . '/core/components/activitypub/elements/plugins/ActivityPub.php');
    }

    /** 4f the plugin is named ActivityPub */
    public function test_the_plugin_is_named_ActivityPub(): void
    {
        self::assertSame('ActivityPub', (self::config()['plugins'][0]['name'] ?? null));
    }

    // --- 5. the parser splits the name (the reason for the rule) -----------

    private static function realname(string $name): string
    {
        $parser = (new \ReflectionClass(modParser::class))->newInstanceWithoutConstructor();
        return $parser->realname($name);
    }

    /** 5a a colon name is truncated by the parser */
    public function test_a_colon_name_is_truncated_by_the_parser(): void
    {
        self::assertSame('activitypub', self::realname('activitypub:backfill'));
    }

    /** 5b the camelCase name survives the parser */
    public function test_the_camelcase_name_survives_the_parser(): void
    {
        self::assertSame('activitypubBackfill', self::realname('activitypubBackfill'));
    }

    /** 5c the plugin name survives the parser */
    public function test_the_plugin_name_survives_the_parser(): void
    {
        self::assertSame('ActivityPub', self::realname('ActivityPub'));
    }

    // --- 6. the name is consistent across the repo -------------------------

    /** 6a the README calls the snippet by its new name */
    public function test_the_readme_calls_the_snippet_by_its_new_name(): void
    {
        $readme = file_get_contents(self::repoRoot() . '/README.md');
        self::assertTrue((bool)preg_match('/\[\[!?activitypubBackfill/', $readme));
    }

    /** 6b the README calls no colon-named element */
    public function test_the_readme_calls_no_colon_named_element(): void
    {
        $readme = file_get_contents(self::repoRoot() . '/README.md');
        self::assertFalse((bool)preg_match('/\[\[!?[A-Za-z0-9_]+:[A-Za-z0-9_]+/', $readme));
    }

    /** 6c the lexicon names the snippet */
    public function test_the_lexicon_names_the_snippet(): void
    {
        $lexicon = file_get_contents(self::repoRoot() . '/core/components/activitypub/lexicon/en/default.inc.php');
        self::assertStringContainsString('activitypubBackfill', $lexicon);
    }

    /** 6d the lexicon names no colon-named element */
    public function test_the_lexicon_names_no_colon_named_element(): void
    {
        $lexicon = file_get_contents(self::repoRoot() . '/core/components/activitypub/lexicon/en/default.inc.php');
        self::assertFalse((bool)preg_match('/activitypub:[A-Za-z0-9_]+/', $lexicon));
    }
}

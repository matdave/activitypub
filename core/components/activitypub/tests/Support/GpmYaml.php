<?php

namespace MatDave\ActivityPub\Tests\Support;

/**
 * A reader for the subset of YAML the GPM config uses: nested mappings,
 * sequences of mappings, sequences of scalars, quoted and plain scalars.
 * Not a general YAML parser, but enough to read _build/gpm.yaml reliably.
 *
 * Lifted from the ap_element_naming_test.php harness (the element naming
 * guard and the resource-tab conformance checks share it).
 */
final class GpmYaml
{
    public static function readYaml(string $file): array
    {
        $lines = [];
        foreach (file($file, FILE_IGNORE_NEW_LINES) as $no => $raw) {
            $text = self::stripComment(rtrim($raw));
            if (trim($text) === '') {
                continue;
            }
            if (preg_match('/^\t+/', $text)) {
                throw new \RuntimeException('tab indentation on line ' . ($no + 1));
            }
            $lines[] = ['indent' => strlen($text) - strlen(ltrim($text, ' ')), 'text' => trim($text)];
        }

        $i = 0;
        $data = self::parseBlock($lines, $i, 0);

        return is_array($data) ? $data : [];
    }

    private static function stripComment(string $line): string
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

    private static function parseBlock(array $lines, int &$i, int $indent)
    {
        if (!isset($lines[$i])) {
            return null;
        }

        return str_starts_with($lines[$i]['text'], '-')
            ? self::parseSequence($lines, $i, $indent)
            : self::parseMapping($lines, $i, $indent);
    }

    private static function parseMapping(array $lines, int &$i, int $indent): array
    {
        $map = [];
        while (isset($lines[$i]) && $lines[$i]['indent'] === $indent && !str_starts_with($lines[$i]['text'], '-')) {
            [$key, $value] = self::splitKey($lines[$i]['text']);
            $i++;
            if ($value === '') {
                $map[$key] = isset($lines[$i]) && $lines[$i]['indent'] > $indent
                    ? self::parseBlock($lines, $i, $lines[$i]['indent'])
                    : null;
            } else {
                $map[$key] = self::scalar($value);
            }
        }

        return $map;
    }

    private static function parseSequence(array $lines, int &$i, int $indent): array
    {
        $items = [];
        while (isset($lines[$i]) && $lines[$i]['indent'] === $indent && str_starts_with($lines[$i]['text'], '-')) {
            $after = substr($lines[$i]['text'], 1);
            $rest = ltrim($after);
            if ($rest === '') {
                $i++;
                $items[] = isset($lines[$i]) && $lines[$i]['indent'] > $indent
                    ? self::parseBlock($lines, $i, $lines[$i]['indent'])
                    : null;
                continue;
            }
            if (self::isKeyLine($rest)) {
                // the first key of the item sits on the dash line: rewrite it as a
                // mapping entry at its own column and read the item from there
                $lines[$i] = ['indent' => $indent + 1 + (strlen($after) - strlen($rest)), 'text' => $rest];
                $items[] = self::parseMapping($lines, $i, $lines[$i]['indent']);
                continue;
            }
            $i++;
            $items[] = self::scalar($rest);
        }

        return $items;
    }

    private static function isKeyLine(string $text): bool
    {
        return (bool)preg_match('/^[^:#]+:( |$)/', $text);
    }

    private static function splitKey(string $text): array
    {
        if (!preg_match('/^([^:#]+):(.*)$/s', $text, $matches)) {
            return [$text, ''];
        }

        return [trim($matches[1]), trim($matches[2])];
    }

    private static function scalar(string $value)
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
}

<?php

namespace MatDave\ActivityPub\Utils;

use MODX\Revolution\modChunk;
use MODX\Revolution\modX;
use Throwable;

/**
 * Output helpers of the front-end snippets: tpl rendering and the safety of
 * remote content.
 *
 * A tpl is a chunk name, or "@INLINE <markup>", or empty for the snippet's
 * built-in default. Every placeholder value is neutralized for the MODX
 * parser ([[ and ]] are encoded),
 * so a reply can never run a snippet or read a placeholder; remote HTML is
 * reduced to a small allowlist of tags and attributes.
 */
final class SnippetOutput
{
    /** The tags (with their allowed attributes) remote HTML may keep */
    private const ALLOWED = [
        'p' => [], 'br' => [], 'span' => [], 'strong' => [], 'b' => [], 'em' => [], 'i' => [],
        'u' => [], 'del' => [], 's' => [], 'code' => [], 'pre' => [], 'blockquote' => [],
        'ul' => [], 'ol' => [], 'li' => [], 'a' => ['href'],
    ];

    public function __construct(private modX $modx)
    {
    }

    /**
     * Render one item. $default is the built-in markup used when $tpl is
     * empty or names a chunk that does not exist.
     *
     * @param array<string, mixed> $placeholders
     */
    public function render(string $tpl, array $placeholders, string $default): string
    {
        // no value may introduce MODX tags into the tpl, local or remote
        foreach ($placeholders as $key => $value) {
            if (is_string($value)) {
                $placeholders[$key] = self::neutralize($value);
            }
        }
        $tpl = trim($tpl);
        if ($tpl !== '' && !str_starts_with($tpl, '@INLINE')) {
            $chunk = $this->modx->getObject(modChunk::class, ['name' => $tpl]);
            if ($chunk instanceof modChunk) {
                return (string)$this->modx->getChunk($tpl, $placeholders);
            }
            $this->modx->log(modX::LOG_LEVEL_ERROR, "ActivityPub: the tpl chunk '{$tpl}' does not exist, the default markup is used.");
            $tpl = '';
        }
        $markup = $tpl === '' ? $default : ltrim(substr($tpl, strlen('@INLINE')), " :\t\r\n");
        return $this->inline($markup, $placeholders);
    }

    /** Fill [[+name]] placeholders of inline markup, then let MODX parse the rest. */
    private function inline(string $markup, array $placeholders): string
    {
        try {
            $chunk = $this->modx->newObject(modChunk::class);
            if ($chunk instanceof modChunk) {
                $chunk->setCacheable(false);
                return (string)$chunk->process($placeholders, $markup);
            }
        } catch (Throwable) {
            // fall through to the plain replacement below
        }
        return (string)preg_replace_callback(
            '/\[\[\+([\w.\-]+)\]\]/',
            static fn(array $m): string => is_scalar($placeholders[$m[1]] ?? null) ? (string)$placeholders[$m[1]] : '',
            $markup
        );
    }

    /** Encode the MODX tag syntax of an untrusted value. */
    public static function neutralize(string $value): string
    {
        // only the tag delimiters: single brackets and braces stay intact,
        // so local markup (inline CSS, JSON, links) is not altered
        $value = strtr($value, [
            '[[' => '&#91;&#91;',
            ']]' => '&#93;&#93;',
        ]);
        // a bracket at either edge could pair with the tpl around the value
        $value = (string)preg_replace(['/^\[/', '/\[$/'], '&#91;', $value);
        return (string)preg_replace(['/^\]/', '/\]$/'], '&#93;', $value);
    }

    /** An untrusted plain-text value, HTML-escaped and neutralized. */
    public static function text(?string $value): string
    {
        return self::neutralize(htmlspecialchars((string)$value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /** An untrusted URL: http(s) only, escaped for an attribute; '' otherwise. */
    public static function url(?string $value): string
    {
        $value = trim((string)$value);
        if (!preg_match('~^https?://~i', $value)) {
            return '';
        }
        return self::text($value);
    }

    /**
     * Untrusted HTML reduced to the allowlist: other tags are unwrapped
     * (their text kept), scripts and styles dropped with their content,
     * every attribute but a http(s) href removed, links made nofollow.
     */
    public static function html(?string $value): string
    {
        $value = trim((string)$value);
        if ($value === '') {
            return '';
        }
        if (!class_exists(\DOMDocument::class)) {
            return self::text(strip_tags($value));
        }
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            $document->loadHTML(
                '<?xml encoding="UTF-8"?><div id="ap-root">' . $value . '</div>',
                LIBXML_NONET | LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD
            );
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $root = $document->getElementById('ap-root') ?? $document->documentElement;
        if ($root === null) {
            return self::text(strip_tags($value));
        }
        $out = '';
        foreach (iterator_to_array($root->childNodes) as $child) {
            $out .= self::clean($child);
        }
        return self::neutralize($out);
    }

    private static function clean(\DOMNode $node): string
    {
        if ($node instanceof \DOMText) {
            return htmlspecialchars($node->textContent, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        if (!$node instanceof \DOMElement) {
            return '';
        }
        $name = strtolower($node->nodeName);
        if (in_array($name, ['script', 'style', 'iframe', 'object', 'embed', 'template', 'svg', 'math'], true)) {
            return '';
        }
        $inner = '';
        foreach (iterator_to_array($node->childNodes) as $child) {
            $inner .= self::clean($child);
        }
        if (!array_key_exists($name, self::ALLOWED)) {
            return $inner;
        }
        if ($name === 'br') {
            return '<br>';
        }
        $attributes = '';
        if ($name === 'a') {
            $href = trim($node->getAttribute('href'));
            if (!preg_match('~^https?://~i', $href)) {
                return $inner;
            }
            $attributes = ' href="' . htmlspecialchars($href, ENT_QUOTES | ENT_HTML5, 'UTF-8') . '" rel="nofollow noopener ugc" target="_blank"';
        }
        return '<' . $name . $attributes . '>' . $inner . '</' . $name . '>';
    }
}

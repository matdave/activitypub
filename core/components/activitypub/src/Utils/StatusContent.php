<?php

namespace MatDave\ActivityPub\Utils;

use MODX\Revolution\modX;

/**
 * The rendering rules of ad-hoc status content.
 *
 * A status stores plain text exactly as submitted. Federation renders it by
 * escaping every HTML character first, turning blank-line separated blocks
 * into paragraphs and single line breaks into <br>, and only then handing the
 * escaped markup to the shared Mentions pass — so #hashtags and @mentions
 * become the same links/tags/cc entries a resource post produces, while raw
 * HTML can never survive as markup.
 */
final class StatusContent
{
    /** The longest plain-text status accepted, in characters */
    public const MAX_LENGTH = 5000;

    /** Validation keys, mapped to lexicon strings by the caller */
    public const ERROR_EMPTY = 'empty';
    public const ERROR_TOO_LONG = 'too_long';

    private modX $modx;
    private ?Mentions $mentions;

    public function __construct(modX $modx, ?Mentions $mentions = null)
    {
        $this->modx = $modx;
        $this->mentions = $mentions;
    }

    /**
     * Validate the raw content of a status before it is stored or updated.
     * Null means valid; otherwise one of the ERROR_* keys.
     */
    public static function validate(?string $raw): ?string
    {
        $raw = (string)$raw;
        if (trim($raw) === '') {
            return self::ERROR_EMPTY;
        }
        if (mb_strlen($raw, 'UTF-8') > self::MAX_LENGTH) {
            return self::ERROR_TOO_LONG;
        }
        return null;
    }

    /**
     * The content+audience hash used to suppress a no-op Update: the md5 of
     * the raw plain text exactly as stored and the audience level, the same
     * 32-character md5-of-inputs convention as the resource contenthash.
     * Whitespace, wording or audience changes count; an edit that writes the
     * same bytes and the same audience writes no Update row.
     */
    public static function hash(string $raw, string $audience): string
    {
        return md5($raw . '|' . $audience);
    }

    /**
     * The rendered HTML plus the mention/hashtag tags and cc targets of one
     * status. One Mentions pass, so a handle is never resolved twice.
     *
     * @return array{content: string, tags: array, cc: list<string>}
     */
    public function process(string $raw): array
    {
        $escaped = htmlspecialchars($raw, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html = $this->paragraphs($escaped);
        if ($html === '') {
            return ['content' => '', 'tags' => [], 'cc' => []];
        }
        return $this->getMentions()->process($html, (string)$this->modx->getOption('site_url', null, ''));
    }

    /** The escaped, paragraph-wrapped, mention-linkified content. */
    public function render(string $raw): string
    {
        return $this->process($raw)['content'];
    }

    /** The Hashtag/Mention tag entries of the content. */
    public function extractTags(string $raw): array
    {
        return $this->process($raw)['tags'];
    }

    /** The actor URIs a resolved mention addresses. */
    public function extractMentions(string $raw): array
    {
        return $this->process($raw)['cc'];
    }

    /**
     * Blank-line separated blocks become paragraphs, single breaks inside a
     * block become <br>. The input is already escaped, so the tags added here
     * are the only markup that reaches the output.
     */
    private function paragraphs(string $escaped): string
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", trim($escaped));
        if ($normalized === '') {
            return '';
        }
        $blocks = preg_split('/\n{2,}/', $normalized) ?: [];
        $paragraphs = [];
        foreach ($blocks as $block) {
            $block = trim($block, "\n");
            if ($block === '') {
                continue;
            }
            $lines = array_map('trim', explode("\n", $block));
            $lines = array_values(array_filter($lines, fn(string $line) => $line !== ''));
            if ($lines === []) {
                continue;
            }
            $paragraphs[] = '<p>' . implode('<br>' . "\n", $lines) . '</p>';
        }
        return implode("\n", $paragraphs);
    }

    private function getMentions(): Mentions
    {
        return $this->mentions ??= new Mentions($this->modx);
    }
}

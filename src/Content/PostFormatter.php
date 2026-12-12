<?php

declare(strict_types=1);

namespace BroChat\Content;

use Closure;

/**
 * Turns post text into safe HTML.
 *
 * Supported markup, deliberately small:
 *   blank line         new paragraph; single newlines become <br>
 *   **bold**  *italic*  `code`
 *   [text](https://…)  and bare https://… links
 *   #hashtag           link to the tag page
 *   @username          link to the author page, if that author exists
 *
 * All text is HTML-escaped; only the tags above are ever produced, and
 * links are only ever http(s).
 */
final class PostFormatter
{
    private const string TOKEN_PATTERN = <<<'REGEX'
        /
          (?<code>`(?<code_text>[^`\n]+)`)
        | (?<link>\[(?<link_text>[^\]\n]+)\]\((?<link_url>https?:\/\/[^\s()"<>]+)\))
        | (?<url>https?:\/\/[^\s<>"]+)
        | (?<strong>\*\*(?=\S)(?<strong_text>.+?)(?<=\S)\*\*(?!\*))
        | (?<em>(?<![\*\w])\*(?=[^\s*])(?<em_text>[^*\n]+?)(?<=\S)\*(?![\*\w]))
        | (?<tag>(?<![\p{L}\p{N}_&\/\#])\#(?<tag_name>[\p{L}\p{N}_]*\p{L}[\p{L}\p{N}_]*))
        | (?<mention>(?<![\p{L}\p{N}_.@])@(?<mention_name>[A-Za-z0-9_]{2,30}))
        /ux
        REGEX;

    /** Trailing characters that are usually punctuation, not part of a bare URL. */
    private const string URL_TRAILING_PUNCTUATION = '.,;:!?\'")]}';

    /**
     * @param Closure(string): ?string $resolveUsername maps a mentioned name to the
     *        author's canonical username, or null if there is no such author
     */
    public function __construct(private readonly Closure $resolveUsername) {}

    public function toHtml(string $text): string
    {
        $text = self::normalize($text);
        if ($text === '') {
            return '';
        }

        $paragraphs = preg_split('/\n{2,}/', $text) ?: [];
        $html = [];
        foreach ($paragraphs as $paragraph) {
            $lines = array_map($this->inline(...), explode("\n", $paragraph));
            $html[] = '<p>' . implode("<br>\n", $lines) . '</p>';
        }

        return implode("\n", $html);
    }

    /**
     * The hashtags in a post, lower-cased and de-duplicated, in order of appearance.
     * Text inside code spans and links is ignored.
     *
     * @return list<string>
     */
    public static function extractTags(string $text): array
    {
        $tags = [];
        preg_match_all(self::TOKEN_PATTERN, self::normalize($text), $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
        foreach ($matches as $match) {
            if ($match['tag'] !== null) {
                $tags[] = mb_strtolower((string) $match['tag_name']);
            } elseif ($match['strong'] !== null || $match['em'] !== null) {
                array_push($tags, ...self::extractTags((string) ($match['strong_text'] ?? $match['em_text'])));
            }
        }

        return array_values(array_unique($tags));
    }

    /**
     * A plain-text excerpt, for page titles and descriptions.
     */
    public static function excerpt(string $text, int $length = 80): string
    {
        $plain = trim((string) preg_replace('/\s+/u', ' ', strtr($text, ['**' => '', '`' => ''])));
        if (mb_strlen($plain) <= $length) {
            return $plain;
        }

        return rtrim(mb_substr($plain, 0, $length - 1)) . '…';
    }

    /**
     * @param bool $allowLinks false inside a link's label, where a nested <a> would be invalid
     */
    private function inline(string $text, bool $allowLinks = true): string
    {
        $html = '';
        $offset = 0;
        preg_match_all(self::TOKEN_PATTERN, $text, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);

        foreach ($matches as $match) {
            $whole = (string) $match[0][0];
            $start = $match[0][1];
            $html .= self::escape(substr($text, $offset, $start - $offset));
            $offset = $start + strlen($whole);
            $html .= $this->renderToken($match, $offset, $allowLinks);
        }

        return $html . self::escape(substr($text, $offset));
    }

    /**
     * @param array<int|string, array{0: ?string, 1: int}> $match
     * @param int $offset end of the match; moved back if a bare URL gives up trailing punctuation
     * @param bool $allowLinks whether tags, mentions and URLs may become links here
     */
    private function renderToken(array $match, int &$offset, bool $allowLinks): string
    {
        $group = static fn(string $name): ?string => $match[$name][0] ?? null;

        if (!$allowLinks && ($group('link') ?? $group('url') ?? $group('tag') ?? $group('mention')) !== null) {
            return self::escape((string) $match[0][0]);
        }

        if ($group('code') !== null) {
            return '<code>' . self::escape((string) $group('code_text')) . '</code>';
        }
        if ($group('link') !== null) {
            return self::anchor((string) $group('link_url'), $this->inline((string) $group('link_text'), allowLinks: false));
        }
        if (($url = $group('url')) !== null) {
            $trimmed = rtrim($url, self::URL_TRAILING_PUNCTUATION);
            $offset -= strlen($url) - strlen($trimmed);

            return self::anchor($trimmed, self::escape($trimmed));
        }
        if ($group('strong') !== null) {
            return '<strong>' . $this->inline((string) $group('strong_text'), $allowLinks) . '</strong>';
        }
        if ($group('em') !== null) {
            return '<em>' . $this->inline((string) $group('em_text'), $allowLinks) . '</em>';
        }
        if (($name = $group('tag_name')) !== null) {
            $tag = mb_strtolower($name);

            return '<a class="hashtag" href="/tag/' . rawurlencode($tag) . '">#' . self::escape($name) . '</a>';
        }

        $name = (string) $group('mention_name');
        $username = ($this->resolveUsername)($name);
        if ($username === null) {
            return '@' . self::escape($name);
        }

        return '<a class="mention" href="/author/' . rawurlencode($username) . '">@' . self::escape($name) . '</a>';
    }

    private static function anchor(string $url, string $innerHtml): string
    {
        return '<a href="' . self::escape($url) . '" rel="nofollow noopener noreferrer">' . $innerHtml . '</a>';
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    private static function normalize(string $text): string
    {
        return trim(str_replace(["\r\n", "\r"], "\n", $text));
    }
}

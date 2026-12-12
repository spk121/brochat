<?php

declare(strict_types=1);

namespace BroChat\Content;

use Closure;

/**
 * Builds short, readable, unique URL slugs from the start of a post.
 */
final class Slugger
{
    private const int MAX_WORDS = 6;
    private const int MAX_LENGTH = 50;

    /**
     * @param Closure(string): bool $exists whether a slug is already taken
     */
    public function __construct(private readonly Closure $exists) {}

    public function slugFor(string $text): string
    {
        $base = self::slugify($text);
        $slug = $base;
        for ($n = 2; ($this->exists)($slug); $n++) {
            $slug = "{$base}-{$n}";
        }

        return $slug;
    }

    public static function slugify(string $text): string
    {
        // Prefer the first line that has some words in it, like a title would.
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $words = self::words($line);
            if ($words !== []) {
                break;
            }
        }
        $words ??= [];

        $slug = '';
        foreach (array_slice($words, 0, self::MAX_WORDS) as $word) {
            $candidate = $slug === '' ? $word : "{$slug}-{$word}";
            if (strlen($candidate) > self::MAX_LENGTH) {
                break;
            }
            $slug = $candidate;
        }

        return $slug !== '' ? $slug : 'post';
    }

    /**
     * @return list<string>
     */
    private static function words(string $text): array
    {
        // Ignore links, mentions and hashtags: they make poor slugs.
        $text = (string) preg_replace('/https?:\/\/\S+|[@#][\p{L}\p{N}_]+/u', ' ', $text);
        $text = strtolower(self::toAscii($text));

        return preg_split('/[^a-z0-9]+/', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    private static function toAscii(string $text): string
    {
        if (class_exists(\Transliterator::class)) {
            $transliterator = \Transliterator::create('Any-Latin; Latin-ASCII');
            $result = $transliterator?->transliterate($text);
            if (is_string($result)) {
                return $result;
            }
        }

        return (string) iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);
    }
}

<?php

declare(strict_types=1);

namespace BroChat\Music;

/**
 * What a music file says about itself. Empty strings and nulls mean "not tagged".
 */
final class TrackTags
{
    public string $title = '';
    public string $artist = '';
    public string $album = '';
    public string $albumArtist = '';
    public ?int $trackNumber = null;
    public ?int $discNumber = null;
    public ?int $year = null;
    public string $genre = '';
    public ?float $duration = null;
    /** MIME type with a codecs parameter where it matters, for HTMLMediaElement.canPlayType(). */
    public string $mime = 'application/octet-stream';
    public bool $compilation = false;
    /** Whether the content was a format the reader understands, not just a matching file name. */
    public bool $recognised = false;
    /** Embedded cover art: raw image bytes, if any. */
    public ?string $picture = null;

    /**
     * Set a field from a tag value, keeping the first non-empty value seen.
     */
    public function offer(string $field, string $value): void
    {
        $value = trim(self::clean($value));
        if ($value === '') {
            return;
        }
        switch ($field) {
            case 'title':
            case 'artist':
            case 'album':
            case 'albumArtist':
            case 'genre':
                if ($this->{$field} === '') {
                    $this->{$field} = mb_substr($value, 0, 200);
                }
                break;
            case 'track':
                $this->trackNumber ??= self::leadingNumber($value);
                break;
            case 'disc':
                $this->discNumber ??= self::leadingNumber($value);
                break;
            case 'year':
                if ($this->year === null && preg_match('/\b(1[89]\d\d|2\d\d\d)\b/', $value, $m) === 1) {
                    $this->year = (int) $m[1];
                }
                break;
            case 'compilation':
                $this->compilation = $this->compilation || $value === '1';
                break;
        }
    }

    /** "3/12" → 3; "0" or junk → null. */
    private static function leadingNumber(string $value): ?int
    {
        if (preg_match('/^\s*(\d{1,4})/', $value, $m) !== 1) {
            return null;
        }
        $number = (int) $m[1];

        return $number > 0 ? $number : null;
    }

    /** Valid UTF-8 with control characters and stray NULs removed. */
    private static function clean(string $value): string
    {
        $value = mb_scrub($value, 'UTF-8');

        return (string) preg_replace('/[\x00-\x08\x0B-\x1F\x7F]+/u', '', $value);
    }
}

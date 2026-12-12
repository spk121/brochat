<?php

declare(strict_types=1);

namespace BroChat\Model;

final readonly class Track
{
    public function __construct(
        public int $id,
        public int $albumId,
        public string $path,
        public string $title,
        public string $artist,
        public ?int $discNumber,
        public ?int $trackNumber,
        public ?float $duration,
        public string $mime,
        public int $size,
        public string $albumTitle = '',
        public string $albumArtist = '',
        public bool $albumHasCover = false,
    ) {}

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: (int) $row['id'],
            albumId: (int) $row['album_id'],
            path: (string) $row['path'],
            title: (string) $row['title'],
            artist: (string) $row['artist'],
            discNumber: isset($row['disc_no']) ? (int) $row['disc_no'] : null,
            trackNumber: isset($row['track_no']) ? (int) $row['track_no'] : null,
            duration: isset($row['duration']) ? (float) $row['duration'] : null,
            mime: (string) $row['mime'],
            size: (int) $row['size'],
            albumTitle: (string) ($row['album_title'] ?? ''),
            albumArtist: (string) ($row['album_artist'] ?? ''),
            albumHasCover: (bool) ($row['album_has_cover'] ?? false),
        );
    }
}

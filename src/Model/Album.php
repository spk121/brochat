<?php

declare(strict_types=1);

namespace BroChat\Model;

final readonly class Album
{
    public function __construct(
        public int $id,
        public string $title,
        public string $artist,
        public ?int $year,
        public bool $hasCover,
        public int $trackCount = 0,
    ) {}

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: (int) $row['id'],
            title: (string) $row['title'],
            artist: (string) $row['artist'],
            year: isset($row['year']) ? (int) $row['year'] : null,
            hasCover: (bool) $row['has_cover'],
            trackCount: (int) ($row['track_count'] ?? 0),
        );
    }
}

<?php

declare(strict_types=1);

namespace BroChat\Model;

final readonly class Photo
{
    public function __construct(
        public int $id,
        public int $postId,
        public int $position,
        public string $filename,
        public string $thumbnail,
        public int $width,
        public int $height,
        public string $altText,
    ) {}

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: (int) $row['id'],
            postId: (int) $row['post_id'],
            position: (int) $row['position'],
            filename: (string) $row['filename'],
            thumbnail: (string) $row['thumbnail'],
            width: (int) $row['width'],
            height: (int) $row['height'],
            altText: (string) $row['alt_text'],
        );
    }
}

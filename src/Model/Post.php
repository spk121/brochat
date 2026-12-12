<?php

declare(strict_types=1);

namespace BroChat\Model;

final readonly class Post
{
    /**
     * @param list<Photo> $photos
     * @param list<string> $tags
     */
    public function __construct(
        public int $id,
        public int $userId,
        public string $authorUsername,
        public string $authorDisplayName,
        public string $slug,
        public string $body,
        public string $createdAt,
        public string $updatedAt,
        public array $photos = [],
        public array $tags = [],
    ) {}

    /**
     * @param array<string, mixed> $row
     * @param list<Photo> $photos
     * @param list<string> $tags
     */
    public static function fromRow(array $row, array $photos = [], array $tags = []): self
    {
        return new self(
            id: (int) $row['id'],
            userId: (int) $row['user_id'],
            authorUsername: (string) $row['username'],
            authorDisplayName: (string) $row['display_name'],
            slug: (string) $row['slug'],
            body: (string) $row['body'],
            createdAt: (string) $row['created_at'],
            updatedAt: (string) $row['updated_at'],
            photos: $photos,
            tags: $tags,
        );
    }

    public function isEdited(): bool
    {
        return $this->updatedAt !== $this->createdAt;
    }
}

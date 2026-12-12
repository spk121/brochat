<?php

declare(strict_types=1);

namespace BroChat\Model;

final readonly class ChatMessage
{
    public function __construct(
        public int $id,
        public int $userId,
        public string $username,
        public string $displayName,
        public string $body,
        public string $createdAt,
    ) {}

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: (int) $row['id'],
            userId: (int) $row['user_id'],
            username: (string) $row['username'],
            displayName: (string) $row['display_name'],
            body: (string) $row['body'],
            createdAt: (string) $row['created_at'],
        );
    }
}

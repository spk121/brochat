<?php

declare(strict_types=1);

namespace BroChat\Model;

final readonly class Invite
{
    public function __construct(
        public int $id,
        public string $note,
        public ?int $createdBy,
        public ?string $createdByUsername,
        public string $createdAt,
        public string $expiresAt,
    ) {}

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: (int) $row['id'],
            note: (string) $row['note'],
            createdBy: isset($row['created_by']) ? (int) $row['created_by'] : null,
            createdByUsername: isset($row['created_by_username']) ? (string) $row['created_by_username'] : null,
            createdAt: (string) $row['created_at'],
            expiresAt: (string) $row['expires_at'],
        );
    }
}

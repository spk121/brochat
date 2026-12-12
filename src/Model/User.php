<?php

declare(strict_types=1);

namespace BroChat\Model;

final readonly class User
{
    public function __construct(
        public int $id,
        public string $username,
        public string $displayName,
        public string $bio,
        public bool $isActive,
        public ?int $invitedBy,
        public ?string $lastLoginAt,
        public string $createdAt,
        public int $sessionEpoch = 0,
    ) {}

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            id: (int) $row['id'],
            username: (string) $row['username'],
            displayName: (string) $row['display_name'],
            bio: (string) $row['bio'],
            isActive: (bool) $row['is_active'],
            invitedBy: isset($row['invited_by']) ? (int) $row['invited_by'] : null,
            lastLoginAt: isset($row['last_login_at']) ? (string) $row['last_login_at'] : null,
            createdAt: (string) $row['created_at'],
            sessionEpoch: (int) ($row['session_epoch'] ?? 0),
        );
    }

    public function withSessionEpoch(int $sessionEpoch): self
    {
        return new self(
            $this->id,
            $this->username,
            $this->displayName,
            $this->bio,
            $this->isActive,
            $this->invitedBy,
            $this->lastLoginAt,
            $this->createdAt,
            $sessionEpoch,
        );
    }
}

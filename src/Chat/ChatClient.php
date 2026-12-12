<?php

declare(strict_types=1);

namespace BroChat\Chat;

/**
 * Who is on the other end of an authenticated chat connection.
 */
final readonly class ChatClient
{
    public function __construct(
        public int $userId,
        public string $username,
        public string $displayName,
        public int $sessionEpoch,
    ) {}
}

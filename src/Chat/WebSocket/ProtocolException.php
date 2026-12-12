<?php

declare(strict_types=1);

namespace BroChat\Chat\WebSocket;

/**
 * A peer broke the WebSocket protocol. The connection is closed with $closeCode.
 */
final class ProtocolException extends \RuntimeException
{
    public function __construct(string $message, public readonly int $closeCode)
    {
        parent::__construct($message);
    }
}

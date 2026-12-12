<?php

declare(strict_types=1);

namespace BroChat\Chat\WebSocket;

/**
 * Application callbacks for a WebSocket Server.
 */
interface Handler
{
    /**
     * Decide whether to accept a handshake. Return null to accept, or a reason to refuse with 403.
     */
    public function authorizeHandshake(Handshake $handshake): ?string;

    public function onOpen(Connection $connection): void;

    public function onMessage(Connection $connection, string $message): void;

    /** Called once for every connection that was opened, however it ended. */
    public function onClose(Connection $connection): void;

    /** Called about once a second, and after any batch of socket activity. */
    public function onTick(float $now): void;
}

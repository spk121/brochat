<?php

declare(strict_types=1);

namespace BroChat\Chat\WebSocket;

/**
 * A client's opening request was not a valid WebSocket upgrade.
 */
final class HandshakeException extends \RuntimeException {}

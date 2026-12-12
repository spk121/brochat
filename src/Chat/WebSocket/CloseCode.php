<?php

declare(strict_types=1);

namespace BroChat\Chat\WebSocket;

/**
 * Status codes sent in a close frame (RFC 6455, section 7.4.1).
 */
final class CloseCode
{
    public const int NORMAL = 1000;
    public const int GOING_AWAY = 1001;
    public const int PROTOCOL_ERROR = 1002;
    public const int UNSUPPORTED_DATA = 1003;
    public const int INVALID_PAYLOAD = 1007;
    public const int POLICY_VIOLATION = 1008;
    public const int TOO_BIG = 1009;
    public const int INTERNAL_ERROR = 1011;

    private function __construct() {}
}

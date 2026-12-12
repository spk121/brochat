<?php

declare(strict_types=1);

namespace BroChat\Chat\WebSocket;

enum ConnectionState
{
    /** Waiting for the HTTP upgrade request. */
    case Handshaking;
    /** Messages flow both ways. */
    case Open;
    /** We sent a close frame and are waiting for the peer's. */
    case Closing;
    /** Finished; the socket closes once pending bytes are written. */
    case Closed;
}

<?php

declare(strict_types=1);

namespace BroChat\Chat\WebSocket;

/**
 * One client connection: its socket, buffers and protocol state.
 *
 * The Server feeds received bytes in with receive() and drains outgoing
 * bytes with takeOutgoing(). Everything else here is protocol bookkeeping.
 */
final class Connection
{
    public const int MAX_MESSAGE_BYTES = 64 * 1024;
    /** A client this far behind on reading is dropped rather than buffered for. */
    public const int MAX_OUTGOING_BYTES = 1024 * 1024;

    private static int $nextId = 1;

    public readonly int $id;
    private ConnectionState $state = ConnectionState::Handshaking;
    private string $inbound = '';
    private string $outbound = '';
    /** Opcode and payload of a fragmented message being reassembled. */
    private ?int $fragmentOpcode = null;
    private string $fragments = '';
    private float $lastHeard;
    private bool $awaitingPong = false;
    private bool $closedLocally = false;

    /** Application data, such as the authenticated user. */
    public mixed $attachment = null;

    /**
     * @param resource $stream
     */
    public function __construct(
        public readonly mixed $stream,
        public readonly string $peer,
        public readonly float $createdAt,
    ) {
        $now = $createdAt;
        $this->id = self::$nextId++;
        $this->lastHeard = $now;
    }

    public function state(): ConnectionState
    {
        return $this->state;
    }

    public function isOpen(): bool
    {
        return $this->state === ConnectionState::Open;
    }

    /**
     * Whether messages decoded alongside the current state change should still be
     * delivered: yes while open, and when the peer sent them just before its own
     * close; no once this side has started closing.
     */
    public function acceptsMessages(): bool
    {
        return $this->state === ConnectionState::Open
            || ($this->state === ConnectionState::Closed && !$this->closedLocally);
    }

    /**
     * Process bytes from the socket.
     *
     * While handshaking, returns the complete request head once it has arrived.
     * Once open, returns the complete text messages received.
     *
     * @return list<string>
     * @throws ProtocolException|HandshakeException
     */
    public function receive(string $bytes, float $now): array
    {
        if ($this->state === ConnectionState::Closed) {
            return [];  // nothing more to hear; just finishing writing
        }
        $this->inbound .= $bytes;
        if ($this->state === ConnectionState::Open) {
            // Only an open connection's traffic counts as signs of life. Handshake and
            // close deadlines are fixed, so trickling bytes can't hold a socket open.
            $this->lastHeard = $now;
            $this->awaitingPong = false;
        }

        if ($this->state === ConnectionState::Handshaking) {
            $end = strpos($this->inbound, "\r\n\r\n");
            if ($end === false) {
                if (strlen($this->inbound) > Handshake::MAX_REQUEST_BYTES) {
                    throw new HandshakeException('Request head too large.');
                }

                return [];
            }
            $head = substr($this->inbound, 0, $end + 4);
            $this->inbound = substr($this->inbound, $end + 4);

            return [$head];
        }

        $messages = [];
        try {
            while ($this->state !== ConnectionState::Closed
                && ($frame = Frame::decode($this->inbound, self::MAX_MESSAGE_BYTES)) !== null) {
                $message = $this->handleFrame($frame);
                if ($message !== null && $this->state === ConnectionState::Open) {
                    $messages[] = $message;
                }
            }
        } catch (ProtocolException $e) {
            // Nothing after a protocol error can be trusted or needs keeping.
            $this->inbound = '';
            $this->fragments = '';
            $this->fragmentOpcode = null;

            throw $e;
        }

        return $messages;
    }

    public function completeHandshake(Handshake $handshake): void
    {
        $this->outbound .= $handshake->response();
        $this->state = ConnectionState::Open;
    }

    public function rejectHandshake(int $status, string $reason): void
    {
        $this->outbound .= Handshake::rejection($status, $reason);
        $this->state = ConnectionState::Closed;
        $this->closedLocally = true;
    }

    public function sendText(string $text): void
    {
        if ($this->state === ConnectionState::Open) {
            $this->enqueue((new Frame(Frame::TEXT, $text))->encode());
        }
    }

    /**
     * Start the closing handshake. The socket is closed once the peer replies,
     * or by the server's timeout if it never does.
     */
    public function close(int $code = CloseCode::NORMAL, string $reason = ''): void
    {
        if ($this->state !== ConnectionState::Open) {
            return;
        }
        // Close reasons are limited to 123 bytes so the frame stays under 125.
        $reason = mb_strcut($reason, 0, 123, 'UTF-8');
        $this->state = ConnectionState::Closing;
        $this->closedLocally = true;
        $this->enqueue((new Frame(Frame::CLOSE, pack('n', $code) . $reason))->encode());
    }

    /**
     * Ping a quiet connection, and report whether it has been silent so long it should be dropped.
     */
    public function checkAlive(float $now, float $pingAfter, float $dropAfter): bool
    {
        $silence = $now - $this->lastHeard;
        if ($silence > $dropAfter) {
            return false;
        }
        if ($this->state === ConnectionState::Open && $silence > $pingAfter && !$this->awaitingPong) {
            $this->awaitingPong = true;
            $this->enqueue((new Frame(Frame::PING, 'brochat'))->encode());
        }

        return true;
    }

    public function hasOutgoing(): bool
    {
        return $this->outbound !== '';
    }

    /** Bytes waiting to be written. Call acknowledgeWritten() with how many were sent. */
    public function outgoing(): string
    {
        return $this->outbound;
    }

    public function acknowledgeWritten(int $bytes): void
    {
        $this->outbound = (string) substr($this->outbound, $bytes);
    }

    /** True once everything has been said and the socket can be closed. */
    public function isFinished(): bool
    {
        return $this->state === ConnectionState::Closed && $this->outbound === '';
    }

    public function markClosed(): void
    {
        if ($this->state !== ConnectionState::Closed) {
            $this->state = ConnectionState::Closed;
            $this->closedLocally = true;
        }
    }

    /**
     * Queue bytes for the socket, or give up on a client that has stopped reading.
     */
    private function enqueue(string $bytes): void
    {
        if (strlen($this->outbound) + strlen($bytes) > self::MAX_OUTGOING_BYTES) {
            $this->outbound = '';
            $this->markClosed();  // isFinished() is now true: the server drops the socket

            return;
        }
        $this->outbound .= $bytes;
    }

    /**
     * @throws ProtocolException
     */
    private function handleFrame(Frame $frame): ?string
    {
        switch ($frame->opcode) {
            case Frame::PING:
                $this->enqueue((new Frame(Frame::PONG, $frame->payload))->encode());

                return null;
            case Frame::PONG:
                return null;
            case Frame::CLOSE:
                if ($this->state === ConnectionState::Open) {
                    $code = self::closeCode($frame->payload);
                    // Echo the peer's status code back, as the RFC asks.
                    $this->enqueue((new Frame(Frame::CLOSE, $code === null ? '' : pack('n', $code)))->encode());
                }
                $this->state = ConnectionState::Closed;

                return null;
            case Frame::BINARY:
                throw new ProtocolException('Only text messages are accepted.', CloseCode::UNSUPPORTED_DATA);
            case Frame::TEXT:
                if ($this->fragmentOpcode !== null) {
                    throw new ProtocolException('New message started before the last one finished.', CloseCode::PROTOCOL_ERROR);
                }
                if (!$frame->fin) {
                    $this->fragmentOpcode = Frame::TEXT;
                    $this->fragments = $frame->payload;

                    return null;
                }

                return self::validText($frame->payload);
            default: // CONTINUATION
                if ($this->fragmentOpcode === null) {
                    throw new ProtocolException('Continuation frame with nothing to continue.', CloseCode::PROTOCOL_ERROR);
                }
                $this->fragments .= $frame->payload;
                if (strlen($this->fragments) > self::MAX_MESSAGE_BYTES) {
                    throw new ProtocolException('Message too big.', CloseCode::TOO_BIG);
                }
                if (!$frame->fin) {
                    return null;
                }
                $message = $this->fragments;
                $this->fragmentOpcode = null;
                $this->fragments = '';

                return self::validText($message);
        }
    }

    /**
     * The status code of a well-formed close payload (RFC 6455 sections 5.5.1 and 7.4), or null if it has none.
     *
     * @throws ProtocolException
     */
    private static function closeCode(string $payload): ?int
    {
        if ($payload === '') {
            return null;
        }
        if (strlen($payload) === 1) {
            throw new ProtocolException('Close payload of one byte.', CloseCode::PROTOCOL_ERROR);
        }
        $code = (ord($payload[0]) << 8) | ord($payload[1]);
        $sendable = ($code >= 1000 && $code <= 1003) || ($code >= 1007 && $code <= 1014) || ($code >= 3000 && $code <= 4999);
        if (!$sendable) {
            throw new ProtocolException("Close code {$code} may not be sent.", CloseCode::PROTOCOL_ERROR);
        }
        self::validText(substr($payload, 2));

        return $code;
    }

    /**
     * @throws ProtocolException
     */
    private static function validText(string $text): string
    {
        if (!mb_check_encoding($text, 'UTF-8')) {
            throw new ProtocolException('Text messages must be UTF-8.', CloseCode::INVALID_PAYLOAD);
        }

        return $text;
    }
}

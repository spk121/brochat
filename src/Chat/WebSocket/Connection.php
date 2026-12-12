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

    /** Application data, such as the authenticated user. */
    public mixed $attachment = null;

    /**
     * @param resource $stream
     */
    public function __construct(
        public readonly mixed $stream,
        public readonly string $peer,
        float $now,
    ) {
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
        $this->inbound .= $bytes;
        $this->lastHeard = $now;
        $this->awaitingPong = false;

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
        while ($this->state !== ConnectionState::Closed
            && ($frame = Frame::decode($this->inbound, self::MAX_MESSAGE_BYTES)) !== null) {
            $message = $this->handleFrame($frame);
            if ($message !== null) {
                $messages[] = $message;
            }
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
    }

    public function sendText(string $text): void
    {
        if ($this->state === ConnectionState::Open) {
            $this->outbound .= (new Frame(Frame::TEXT, $text))->encode();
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
        $this->outbound .= (new Frame(Frame::CLOSE, pack('n', $code) . substr($reason, 0, 123)))->encode();
        $this->state = ConnectionState::Closing;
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
            $this->outbound .= (new Frame(Frame::PING, 'brochat'))->encode();
            $this->awaitingPong = true;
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
        $this->state = ConnectionState::Closed;
    }

    /**
     * @throws ProtocolException
     */
    private function handleFrame(Frame $frame): ?string
    {
        switch ($frame->opcode) {
            case Frame::PING:
                $this->outbound .= (new Frame(Frame::PONG, $frame->payload))->encode();

                return null;
            case Frame::PONG:
                return null;
            case Frame::CLOSE:
                if ($this->state === ConnectionState::Open) {
                    // Echo the peer's status code back, as the RFC asks.
                    $this->outbound .= (new Frame(Frame::CLOSE, substr($frame->payload, 0, 2)))->encode();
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

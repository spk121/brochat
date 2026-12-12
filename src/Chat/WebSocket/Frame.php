<?php

declare(strict_types=1);

namespace BroChat\Chat\WebSocket;

/**
 * One WebSocket frame (RFC 6455, section 5).
 *
 *    0                   1                   2                   3
 *    0 1 2 3 4 5 6 7 8 9 0 1 2 3 4 5 6 7 8 9 0 1 2 3 4 5 6 7 8 9 0 1
 *   +-+-+-+-+-------+-+-------------+-------------------------------+
 *   |F|R|R|R| opcode|M| Payload len |    Extended payload length    |
 *   |I|S|S|S|  (4)  |A|     (7)     |             (16/64)           |
 *   |N|V|V|V|       |S|             |   (if payload len==126/127)   |
 *   | |1|2|3|       |K|             |                               |
 *   +-+-+-+-+-------+-+-------------+ - - - - - - - - - - - - - - - +
 *   |     Extended payload length continued, if payload len == 127  |
 *   + - - - - - - - - - - - - - - - +-------------------------------+
 *   |                               |Masking-key, if MASK set to 1  |
 *   +-------------------------------+-------------------------------+
 *   | Masking-key (continued)       |          Payload Data         |
 *   +-------------------------------- - - - - - - - - - - - - - - - +
 */
final readonly class Frame
{
    public const int CONTINUATION = 0x0;
    public const int TEXT = 0x1;
    public const int BINARY = 0x2;
    public const int CLOSE = 0x8;
    public const int PING = 0x9;
    public const int PONG = 0xA;

    public function __construct(
        public int $opcode,
        public string $payload = '',
        public bool $fin = true,
    ) {}

    public function isControl(): bool
    {
        return ($this->opcode & 0x8) !== 0;
    }

    /**
     * Encode a frame for sending. Servers send unmasked frames; clients must mask.
     */
    public function encode(bool $mask = false): string
    {
        $length = strlen($this->payload);
        $head = chr(($this->fin ? 0x80 : 0) | $this->opcode);
        $maskBit = $mask ? 0x80 : 0;

        if ($length < 126) {
            $head .= chr($maskBit | $length);
        } elseif ($length <= 0xFFFF) {
            $head .= chr($maskBit | 126) . pack('n', $length);
        } else {
            $head .= chr($maskBit | 127) . pack('J', $length);
        }

        if (!$mask) {
            return $head . $this->payload;
        }
        $key = random_bytes(4);

        return $head . $key . self::applyMask($this->payload, $key);
    }

    /**
     * Decode one frame from the front of $buffer.
     *
     * @param string $buffer bytes received so far; the decoded frame is removed from the front
     * @param bool $requireMask true on the server: RFC 6455 requires clients to mask every frame
     * @return ?self null if $buffer does not yet hold a whole frame
     * @throws ProtocolException on a frame the protocol forbids
     */
    public static function decode(string &$buffer, int $maxPayload, bool $requireMask = true): ?self
    {
        $available = strlen($buffer);
        if ($available < 2) {
            return null;
        }

        $first = ord($buffer[0]);
        $second = ord($buffer[1]);
        $fin = ($first & 0x80) !== 0;
        $opcode = $first & 0x0F;
        $masked = ($second & 0x80) !== 0;
        $length = $second & 0x7F;
        $offset = 2;

        if (($first & 0x70) !== 0) {
            throw new ProtocolException('Reserved bits set without an extension.', CloseCode::PROTOCOL_ERROR);
        }
        if (!in_array($opcode, [self::CONTINUATION, self::TEXT, self::BINARY, self::CLOSE, self::PING, self::PONG], true)) {
            throw new ProtocolException("Unknown opcode {$opcode}.", CloseCode::PROTOCOL_ERROR);
        }
        if ($requireMask && !$masked) {
            throw new ProtocolException('Client frames must be masked.', CloseCode::PROTOCOL_ERROR);
        }

        if ($length === 126) {
            if ($available < 4) {
                return null;
            }
            $length = self::bigEndian(substr($buffer, 2, 2));
            $offset = 4;
        } elseif ($length === 127) {
            if ($available < 10) {
                return null;
            }
            $length = self::bigEndian(substr($buffer, 2, 8));
            $offset = 10;
            if ($length < 0) {
                throw new ProtocolException('Payload length has its top bit set.', CloseCode::PROTOCOL_ERROR);
            }
        }

        if (($opcode & 0x8) !== 0 && ($length > 125 || !$fin)) {
            throw new ProtocolException('Control frames must be short and unfragmented.', CloseCode::PROTOCOL_ERROR);
        }
        if ($length > $maxPayload) {
            throw new ProtocolException('Message too big.', CloseCode::TOO_BIG);
        }

        $keyLength = $masked ? 4 : 0;
        if ($available < $offset + $keyLength + $length) {
            return null;
        }

        $payload = substr($buffer, $offset + $keyLength, $length);
        if ($masked) {
            $payload = self::applyMask($payload, substr($buffer, $offset, 4));
        }
        $buffer = substr($buffer, $offset + $keyLength + $length);

        return new self($opcode, $payload, $fin);
    }

    /**
     * XOR the payload with the 4-byte key, repeated. Masking and unmasking are the same operation.
     */
    private static function applyMask(string $payload, string $key): string
    {
        $length = strlen($payload);
        if ($length === 0) {
            return '';
        }

        return $payload ^ substr(str_repeat($key, intdiv($length, 4) + 1), 0, $length);
    }

    /**
     * An unsigned big-endian integer; with 8 bytes and the top bit set this overflows to negative.
     */
    private static function bigEndian(string $bytes): int
    {
        $value = 0;
        foreach (str_split($bytes) as $byte) {
            $value = ($value << 8) | ord($byte);
        }

        return $value;
    }
}

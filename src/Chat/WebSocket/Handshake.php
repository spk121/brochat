<?php

declare(strict_types=1);

namespace BroChat\Chat\WebSocket;

/**
 * The HTTP/1.1 Upgrade handshake that opens a WebSocket (RFC 6455, section 4).
 */
final class Handshake
{
    /** Fixed GUID from RFC 6455 that is appended to the client's key. */
    private const string GUID = '258EAFA5-E914-47DA-95CA-C5AB0DC85B11';

    /** Longest request head we will buffer before giving up on a client. */
    public const int MAX_REQUEST_BYTES = 8192;

    /**
     * @param array<string, string> $headers lower-cased header names
     */
    private function __construct(
        public readonly string $path,
        public readonly array $headers,
    ) {}

    /**
     * Parse a complete request head (everything up to and including the blank line).
     *
     * @throws HandshakeException if it is not a valid WebSocket upgrade request
     */
    public static function parse(string $head): self
    {
        $lines = explode("\r\n", rtrim($head, "\r\n"));
        $requestLine = (string) array_shift($lines);
        if (preg_match('#^GET (\S+) HTTP/1\.1$#', $requestLine, $m) !== 1) {
            throw new HandshakeException('Expected "GET <path> HTTP/1.1".');
        }

        $headers = [];
        foreach ($lines as $line) {
            $colon = strpos($line, ':');
            if ($colon === false) {
                throw new HandshakeException('Malformed header line.');
            }
            $name = strtolower(trim(substr($line, 0, $colon)));
            $value = trim(substr($line, $colon + 1));
            // Repeated headers are joined, as HTTP allows.
            $headers[$name] = isset($headers[$name]) ? "{$headers[$name]}, {$value}" : $value;
        }

        $handshake = new self((string) parse_url($m[1], PHP_URL_PATH), $headers);
        $handshake->validate();

        return $handshake;
    }

    public function header(string $name): string
    {
        return $this->headers[strtolower($name)] ?? '';
    }

    /**
     * The 101 response that completes the handshake.
     */
    public function response(): string
    {
        return "HTTP/1.1 101 Switching Protocols\r\n"
            . "Upgrade: websocket\r\n"
            . "Connection: Upgrade\r\n"
            . 'Sec-WebSocket-Accept: ' . self::acceptKey($this->header('Sec-WebSocket-Key')) . "\r\n"
            . "\r\n";
    }

    public static function acceptKey(string $clientKey): string
    {
        return base64_encode(sha1($clientKey . self::GUID, true));
    }

    /**
     * A plain HTTP error for clients that fail the handshake.
     */
    public static function rejection(int $status, string $reason): string
    {
        return "HTTP/1.1 {$status} {$reason}\r\nContent-Length: 0\r\nConnection: close\r\n\r\n";
    }

    private function validate(): void
    {
        if (!self::listContains($this->header('Upgrade'), 'websocket')) {
            throw new HandshakeException('Missing "Upgrade: websocket".');
        }
        if (!self::listContains($this->header('Connection'), 'upgrade')) {
            throw new HandshakeException('Missing "Connection: Upgrade".');
        }
        if ($this->header('Sec-WebSocket-Version') !== '13') {
            throw new HandshakeException('Only WebSocket version 13 is supported.');
        }
        $key = base64_decode($this->header('Sec-WebSocket-Key'), true);
        if ($key === false || strlen($key) !== 16) {
            throw new HandshakeException('Sec-WebSocket-Key must be 16 bytes, base64-encoded.');
        }
    }

    /** Case-insensitive search of a comma-separated header value, such as "keep-alive, Upgrade". */
    private static function listContains(string $value, string $token): bool
    {
        foreach (explode(',', $value) as $item) {
            if (strcasecmp(trim($item), $token) === 0) {
                return true;
            }
        }

        return false;
    }
}

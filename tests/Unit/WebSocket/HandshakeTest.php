<?php

declare(strict_types=1);

namespace BroChat\Tests\Unit\WebSocket;

use BroChat\Chat\WebSocket\Handshake;
use BroChat\Chat\WebSocket\HandshakeException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class HandshakeTest extends TestCase
{
    private const string REQUEST = "GET /chat/socket?x=1 HTTP/1.1\r\n"
        . "Host: bro.example\r\n"
        . "Upgrade: websocket\r\n"
        . "Connection: keep-alive, Upgrade\r\n"
        . "Origin: https://bro.example\r\n"
        . "Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\n"
        . "Sec-WebSocket-Version: 13\r\n\r\n";

    public function testAcceptKeyMatchesTheRfcExample(): void
    {
        // RFC 6455, section 1.3.
        self::assertSame('s3pPLMBiTxaQ9kYGzzhZRbK+xOo=', Handshake::acceptKey('dGhlIHNhbXBsZSBub25jZQ=='));
    }

    public function testParsesAValidRequest(): void
    {
        $handshake = Handshake::parse(self::REQUEST);

        self::assertSame('/chat/socket', $handshake->path);
        self::assertSame('https://bro.example', $handshake->header('ORIGIN'));
        self::assertStringStartsWith("HTTP/1.1 101 Switching Protocols\r\n", $handshake->response());
        self::assertStringContainsString("Sec-WebSocket-Accept: s3pPLMBiTxaQ9kYGzzhZRbK+xOo=\r\n", $handshake->response());
        self::assertStringEndsWith("\r\n\r\n", $handshake->response());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function brokenRequests(): iterable
    {
        yield 'POST' => ['GET /chat', 'POST /chat'];
        yield 'HTTP/1.0' => ['HTTP/1.1', 'HTTP/1.0'];
        yield 'no upgrade' => ["Upgrade: websocket\r\n", ''];
        yield 'not upgrade connection' => ['Connection: keep-alive, Upgrade', 'Connection: keep-alive'];
        yield 'old version' => ['Sec-WebSocket-Version: 13', 'Sec-WebSocket-Version: 8'];
        yield 'short key' => ['dGhlIHNhbXBsZSBub25jZQ==', 'c2hvcnQ='];
        yield 'header without colon' => ["Host: bro.example\r\n", "Host bro.example\r\n"];
    }

    #[DataProvider('brokenRequests')]
    public function testRejectsInvalidRequests(string $search, string $replace): void
    {
        $this->expectException(HandshakeException::class);
        Handshake::parse(str_replace($search, $replace, self::REQUEST));
    }

    public function testRejectionIsPlainHttp(): void
    {
        self::assertSame(
            "HTTP/1.1 403 Forbidden\r\nContent-Length: 0\r\nConnection: close\r\n\r\n",
            Handshake::rejection(403, 'Forbidden'),
        );
    }
}

<?php

declare(strict_types=1);

namespace BroChat\Tests\Unit\WebSocket;

use BroChat\Chat\WebSocket\CloseCode;
use BroChat\Chat\WebSocket\Connection;
use BroChat\Chat\WebSocket\ConnectionState;
use BroChat\Chat\WebSocket\Frame;
use BroChat\Chat\WebSocket\Handshake;
use BroChat\Chat\WebSocket\ProtocolException;
use PHPUnit\Framework\TestCase;

final class ConnectionTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $stream = fopen('php://memory', 'r+');
        self::assertIsResource($stream);
        $this->connection = new Connection($stream, 'test', 0.0);
    }

    public function testHandshakeArrivesInPieces(): void
    {
        $request = "GET / HTTP/1.1\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
            . "Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\nSec-WebSocket-Version: 13\r\n\r\n";

        self::assertSame([], $this->connection->receive(substr($request, 0, 20), 0.0));
        $heads = $this->connection->receive(substr($request, 20), 0.0);
        self::assertSame([$request], $heads);

        $this->connection->completeHandshake(Handshake::parse($heads[0]));
        self::assertTrue($this->connection->isOpen());
        self::assertStringStartsWith('HTTP/1.1 101', $this->connection->outgoing());
    }

    public function testTextMessagesAndFragments(): void
    {
        $this->open();
        $bytes = self::client(Frame::TEXT, 'one')
            . self::client(Frame::TEXT, 'tw', fin: false)
            . self::client(Frame::PING, 'are you there')  // control frames may interleave
            . self::client(Frame::CONTINUATION, 'o');

        self::assertSame(['one', 'two'], $this->connection->receive($bytes, 1.0));
        self::assertSame((new Frame(Frame::PONG, 'are you there'))->encode(), $this->connection->outgoing());
    }

    public function testSendText(): void
    {
        $this->open();
        $this->connection->sendText('hi');

        self::assertSame("\x81\x02hi", $this->connection->outgoing());
    }

    public function testClientCloseIsEchoed(): void
    {
        $this->open();

        $this->connection->receive(self::client(Frame::CLOSE, pack('n', CloseCode::NORMAL) . 'bye'), 1.0);

        self::assertSame(ConnectionState::Closed, $this->connection->state());
        self::assertSame((new Frame(Frame::CLOSE, pack('n', CloseCode::NORMAL)))->encode(), $this->connection->outgoing());
        $this->connection->acknowledgeWritten(strlen($this->connection->outgoing()));
        self::assertTrue($this->connection->isFinished());
    }

    public function testServerCloseWaitsForTheClientsReply(): void
    {
        $this->open();

        $this->connection->close(CloseCode::POLICY_VIOLATION, 'Switched off');
        self::assertSame(ConnectionState::Closing, $this->connection->state());
        $this->connection->sendText('ignored');
        self::assertSame((new Frame(Frame::CLOSE, pack('n', 1008) . 'Switched off'))->encode(), $this->connection->outgoing());

        $this->connection->receive(self::client(Frame::CLOSE, pack('n', 1008)), 1.0);
        self::assertSame(ConnectionState::Closed, $this->connection->state());
    }

    public function testInvalidUtf8IsRejected(): void
    {
        $this->open();

        try {
            $this->connection->receive(self::client(Frame::TEXT, "\xC3\x28"), 1.0);
            self::fail('Expected a ProtocolException');
        } catch (ProtocolException $e) {
            self::assertSame(CloseCode::INVALID_PAYLOAD, $e->closeCode);
        }
    }

    public function testBinaryAndStrayContinuationsAreRejected(): void
    {
        foreach ([self::client(Frame::BINARY, 'x'), self::client(Frame::CONTINUATION, 'x')] as $bytes) {
            $this->setUp();
            $this->open();
            try {
                $this->connection->receive($bytes, 1.0);
                self::fail('Expected a ProtocolException');
            } catch (ProtocolException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testKeepAlivePingsThenDrops(): void
    {
        $this->open();

        self::assertTrue($this->connection->checkAlive(10.0, 30.0, 75.0));
        self::assertFalse($this->connection->hasOutgoing());

        self::assertTrue($this->connection->checkAlive(31.0, 30.0, 75.0));
        self::assertSame((new Frame(Frame::PING, 'brochat'))->encode(), $this->connection->outgoing());
        $this->connection->acknowledgeWritten(strlen($this->connection->outgoing()));

        self::assertTrue($this->connection->checkAlive(40.0, 30.0, 75.0));
        self::assertFalse($this->connection->hasOutgoing(), 'Only one ping while waiting');
        self::assertFalse($this->connection->checkAlive(76.0, 30.0, 75.0));
    }

    private function open(): void
    {
        $this->connection->completeHandshake(Handshake::parse(
            "GET / HTTP/1.1\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
            . "Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\nSec-WebSocket-Version: 13\r\n\r\n",
        ));
        $this->connection->acknowledgeWritten(strlen($this->connection->outgoing()));
    }

    private static function client(int $opcode, string $payload, bool $fin = true): string
    {
        return (new Frame($opcode, $payload, $fin))->encode(mask: true);
    }
}

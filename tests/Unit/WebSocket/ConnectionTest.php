<?php

declare(strict_types=1);

namespace BroChat\Tests\Unit\WebSocket;

use BroChat\Chat\WebSocket\CloseCode;
use BroChat\Chat\WebSocket\Connection;
use BroChat\Chat\WebSocket\ConnectionState;
use BroChat\Chat\WebSocket\Frame;
use BroChat\Chat\WebSocket\Handshake;
use BroChat\Chat\WebSocket\ProtocolException;
use PHPUnit\Framework\Attributes\DataProvider;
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

    public function testTextJustBeforeTheClientsCloseIsDelivered(): void
    {
        $this->open();

        $received = $this->connection->receive(self::client(Frame::TEXT, 'bye') . self::client(Frame::CLOSE, ''), 1.0);

        self::assertSame(['bye'], $received);
        self::assertTrue($this->connection->acceptsMessages(), 'The peer closed; its last words still count');
        self::assertSame((new Frame(Frame::CLOSE, ''))->encode(), $this->connection->outgoing());
    }

    public function testNothingIsDeliveredOnceTheServerIsClosing(): void
    {
        $this->open();
        $this->connection->close();

        self::assertSame([], $this->connection->receive(self::client(Frame::TEXT, 'late'), 1.0));
        self::assertFalse($this->connection->acceptsMessages());
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function badClosePayloads(): iterable
    {
        yield 'one byte' => ["\x03", CloseCode::PROTOCOL_ERROR];
        yield 'reserved 1005' => [pack('n', 1005), CloseCode::PROTOCOL_ERROR];
        yield 'unassigned 2000' => [pack('n', 2000), CloseCode::PROTOCOL_ERROR];
        yield 'bad UTF-8 reason' => [pack('n', 1000) . "\xC3\x28", CloseCode::INVALID_PAYLOAD];
    }

    #[DataProvider('badClosePayloads')]
    public function testInvalidClosePayloadsAreRejected(string $payload, int $code): void
    {
        $this->open();

        try {
            $this->connection->receive(self::client(Frame::CLOSE, $payload), 1.0);
            self::fail('Expected a ProtocolException');
        } catch (ProtocolException $e) {
            self::assertSame($code, $e->closeCode);
        }
        self::assertFalse($this->connection->hasOutgoing(), 'The bad payload is not echoed');
    }

    public function testProtocolErrorsDiscardBufferedInput(): void
    {
        $this->open();

        try {
            // A bad frame followed by a valid one in the same read.
            $this->connection->receive(self::client(Frame::BINARY, 'x') . self::client(Frame::TEXT, 'after'), 1.0);
            self::fail('Expected a ProtocolException');
        } catch (ProtocolException) {
        }
        $this->connection->close(CloseCode::UNSUPPORTED_DATA);
        $this->connection->acknowledgeWritten(strlen($this->connection->outgoing()));

        // Only the close reply matters now; the old buffered frame is gone.
        self::assertSame([], $this->connection->receive(self::client(Frame::CLOSE, pack('n', 1000)), 2.0));
        self::assertSame(ConnectionState::Closed, $this->connection->state());
    }

    public function testClientsThatStopReadingAreDropped(): void
    {
        $this->open();
        $chunk = str_repeat('x', 60 * 1024);

        for ($i = 0; $i < 20 && !$this->connection->isFinished(); $i++) {
            $this->connection->sendText($chunk);
        }

        self::assertTrue($this->connection->isFinished());
        self::assertFalse($this->connection->hasOutgoing());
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

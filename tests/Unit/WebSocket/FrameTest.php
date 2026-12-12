<?php

declare(strict_types=1);

namespace BroChat\Tests\Unit\WebSocket;

use BroChat\Chat\WebSocket\CloseCode;
use BroChat\Chat\WebSocket\Frame;
use BroChat\Chat\WebSocket\ProtocolException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FrameTest extends TestCase
{
    public function testEncodesTheRfcExamples(): void
    {
        // RFC 6455, section 5.7: an unmasked "Hello".
        self::assertSame("\x81\x05Hello", (new Frame(Frame::TEXT, 'Hello'))->encode());
        // A fragmented "Hel" + "lo".
        self::assertSame("\x01\x03Hel", (new Frame(Frame::TEXT, 'Hel', fin: false))->encode());
        self::assertSame("\x80\x02lo", (new Frame(Frame::CONTINUATION, 'lo'))->encode());
    }

    public function testDecodesTheRfcMaskedExample(): void
    {
        // RFC 6455, section 5.7: a masked "Hello".
        $buffer = "\x81\x85\x37\xfa\x21\x3d\x7f\x9f\x4d\x51\x58" . 'next';

        $frame = Frame::decode($buffer, 1024);

        self::assertNotNull($frame);
        self::assertSame([Frame::TEXT, 'Hello', true], [$frame->opcode, $frame->payload, $frame->fin]);
        self::assertSame('next', $buffer, 'Only the frame is consumed');
    }

    /**
     * @return iterable<string, array{int, int}>
     */
    public static function lengths(): iterable
    {
        // [payload length, expected header length without mask]
        yield 'empty' => [0, 2];
        yield '7-bit max' => [125, 2];
        yield '16-bit min' => [126, 4];
        yield '16-bit max' => [65535, 4];
        yield '64-bit' => [65536, 10];
    }

    #[DataProvider('lengths')]
    public function testMaskedRoundTripAtLengthBoundaries(int $length, int $headerLength): void
    {
        $payload = str_repeat('a', $length) ^ str_repeat(random_bytes(1), $length);
        self::assertSame($headerLength + $length, strlen((new Frame(Frame::BINARY, $payload))->encode()));

        $buffer = (new Frame(Frame::BINARY, $payload))->encode(mask: true);
        $frame = Frame::decode($buffer, 1 << 20);

        self::assertSame($payload, $frame?->payload);
        self::assertSame('', $buffer);
    }

    public function testPartialFramesWaitForMoreBytes(): void
    {
        $whole = (new Frame(Frame::TEXT, str_repeat('x', 300)))->encode(mask: true);

        foreach ([1, 3, 7, strlen($whole) - 1] as $cut) {
            $buffer = substr($whole, 0, $cut);
            self::assertNull(Frame::decode($buffer, 1024), "Cut at {$cut}");
            self::assertSame($cut, strlen($buffer), 'Nothing consumed');
        }
    }

    /**
     * @return iterable<string, array{string, int}>
     */
    public static function forbiddenFrames(): iterable
    {
        yield 'unmasked client frame' => [(new Frame(Frame::TEXT, 'hi'))->encode(), CloseCode::PROTOCOL_ERROR];
        yield 'reserved bit' => ["\xC1\x80abcd", CloseCode::PROTOCOL_ERROR];
        yield 'unknown opcode' => ["\x83\x80abcd", CloseCode::PROTOCOL_ERROR];
        yield 'long ping' => [(new Frame(Frame::PING, str_repeat('p', 126)))->encode(mask: true), CloseCode::PROTOCOL_ERROR];
        yield 'fragmented ping' => [(new Frame(Frame::PING, 'p', fin: false))->encode(mask: true), CloseCode::PROTOCOL_ERROR];
        yield 'too big' => [(new Frame(Frame::TEXT, str_repeat('x', 2000)))->encode(mask: true), CloseCode::TOO_BIG];
    }

    #[DataProvider('forbiddenFrames')]
    public function testRejectsForbiddenFrames(string $buffer, int $closeCode): void
    {
        try {
            Frame::decode($buffer, 1024);
            self::fail('Expected a ProtocolException');
        } catch (ProtocolException $e) {
            self::assertSame($closeCode, $e->closeCode);
        }
    }

    public function testTooBigIsRejectedFromTheHeaderAlone(): void
    {
        // A 1 GB length announced in the header: refuse without waiting for the payload.
        $buffer = "\x81\xFF" . pack('J', 1 << 30) . 'mask';

        $this->expectException(ProtocolException::class);
        Frame::decode($buffer, 1024);
    }
}

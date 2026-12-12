<?php

declare(strict_types=1);

namespace BroChat\Tests\Unit;

use BroChat\Http\FileResponse;
use BroChat\Http\Request;
use BroChat\Tests\TempDirectory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FileResponseTest extends TestCase
{
    use TempDirectory;

    /**
     * @return iterable<string, array{string, array{int, int}|false|null}>
     */
    public static function ranges(): iterable
    {
        yield 'none' => ['', null];
        yield 'from start' => ['bytes=0-99', [0, 99]];
        yield 'open ended' => ['bytes=100-', [100, 999]];
        yield 'suffix' => ['bytes=-100', [900, 999]];
        yield 'suffix longer than file' => ['bytes=-5000', [0, 999]];
        yield 'end past the file' => ['bytes=990-5000', [990, 999]];
        yield 'start past the file' => ['bytes=1000-', false];
        yield 'backwards' => ['bytes=50-10', false];
        yield 'empty suffix' => ['bytes=-0', false];
        yield 'several ranges: whole file' => ['bytes=0-1,5-9', null];
        yield 'nonsense' => ['lines=1-2', null];
    }

    /**
     * @param array{int, int}|false|null $expected
     */
    #[DataProvider('ranges')]
    public function testRangeParsing(string $header, array|false|null $expected): void
    {
        self::assertSame($expected, FileResponse::range($header, 1000));
    }

    public function testStreamsTheRequestedBytes(): void
    {
        $file = $this->makeTempDirectory() . '/song.mp3';
        file_put_contents($file, implode('', range('a', 'z')));

        $whole = FileResponse::create(new Request('GET', '/'), $file, 'audio/mpeg');
        self::assertSame(200, $whole->status);
        self::assertSame('26', $whole->headers['Content-Length']);
        self::assertSame('abcdefghijklmnopqrstuvwxyz', $whole->streamedBody());

        $part = FileResponse::create(new Request('GET', '/', server: ['HTTP_RANGE' => 'bytes=3-5']), $file, 'audio/mpeg');
        self::assertSame(206, $part->status);
        self::assertSame('bytes 3-5/26', $part->headers['Content-Range']);
        self::assertSame('def', $part->streamedBody());

        $bad = FileResponse::create(new Request('GET', '/', server: ['HTTP_RANGE' => 'bytes=99-']), $file, 'audio/mpeg');
        self::assertSame(416, $bad->status);
        self::assertSame('bytes */26', $bad->headers['Content-Range']);
    }

    public function testHandsOffToNginx(): void
    {
        $response = FileResponse::create(new Request('GET', '/'), '/nonexistent', 'audio/flac', '/_music/a%20b/c.flac');

        self::assertSame('/_music/a%20b/c.flac', $response->headers['X-Accel-Redirect']);
        self::assertSame('audio/flac', $response->headers['Content-Type']);
        self::assertSame('', $response->streamedBody());
    }
}

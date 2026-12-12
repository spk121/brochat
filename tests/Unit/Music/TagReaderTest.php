<?php

declare(strict_types=1);

namespace BroChat\Tests\Unit\Music;

use BroChat\Music\TagReader;
use BroChat\Music\TrackTags;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Against small files made by ffmpeg (see tests/fixtures/music).
 */
final class TagReaderTest extends TestCase
{
    private const string FIXTURES = __DIR__ . '/../../fixtures/music/';

    /**
     * @return iterable<string, array{string, string, float}>
     */
    public static function taggedFiles(): iterable
    {
        yield 'ID3v2.3 (UTF-16 text)' => ['id3v23.mp3', 'audio/mpeg', 2.56];
        yield 'ID3v2.4 (UTF-8 text)' => ['id3v24.mp3', 'audio/mpeg', 2.56];
        yield 'FLAC' => ['tagged.flac', 'audio/flac', 2.5];
        yield 'MP4 / AAC' => ['tagged.m4a', 'audio/mp4; codecs="mp4a.40.2"', 2.5];
        yield 'Ogg Vorbis' => ['tagged.ogg', 'audio/ogg; codecs="vorbis"', 2.5];
        yield 'Ogg Opus' => ['tagged.opus', 'audio/ogg; codecs="opus"', 2.5];
    }

    #[DataProvider('taggedFiles')]
    public function testReadsTagsAndDuration(string $file, string $mime, float $duration): void
    {
        $tags = (new TagReader())->read(self::FIXTURES . $file);

        self::assertSame('Sörting Höat', $tags->title);
        self::assertSame('The Bros', $tags->artist);
        self::assertSame('Live at the Cafe', $tags->album);
        self::assertSame('Bros Collective', $tags->albumArtist);
        self::assertSame(3, $tags->trackNumber);
        self::assertSame(1, $tags->discNumber);
        self::assertSame(2019, $tags->year);
        self::assertSame('Rock', $tags->genre);
        self::assertSame($mime, $tags->mime);
        self::assertEqualsWithDelta($duration, $tags->duration, 0.02);
        self::assertTrue($tags->recognised);
    }

    public function testId3v1AndCbrDuration(): void
    {
        $tags = (new TagReader())->read(self::FIXTURES . 'cbr-id3v1.mp3');

        self::assertSame(['Old Tags', 'V1 Band', 'Ancient', 7, 1999, 'Rock'], [
            $tags->title, $tags->artist, $tags->album, $tags->trackNumber, $tags->year, $tags->genre,
        ]);
        // No Xing header: estimated from the bitrate, without counting the ID3v1 tag.
        self::assertEqualsWithDelta(2.56, $tags->duration, 0.01);
    }

    public function testWavInfoChunk(): void
    {
        $tags = (new TagReader())->read(self::FIXTURES . 'tagged.wav');

        self::assertSame(['Wave Title', 'Wave Artist', 'Wave Album', 'audio/wav'], [$tags->title, $tags->artist, $tags->album, $tags->mime]);
        self::assertEqualsWithDelta(0.5, $tags->duration, 0.01);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function filesWithArt(): iterable
    {
        yield 'ID3 APIC' => ['cover.mp3'];
        yield 'MP4 covr' => ['cover.m4a'];
        yield 'FLAC PICTURE' => ['cover.flac'];
    }

    #[DataProvider('filesWithArt')]
    public function testEmbeddedCoverArt(string $file): void
    {
        $tags = (new TagReader())->read(self::FIXTURES . $file);

        self::assertSame('With Art', $tags->title);
        self::assertSame(file_get_contents(self::FIXTURES . 'cover-art.jpg'), $tags->picture);
    }

    public function testJunkIsNotRecognised(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'tag') . '.flac';
        file_put_contents($file, str_repeat("\xFF\xFB junk ", 100));
        try {
            $tags = (new TagReader())->read($file);
        } finally {
            unlink($file);
        }

        self::assertFalse($tags->recognised);
        self::assertSame('', $tags->title);
    }

    public function testOfferKeepsTheFirstValueAndParsesNumbers(): void
    {
        $tags = new TrackTags();
        $tags->offer('title', "  First\0 ");
        $tags->offer('title', 'Second');
        $tags->offer('track', '04/12');
        $tags->offer('disc', '0');
        $tags->offer('year', '2003-05-01T00:00');
        $tags->offer('artist', "Bad \xC3\x28 bytes");

        self::assertSame('First', $tags->title);
        self::assertSame(4, $tags->trackNumber);
        self::assertNull($tags->discNumber);
        self::assertSame(2003, $tags->year);
        self::assertTrue(mb_check_encoding($tags->artist, 'UTF-8'));
    }
}

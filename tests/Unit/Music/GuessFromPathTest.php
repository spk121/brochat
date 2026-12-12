<?php

declare(strict_types=1);

namespace BroChat\Tests\Unit\Music;

use BroChat\Music\MusicScanner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class GuessFromPathTest extends TestCase
{
    /**
     * @return iterable<string, array{string, array<string, mixed>}>
     */
    public static function paths(): iterable
    {
        yield 'artist/album/NN - title' => ['Bros/Debut/03 - Big Song.mp3',
            ['title' => 'Big Song', 'artist' => 'Bros', 'album' => 'Debut', 'track' => 3, 'disc' => null, 'folder' => 'Bros/Debut']];
        yield 'NN. title' => ['Bros/Debut/7. Seven.flac', ['title' => 'Seven', 'track' => 7]];
        yield 'disc-track' => ['Bros/Debut/2-05 Fifth.mp3', ['title' => 'Fifth', 'track' => 5, 'disc' => 2]];
        yield 'disc folder' => ['Bros/Debut/CD2/01 Opener.mp3',
            ['title' => 'Opener', 'artist' => 'Bros', 'album' => 'Debut', 'disc' => 2, 'folder' => 'Bros/Debut']];
        yield 'underscores' => ['Bros/Debut/Big_Song.mp3', ['title' => 'Big Song', 'track' => null]];
        yield 'loose file' => ['Song.mp3', ['title' => 'Song', 'artist' => 'Unknown artist', 'album' => 'Unknown album', 'folder' => '']];
        yield 'one folder' => ['Mixtape/Song.mp3', ['artist' => 'Unknown artist', 'album' => 'Mixtape']];
        yield 'a year is not a track number' => ['Bros/Debut/1999 Party.mp3', ['title' => '1999 Party', 'track' => null]];
    }

    /**
     * @param array<string, mixed> $expected
     */
    #[DataProvider('paths')]
    public function testGuesses(string $path, array $expected): void
    {
        $guess = MusicScanner::guessFromPath($path);

        self::assertSame($expected, array_intersect_key($guess, $expected));
    }
}

<?php

declare(strict_types=1);

namespace BroChat\Tests\Integration;

use BroChat\App;
use BroChat\Auth\Session;
use BroChat\Config;
use BroChat\Database;
use BroChat\Migrator;
use BroChat\Music\MusicScanner;
use BroChat\Music\TagReader;

final class MusicTest extends AppTestCase
{
    private const string FIXTURES = __DIR__ . '/../fixtures/music/';

    private string $library;
    private string $dataDir;
    /** @var list<string> */
    private array $log = [];

    protected function setUp(): void
    {
        $this->library = $this->makeTempDirectory();
        $this->dataDir = $this->makeTempDirectory();
        $this->app = $this->makeApp(musicAccelPrefix: '');
        $this->session = new Session();
    }

    private function makeApp(string $musicAccelPrefix, ?Database $db = null): App
    {
        $root = dirname(__DIR__, 2);
        if ($db === null) {
            $db = Database::inMemory();
            (new Migrator($db, $root . '/migrations'))->migrate();
        }

        return new App(new Config(
            baseUrl: 'https://bro.example',
            dataDir: $this->dataDir,
            mediaDir: $this->makeTempDirectory(),
            musicDir: $this->library,
            musicAccelPrefix: $musicAccelPrefix,
        ), $db, $root);
    }

    private function add(string $fixture, string $as): void
    {
        $path = "{$this->library}/{$as}";
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        copy(self::FIXTURES . $fixture, $path);
    }

    /**
     * @return array{added: int, updated: int, removed: int, unchanged: int, failed: int}
     */
    private function scan(): array
    {
        $scanner = new MusicScanner($this->app->db, $this->library, $this->app->config->coverDir(), new TagReader(), function (string $line): void {
            $this->log[] = $line;
        });

        return $scanner->scan();
    }

    public function testScanGroupsAlbumsAndKeepsUp(): void
    {
        $this->add('id3v23.mp3', 'Bros Collective/Live/one.mp3');
        $this->add('tagged.flac', 'Bros Collective/Live/two.flac');
        $this->add('cbr-id3v1.mp3', 'Old/Ancient/old.mp3');
        $this->add('cover-art.jpg', 'Old/Ancient/cover.jpg');
        file_put_contents("{$this->library}/Old/Ancient/notes.txt", 'not music');
        file_put_contents("{$this->library}/Old/broken.mp3", 'not really an mp3');

        self::assertSame(['added' => 3, 'updated' => 0, 'removed' => 0, 'unchanged' => 0, 'failed' => 1], $this->scan());
        self::assertStringContainsString('Old/broken.mp3', implode("\n", $this->log));

        $albums = $this->app->music->albums(10, 0);
        self::assertSame(['Bros Collective', 'V1 Band'], array_map(fn($a) => $a->artist, $albums));
        self::assertSame([2, 1], array_map(fn($a) => $a->trackCount, $albums));
        self::assertSame([false, true], array_map(fn($a) => $a->hasCover, $albums), 'Folder image used as the cover');
        self::assertFileExists($this->app->config->coverDir() . "/{$albums[1]->id}.jpg");

        // Nothing changed: nothing re-read.
        self::assertSame(['added' => 0, 'updated' => 0, 'removed' => 0, 'unchanged' => 3, 'failed' => 1], $this->scan());

        // A changed file is re-read; a deleted one goes, with its album once empty.
        $this->add('tagged.ogg', 'Bros Collective/Live/two.flac');
        touch("{$this->library}/Bros Collective/Live/two.flac", time() + 5);
        unlink("{$this->library}/Old/Ancient/old.mp3");
        self::assertSame(['added' => 0, 'updated' => 1, 'removed' => 1, 'unchanged' => 1, 'failed' => 1], $this->scan());
        self::assertSame(1, $this->app->music->countAlbums());
        self::assertFileDoesNotExist($this->app->config->coverDir() . "/{$albums[1]->id}.jpg");
        self::assertSame('audio/ogg; codecs="vorbis"', $this->app->music->tracks($albums[0]->id)[1]->mime);
    }

    public function testEmbeddedArtBecomesTheCover(): void
    {
        $this->add('cbr-id3v1.mp3', 'Mixes/Summer/a.mp3');  // tagged with album "Ancient"
        $this->add('cover.mp3', 'Mixes/Summer/b.mp3');      // only a title, so album "Summer" from the folder; has art
        $this->scan();

        $albums = $this->app->music->albums(10, 0);
        self::assertCount(2, $albums, 'Different album names stay apart');
        $summer = array_values(array_filter($albums, fn($a) => $a->title === 'Summer'))[0];
        self::assertTrue($summer->hasCover, 'Embedded art used as the cover');

        // Lose the covers (a restored backup, say): the next scan finds the art again.
        unlink($this->app->config->coverDir() . "/{$summer->id}.jpg");
        $this->scan();
        self::assertFileExists($this->app->config->coverDir() . "/{$summer->id}.jpg");
        self::assertTrue($this->app->music->album($summer->id)?->hasCover);
    }

    public function testOneFolderWithManyArtistsIsACompilation(): void
    {
        // Same album name, no album artist, different artists, one folder: a mixtape.
        foreach (['Alpha', 'Beta'] as $artist) {
            $bytes = (string) file_get_contents(self::FIXTURES . 'cbr-id3v1.mp3');
            $tagAt = strlen($bytes) - 128;  // ID3v1: the artist is 30 bytes at offset 33
            $bytes = substr_replace($bytes, str_pad($artist, 30, "\0"), $tagAt + 33, 30);
            file_put_contents("{$this->library}/{$artist}.mp3", $bytes);
        }
        $this->scan();

        $albums = $this->app->music->albums(10, 0);
        self::assertCount(1, $albums);
        self::assertSame(MusicScanner::VARIOUS_ARTISTS, $albums[0]->artist);
        self::assertSame(['Alpha', 'Beta'], array_map(fn($t) => $t->artist, $this->app->music->tracks($albums[0]->id)));
    }

    public function testSymlinksOutOfTheLibraryAreIgnored(): void
    {
        $outside = $this->makeTempDirectory();
        copy(self::FIXTURES . 'id3v24.mp3', "{$outside}/secret.mp3");
        symlink($outside, "{$this->library}/elsewhere");
        $this->add('id3v23.mp3', 'inside.mp3');

        self::assertSame(1, $this->scan()['added']);
    }

    public function testCoverSymlinkedOutOfTheLibraryIsIgnored(): void
    {
        $outside = $this->makeTempDirectory();
        copy(self::FIXTURES . 'cover-art.jpg', "{$outside}/private.jpg");
        $this->add('id3v23.mp3', 'Band/Record/01.mp3');
        symlink("{$outside}/private.jpg", "{$this->library}/Band/Record/cover.jpg");
        $this->scan();

        self::assertFalse($this->app->music->albums(10, 0)[0]->hasCover);
    }

    public function testAHugePictureIsNotDecoded(): void
    {
        // A tiny PNG whose header claims 100000 x 100000 pixels: decoding would need ~40 GB.
        $header = 'IHDR' . pack('NN', 100_000, 100_000) . "\x08\x02\x00\x00\x00";
        $png = "\x89PNG\r\n\x1a\n" . pack('N', 13) . $header . pack('N', crc32($header));
        $this->add('id3v23.mp3', 'Band/Record/01.mp3');
        file_put_contents("{$this->library}/Band/Record/cover.png", $png);
        $this->scan();

        self::assertSame(1, $this->app->music->countTracks());
        self::assertFalse($this->app->music->albums(10, 0)[0]->hasCover);
    }

    public function testUnreadableFilesKeepTheirTracks(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('root can read everything, so permissions cannot hide files');
        }
        $this->add('id3v23.mp3', 'Band/Record/01.mp3');
        $this->add('id3v24.mp3', 'Other/Record/01.mp3');
        self::assertSame(2, $this->scan()['added']);

        chmod("{$this->library}/Band", 0o000);
        chmod("{$this->library}/Other/Record/01.mp3", 0o000);
        try {
            touch("{$this->library}/Other/Record/01.mp3", time() + 10);  // changed, so it must be read again
            $stats = $this->scan();
        } finally {
            chmod("{$this->library}/Band", 0o755);
            chmod("{$this->library}/Other/Record/01.mp3", 0o644);
        }

        self::assertSame(0, $stats['removed'], 'A folder or file that cannot be read is not a deleted one');
        self::assertSame(2, $stats['failed']);
        self::assertSame(2, $this->app->music->countTracks());
    }

    public function testFlacWithoutALengthIsStillMusic(): void
    {
        $bytes = (string) file_get_contents(self::FIXTURES . 'tagged.flac');
        // STREAMINFO's total samples: the low 4 bits of byte 21 and bytes 22-25. Zero means unknown.
        $bytes[21] = chr(ord($bytes[21]) & 0xF0);
        $bytes = substr_replace($bytes, "\0\0\0\0", 22, 4);
        file_put_contents("{$this->library}/stream.flac", $bytes);

        $tags = (new TagReader())->read("{$this->library}/stream.flac");
        self::assertTrue($tags->recognised);
        self::assertNull($tags->duration);
        self::assertSame(1, $this->scan()['added']);
    }

    public function testOnlyAuthorsCanListen(): void
    {
        $this->add('id3v23.mp3', 'Bros/Live/one.mp3');
        $this->scan();
        $track = $this->app->music->tracks($this->app->music->albums(1, 0)[0]->id)[0];

        foreach (['/music', '/music/album/1', "/music/track/{$track->id}", '/music/cover/1'] as $path) {
            self::assertRedirect($this->get($path), '/login?next=' . rawurlencode($path));
        }
    }

    public function testBrowsingAndListening(): void
    {
        $this->add('id3v23.mp3', 'Bros/Live/one.mp3');
        $this->add('cover-art.jpg', 'Bros/Live/folder.jpg');
        $this->scan();
        $this->loginAs($this->createAuthor());
        $album = $this->app->music->albums(1, 0)[0];
        $track = $this->app->music->tracks($album->id)[0];

        $index = $this->get('/music');
        self::assertStringContainsString('<a href="/music">Music</a>', $index->body, 'Nav link');
        self::assertStringContainsString("/music/album/{$album->id}", $index->body);

        $page = $this->get("/music/album/{$album->id}");
        self::assertSame(200, $page->status);
        self::assertStringContainsString('data-title="Sörting Höat"', $page->body);
        self::assertStringContainsString('data-mime="audio/mpeg"', $page->body);
        self::assertStringContainsString('0:03', $page->body);

        $search = $this->get('/music?q=s%C3%B6rting');
        self::assertStringContainsString('<h2>Songs</h2>', $search->body);
        self::assertStringContainsString('Nothing matches', $this->get('/music?q=zzz')->body);

        $file = $this->get("/music/track/{$track->id}");
        self::assertSame(200, $file->status);
        self::assertSame('audio/mpeg', $file->headers['Content-Type']);
        self::assertSame(file_get_contents(self::FIXTURES . 'id3v23.mp3'), $file->streamedBody());

        $cover = $this->get("/music/cover/{$album->id}");
        self::assertSame('image/jpeg', $cover->headers['Content-Type']);
        self::assertNotFalse(imagecreatefromstring($cover->streamedBody()));

        self::assertSame(404, $this->get('/music/album/999')->status);
        self::assertSame(404, $this->get('/music/track/abc')->status);
    }

    public function testNginxSendsTheFile(): void
    {
        $this->add('tagged.opus', 'Bros/Live Set/01 opus & more.opus');
        $this->scan();
        $this->app = $this->makeApp('/_music/', $this->app->db);
        $this->loginAs($this->createAuthor());
        $track = $this->app->music->tracks($this->app->music->albums(1, 0)[0]->id)[0];

        $file = $this->get("/music/track/{$track->id}");

        self::assertSame('/_music/Bros/Live%20Set/01%20opus%20%26%20more.opus', $file->headers['X-Accel-Redirect']);
        self::assertSame('audio/ogg', $file->headers['Content-Type'], 'Without the codecs parameter');
    }

    public function testMissingFileOrEscapingPathIsNotServed(): void
    {
        $this->add('id3v23.mp3', 'one.mp3');
        $this->scan();
        $this->loginAs($this->createAuthor());
        $id = $this->app->music->tracks($this->app->music->albums(1, 0)[0]->id)[0]->id;

        $this->app->db->execute("UPDATE music_tracks SET path = '../../../etc/passwd' WHERE id = ?", [$id]);
        self::assertSame(404, $this->get("/music/track/{$id}")->status);

        unlink("{$this->library}/one.mp3");
        $this->app->db->execute("UPDATE music_tracks SET path = 'one.mp3' WHERE id = ?", [$id]);
        self::assertSame(404, $this->get("/music/track/{$id}")->status);
    }

    public function testMusicOffWithoutAFolder(): void
    {
        $root = dirname(__DIR__, 2);
        $db = Database::inMemory();
        (new Migrator($db, $root . '/migrations'))->migrate();
        $this->app = new App(new Config(baseUrl: 'https://bro.example', dataDir: $this->dataDir, mediaDir: $this->makeTempDirectory()), $db, $root);
        $this->loginAs($this->createAuthor());

        self::assertSame(404, $this->get('/music')->status);
        self::assertStringNotContainsString('href="/music"', $this->get('/')->body);
    }
}

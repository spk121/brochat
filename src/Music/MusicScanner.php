<?php

declare(strict_types=1);

namespace BroChat\Music;

use BroChat\Clock;
use BroChat\Database;
use SplFileInfo;
use Throwable;

/**
 * Brings the music library in the database up to date with the files in music_dir.
 *
 * Only new or changed files (by size and modification time) are read, so a
 * rescan of an unchanged collection is quick. Tags come from the files; where
 * a file has none, from an Artist/Album/NN Title.ext folder layout.
 */
final class MusicScanner
{
    public const string VARIOUS_ARTISTS = 'Various artists';
    private const int BATCH = 50;
    private const int COVER_SIZE = 500;
    private const int MAX_COVER_BYTES = 20 * 1024 * 1024;
    /** About 80 MB once decoded. */
    private const int MAX_COVER_PIXELS = 20_000_000;
    private const int MAX_DEPTH = 12;
    private const array COVER_NAMES = ['cover', 'folder', 'front', 'album', 'albumart', 'albumartsmall'];

    private readonly string $root;
    /** @var list<string> relative paths of folders and files the current scan couldn't read */
    private array $uninspected = [];

    /**
     * @param \Closure(string): void $log
     */
    public function __construct(
        private readonly Database $db,
        string $musicDir,
        private readonly string $coverDir,
        private readonly TagReader $reader,
        private readonly \Closure $log,
    ) {
        $root = realpath($musicDir);
        if ($root === false || !is_dir($root)) {
            throw new \RuntimeException("The music directory doesn't exist: {$musicDir}");
        }
        $this->root = $root;
    }

    /**
     * @return array{added: int, updated: int, removed: int, unchanged: int, failed: int}
     */
    public function scan(): array
    {
        $stats = ['added' => 0, 'updated' => 0, 'removed' => 0, 'unchanged' => 0, 'failed' => 0];
        $this->uninspected = [];

        /** @var array<string, array{id: int, size: int, mtime: int}> $known */
        $known = [];
        foreach ($this->db->fetchAll('SELECT id, path, size, mtime FROM music_tracks') as $row) {
            $known[(string) $row['path']] = ['id' => (int) $row['id'], 'size' => (int) $row['size'], 'mtime' => (int) $row['mtime']];
        }

        $changed = [];
        foreach ($this->files() as $path => $file) {
            $existing = $known[$path] ?? null;
            unset($known[$path]);
            if ($existing !== null && $existing['size'] === $file->getSize() && $existing['mtime'] === $file->getMTime()) {
                $stats['unchanged']++;
            } else {
                $changed[$path] = $existing['id'] ?? null;
            }
        }
        $stats['failed'] += count($this->uninspected);

        /** @var array<int, true> $touched albums whose tracks changed */
        $touched = [];
        /** @var array<int, true> $covered albums given a cover in this scan */
        $covered = [];
        foreach (array_chunk($changed, self::BATCH, true) as $batch) {
            // Read the files first, with no lock held...
            $prepared = [];
            foreach ($batch as $path => $id) {
                try {
                    $prepared[(string) $path] = [$id, $this->prepare((string) $path)];
                } catch (Throwable $e) {
                    $stats['failed']++;
                    ($this->log)("Skipped {$path}: {$e->getMessage()}");
                }
            }

            // ...then write them in one short transaction, so the site and chat can write in between...
            /** @var array<int, array{string, ?string}> $albums album id => [its folder, an embedded picture] */
            $albums = $this->db->transaction(function () use ($prepared, &$stats, &$touched): array {
                $albums = [];
                foreach ($prepared as $path => [$id, $track]) {
                    [$albumId, $oldAlbumId] = $this->write($path, $id, $track);
                    $stats[$id === null ? 'added' : 'updated']++;
                    $touched[$albumId] = true;
                    if ($oldAlbumId !== null) {
                        $touched[$oldAlbumId] = true;
                    }
                    $albums[$albumId] ??= [$track['folder'], null];
                    $albums[$albumId][1] ??= $track['picture'];
                }

                return $albums;
            });

            // ...and make covers afterwards, letting go of each batch's artwork as we go.
            foreach ($albums as $albumId => [$folder, $picture]) {
                if (!isset($covered[$albumId]) && $this->updateCover($albumId, $folder, $picture)) {
                    $covered[$albumId] = true;
                }
            }
            unset($prepared, $albums);
        }

        // Only what is known to be gone goes: not tracks in folders or files that couldn't be read just now.
        $gone = array_filter($known, fn(string $path): bool => !$this->wasUninspected($path), ARRAY_FILTER_USE_KEY);
        foreach (array_chunk(array_column($gone, 'id'), 500) as $ids) {
            $marks = implode(',', array_fill(0, count($ids), '?'));
            $this->db->transaction(function () use ($ids, $marks, &$touched): void {
                foreach ($this->db->fetchAll("SELECT DISTINCT album_id FROM music_tracks WHERE id IN ({$marks})", $ids) as $row) {
                    $touched[(int) $row['album_id']] = true;
                }
                $this->db->execute("DELETE FROM music_tracks WHERE id IN ({$marks})", $ids);
            });
        }
        $stats['removed'] = count($gone);

        // Albums whose cover file has gone (say, a restored database): find their art again.
        foreach ($this->db->fetchAll('SELECT id FROM music_albums WHERE has_cover = 1') as $row) {
            $albumId = (int) $row['id'];
            if (!isset($covered[$albumId]) && !is_file($this->coverPath($albumId))) {
                $this->db->execute('UPDATE music_albums SET has_cover = 0 WHERE id = ?', [$albumId]);
                $first = (string) $this->db->fetchValue('SELECT path FROM music_tracks WHERE album_id = ? ORDER BY path LIMIT 1', [$albumId]);
                $this->updateCover($albumId, dirname($this->root . '/' . $first), null, embeddedFrom: $albumId);
            }
        }

        $this->db->transaction(function () use ($touched): void {
            foreach (array_keys($touched) as $albumId) {
                $this->refreshAlbum($albumId);
            }
        });

        return $stats;
    }

    /**
     * Audio files under the root, keyed by path relative to it. Folders and files that
     * can't be read are noted in $uninspected, so their tracks aren't mistaken for deleted.
     *
     * @return \Generator<string, SplFileInfo>
     */
    private function files(string $relative = '', int $depth = 0): \Generator
    {
        $directory = $relative === '' ? $this->root : "{$this->root}/{$relative}";
        $entries = @scandir($directory);
        if ($entries === false) {
            $this->uninspected[] = $relative;
            ($this->log)('Could not read the folder ' . ($relative === '' ? $this->root : $relative) . '; keeping what was in it.');

            return;
        }

        foreach ($entries as $name) {
            if (str_starts_with($name, '.')) {
                continue;  // ., .., hidden files, and folders such as .Trash
            }
            $path = $relative === '' ? $name : "{$relative}/{$name}";
            $full = "{$this->root}/{$path}";
            if (is_link($full) && !$this->isInside(realpath($full))) {
                continue;  // symlinks are fine, as long as they don't lead out of the music directory
            }
            if (is_dir($full)) {
                if ($depth < self::MAX_DEPTH) {
                    yield from $this->files($path, $depth + 1);
                }
                continue;
            }
            if (!isset(TagReader::EXTENSIONS[strtolower(pathinfo($name, PATHINFO_EXTENSION))])) {
                continue;
            }
            if (!is_readable($full)) {
                $this->uninspected[] = $path;
                ($this->log)("Could not read {$path}; keeping it in the library.");
                continue;
            }
            yield $path => new SplFileInfo($full);
        }
    }

    private function wasUninspected(string $path): bool
    {
        foreach ($this->uninspected as $prefix) {
            if ($prefix === '' || $path === $prefix || str_starts_with($path, $prefix . '/')) {
                return true;
            }
        }

        return false;
    }

    private function isInside(string|false $path): bool
    {
        return $path !== false && str_starts_with($path . '/', $this->root . '/');
    }

    /**
     * Read one file and work out its track and album. No database access.
     *
     * @return array{key: string, album: string, albumArtist: string, values: list<mixed>, folder: string, picture: ?string}
     */
    private function prepare(string $path): array
    {
        $full = $this->root . '/' . $path;
        $tags = $this->reader->read($full);
        if (!$tags->recognised && in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), TagReader::PARSED_EXTENSIONS, true)) {
            throw new \RuntimeException('not a readable audio file');
        }
        $guess = self::guessFromPath($path);

        $title = $tags->title !== '' ? $tags->title : $guess['title'];
        $artist = $tags->artist !== '' ? $tags->artist : ($tags->albumArtist !== '' ? $tags->albumArtist : $guess['artist']);
        $album = $tags->album !== '' ? $tags->album : $guess['album'];

        // Tracks are one album if they share an album artist and title; untagged with
        // an album artist, if they share a folder and title (a compilation, perhaps).
        $albumArtist = $tags->albumArtist !== '' ? $tags->albumArtist : ($tags->compilation ? self::VARIOUS_ARTISTS : '');
        $key = $albumArtist !== ''
            ? 'artist:' . mb_strtolower($albumArtist) . "\n" . mb_strtolower($album)
            : 'folder:' . $guess['folder'] . "\n" . mb_strtolower($album);

        clearstatcache(true, $full);

        return [
            'key' => $key,
            'album' => $album,
            'albumArtist' => $albumArtist !== '' ? $albumArtist : $artist,
            'values' => [
                $title, $artist, $tags->discNumber ?? $guess['disc'], $tags->trackNumber ?? $guess['track'],
                $tags->year, $tags->genre, $tags->duration, $tags->mime, (int) filesize($full), (int) filemtime($full),
            ],
            'folder' => dirname($full),
            'picture' => $tags->picture,
        ];
    }

    /**
     * Write one prepared track.
     *
     * @param array{key: string, album: string, albumArtist: string, values: list<mixed>, folder: string, picture: ?string} $track
     * @return array{int, ?int} its album, and the album it moved from, if it moved
     */
    private function write(string $path, ?int $id, array $track): array
    {
        $this->db->execute(
            'INSERT INTO music_albums (grouping_key, title, artist, created_at) VALUES (?, ?, ?, ?)
             ON CONFLICT (grouping_key) DO NOTHING',
            [$track['key'], $track['album'], $track['albumArtist'], Clock::now()],
        );
        $albumId = (int) $this->db->fetchValue('SELECT id FROM music_albums WHERE grouping_key = ?', [$track['key']]);

        if ($id === null) {
            $this->db->execute(
                'INSERT INTO music_tracks (album_id, title, artist, disc_no, track_no, year, genre, duration, mime,
                    size, mtime, path, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$albumId, ...$track['values'], $path, Clock::now()],
            );

            return [$albumId, null];
        }

        $old = (int) $this->db->fetchValue('SELECT album_id FROM music_tracks WHERE id = ?', [$id]);
        $this->db->execute(
            'UPDATE music_tracks SET album_id = ?, title = ?, artist = ?, disc_no = ?, track_no = ?, year = ?,
                genre = ?, duration = ?, mime = ?, size = ?, mtime = ? WHERE id = ?',
            [$albumId, ...$track['values'], $id],
        );

        return [$albumId, $old !== $albumId ? $old : null];
    }

    /**
     * Recompute an album's artist and year from its tracks, or delete it if it has none left.
     */
    private function refreshAlbum(int $albumId): void
    {
        $tracks = $this->db->fetchAll('SELECT artist, year FROM music_tracks WHERE album_id = ?', [$albumId]);
        if ($tracks === []) {
            $this->db->execute('DELETE FROM music_albums WHERE id = ?', [$albumId]);
            @unlink($this->coverPath($albumId));

            return;
        }

        $key = (string) $this->db->fetchValue('SELECT grouping_key FROM music_albums WHERE id = ?', [$albumId]);
        $years = array_filter(array_column($tracks, 'year'));
        $sets = ['year = ?'];
        $params = [$years === [] ? null : max($years)];
        if (str_starts_with($key, 'folder:')) {
            $artists = array_unique(array_column($tracks, 'artist'));
            $sets[] = 'artist = ?';
            $params[] = count($artists) === 1 ? (string) reset($artists) : self::VARIOUS_ARTISTS;
        }
        $this->db->execute('UPDATE music_albums SET ' . implode(', ', $sets) . ' WHERE id = ?', [...$params, $albumId]);
    }

    /**
     * Make an album's cover from an image in its folder, else from embedded art.
     * File work happens outside any transaction; only the final flag is a (quick) write.
     *
     * @param ?int $embeddedFrom with no picture to hand, look for one in this album's files
     */
    private function updateCover(int $albumId, string $folder, ?string $picture, ?int $embeddedFrom = null): bool
    {
        $image = $this->folderImage($folder) ?? $picture ?? ($embeddedFrom !== null ? $this->embeddedPicture($embeddedFrom) : null);
        if ($image === null || !$this->saveCover($albumId, $image)) {
            return false;
        }
        $this->db->execute('UPDATE music_albums SET has_cover = 1 WHERE id = ?', [$albumId]);

        return true;
    }

    private function embeddedPicture(int $albumId): ?string
    {
        foreach ($this->db->fetchAll('SELECT path FROM music_tracks WHERE album_id = ? ORDER BY path', [$albumId]) as $row) {
            try {
                $picture = $this->reader->read($this->root . '/' . $row['path'])->picture;
            } catch (Throwable) {
                continue;
            }
            if ($picture !== null) {
                return $picture;
            }
        }

        return null;
    }

    private function folderImage(string $directory): ?string
    {
        $images = glob($directory . '/*.{jpg,jpeg,png,JPG,JPEG,PNG}', GLOB_BRACE) ?: [];
        usort($images, static function (string $a, string $b): int {
            // cover.jpg before folder.jpg before any other picture.
            $rank = static function (string $file): int {
                $index = array_search(strtolower(pathinfo($file, PATHINFO_FILENAME)), self::COVER_NAMES, true);

                return $index === false ? 99 : $index;
            };

            return [$rank($a), $a] <=> [$rank($b), $b];
        });
        foreach ($images as $image) {
            // Like the audio, a picture may be a symlink, but not to anything outside the library.
            $real = realpath($image);
            if ($this->isInside($real) && is_file((string) $real) && filesize((string) $real) <= self::MAX_COVER_BYTES) {
                $bytes = @file_get_contents((string) $real);

                return $bytes === false ? null : $bytes;
            }
        }

        return null;
    }

    /**
     * Re-encode cover art as a modest JPEG. This also means only images we made are ever served.
     */
    private function saveCover(int $albumId, string $bytes): bool
    {
        // Check the dimensions before decoding: a small file can unpack into gigabytes.
        $info = @getimagesizefromstring($bytes);
        if ($info === false || $info[0] < 1 || $info[1] < 1 || $info[0] * $info[1] > self::MAX_COVER_PIXELS) {
            return false;
        }
        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            return false;
        }
        $width = imagesx($image);
        $height = imagesy($image);
        $scale = min(1, self::COVER_SIZE / max($width, $height));
        $resized = imagecreatetruecolor(max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale)));
        imagecopyresampled($resized, $image, 0, 0, 0, 0, imagesx($resized), imagesy($resized), $width, $height);
        unset($image);

        if (!is_dir($this->coverDir)) {
            mkdir($this->coverDir, 0750, true);
        }

        return imagejpeg($resized, $this->coverPath($albumId), 85);
    }

    public function coverPath(int $albumId): string
    {
        return "{$this->coverDir}/{$albumId}.jpg";
    }

    /**
     * Best guesses from a path such as "Artist/Album/CD2/03 - Title.mp3".
     *
     * @return array{title: string, artist: string, album: string, track: ?int, disc: ?int, folder: string}
     */
    public static function guessFromPath(string $path): array
    {
        $parts = explode('/', $path);
        $name = pathinfo((string) array_pop($parts), PATHINFO_FILENAME);

        $disc = null;
        $last = end($parts);
        if ($last !== false && preg_match('/^(?:cd|dis[ck])\s*(\d{1,2})$/i', $last, $m) === 1) {
            $disc = (int) $m[1];
            array_pop($parts);
        }
        $folder = implode('/', $parts);

        $track = null;
        if (preg_match('/^(?:(\d)-)?(\d{1,3})(?:\s*[-._)]\s*|\s+)(.+)$/u', $name, $m) === 1) {
            $disc ??= $m[1] !== '' ? (int) $m[1] : null;
            $track = (int) $m[2];
            $name = $m[3];
        }

        return [
            'title' => trim(str_replace('_', ' ', $name)),
            'artist' => count($parts) >= 2 ? $parts[count($parts) - 2] : 'Unknown artist',
            'album' => $parts !== [] ? $parts[count($parts) - 1] : 'Unknown album',
            'track' => $track !== 0 ? $track : null,
            'disc' => $disc,
            'folder' => $folder,
        ];
    }
}

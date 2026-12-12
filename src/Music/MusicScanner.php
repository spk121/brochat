<?php

declare(strict_types=1);

namespace BroChat\Music;

use BroChat\Clock;
use BroChat\Database;
use FilesystemIterator;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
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
    private const array COVER_NAMES = ['cover', 'folder', 'front', 'album', 'albumart', 'albumartsmall'];

    private readonly string $root;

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

        /** @var array<int, string|null> $touched album id => an embedded picture from one of its tracks */
        $touched = [];
        foreach (array_chunk($changed, self::BATCH, true) as $batch) {
            // Short transactions, so the site and chat can write in between.
            $this->db->transaction(function () use ($batch, &$stats, &$touched): void {
                foreach ($batch as $path => $id) {
                    try {
                        [$albumId, $picture] = $this->store((string) $path, $id);
                        $stats[$id === null ? 'added' : 'updated']++;
                        $touched[$albumId] = ($touched[$albumId] ?? null) ?? $picture;
                    } catch (Throwable $e) {
                        $stats['failed']++;
                        ($this->log)("Skipped {$path}: {$e->getMessage()}");
                    }
                }
            });
        }

        if ($known !== []) {
            foreach (array_chunk(array_column($known, 'id'), 500) as $ids) {
                $marks = implode(',', array_fill(0, count($ids), '?'));
                foreach ($this->db->fetchAll("SELECT DISTINCT album_id FROM music_tracks WHERE id IN ({$marks})", $ids) as $row) {
                    $touched[(int) $row['album_id']] ??= null;
                }
                $this->db->execute("DELETE FROM music_tracks WHERE id IN ({$marks})", $ids);
            }
            $stats['removed'] = count($known);
        }

        // Albums whose cover file has gone (say, a restored database): find their art again.
        foreach ($this->db->fetchAll('SELECT id FROM music_albums WHERE has_cover = 1') as $row) {
            $albumId = (int) $row['id'];
            if (!isset($touched[$albumId]) && !is_file($this->coverPath($albumId))) {
                $this->db->execute('UPDATE music_albums SET has_cover = 0 WHERE id = ?', [$albumId]);
                $touched[$albumId] = $this->embeddedPicture($albumId);
            }
        }

        $this->db->transaction(function () use ($touched): void {
            foreach ($touched as $albumId => $picture) {
                $this->refreshAlbum($albumId, $picture);
            }
        });

        return $stats;
    }

    /**
     * Audio files under the root, keyed by path relative to it.
     *
     * @return \Generator<string, SplFileInfo>
     */
    private function files(): \Generator
    {
        $directory = new RecursiveDirectoryIterator(
            $this->root,
            FilesystemIterator::SKIP_DOTS | FilesystemIterator::FOLLOW_SYMLINKS,
        );
        $filter = new RecursiveCallbackFilterIterator($directory, function (SplFileInfo $file): bool {
            if (str_starts_with($file->getFilename(), '.')) {
                return false;  // hidden files, and folders such as .Trash
            }
            if ($file->isLink()) {
                // Symlinks are fine, as long as they don't lead out of the music directory.
                $target = $file->getRealPath();
                if ($target === false || !str_starts_with($target . '/', $this->root . '/')) {
                    return false;
                }
            }

            return $file->isDir() || isset(TagReader::EXTENSIONS[strtolower($file->getExtension())]);
        });
        $files = new RecursiveIteratorIterator($filter, RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD);
        $files->setMaxDepth(12);

        foreach ($files as $file) {
            /** @var SplFileInfo $file */
            if ($file->isFile() && $file->isReadable()) {
                yield substr($file->getPathname(), strlen($this->root) + 1) => $file;
            }
        }
    }

    /**
     * Read one file and write its track row.
     *
     * @return array{int, ?string} album id, and the file's embedded picture
     */
    private function store(string $path, ?int $id): array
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

        $this->db->execute(
            'INSERT INTO music_albums (grouping_key, title, artist, year, created_at) VALUES (?, ?, ?, ?, ?)
             ON CONFLICT (grouping_key) DO NOTHING',
            [$key, $album, $albumArtist !== '' ? $albumArtist : $artist, $tags->year, Clock::now()],
        );
        $albumId = (int) $this->db->fetchValue('SELECT id FROM music_albums WHERE grouping_key = ?', [$key]);

        clearstatcache(true, $full);
        $values = [
            $albumId, $title, $artist, $tags->discNumber ?? $guess['disc'], $tags->trackNumber ?? $guess['track'],
            $tags->year, $tags->genre, $tags->duration, $tags->mime, (int) filesize($full), (int) filemtime($full),
        ];
        if ($id === null) {
            $this->db->execute(
                'INSERT INTO music_tracks (album_id, title, artist, disc_no, track_no, year, genre, duration, mime,
                    size, mtime, path, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [...$values, $path, Clock::now()],
            );
        } else {
            $old = (int) $this->db->fetchValue('SELECT album_id FROM music_tracks WHERE id = ?', [$id]);
            $this->db->execute(
                'UPDATE music_tracks SET album_id = ?, title = ?, artist = ?, disc_no = ?, track_no = ?, year = ?,
                    genre = ?, duration = ?, mime = ?, size = ?, mtime = ? WHERE id = ?',
                [...$values, $id],
            );
            if ($old !== $albumId) {
                $this->refreshAlbum($old, null);  // may now be empty
            }
        }

        return [$albumId, $tags->picture];
    }

    /**
     * Recompute an album from its tracks: artist, year and cover; delete it if it has none left.
     */
    private function refreshAlbum(int $albumId, ?string $picture): void
    {
        $tracks = $this->db->fetchAll('SELECT path, artist, year FROM music_tracks WHERE album_id = ? ORDER BY path', [$albumId]);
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

        $cover = $this->folderImage(dirname($this->root . '/' . $tracks[0]['path'])) ?? $picture;
        if ($cover !== null && $this->saveCover($albumId, $cover)) {
            $sets[] = 'has_cover = 1';
        }

        $this->db->execute('UPDATE music_albums SET ' . implode(', ', $sets) . ' WHERE id = ?', [...$params, $albumId]);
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
            if (filesize($image) <= 20 * 1024 * 1024) {
                $bytes = file_get_contents($image);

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
        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            return false;
        }
        $width = imagesx($image);
        $height = imagesy($image);
        $scale = min(1, self::COVER_SIZE / max($width, $height));
        $resized = imagecreatetruecolor(max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale)));
        imagecopyresampled($resized, $image, 0, 0, 0, 0, imagesx($resized), imagesy($resized), $width, $height);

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

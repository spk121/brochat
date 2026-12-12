<?php

declare(strict_types=1);

namespace BroChat\Repository;

use BroChat\Database;
use BroChat\Model\Album;
use BroChat\Model\Track;

/**
 * Reading the music library. MusicScanner writes it.
 */
final class MusicRepository
{
    private const string ALBUMS = 'SELECT a.*, (SELECT COUNT(*) FROM music_tracks t WHERE t.album_id = a.id) AS track_count
        FROM music_albums a';
    private const string TRACKS = 'SELECT t.*, a.title AS album_title, a.artist AS album_artist, a.has_cover AS album_has_cover
        FROM music_tracks t JOIN music_albums a ON a.id = t.album_id';
    private const string ALBUM_ORDER = ' ORDER BY a.artist COLLATE NOCASE, a.year, a.title COLLATE NOCASE';

    public function __construct(private readonly Database $db) {}

    /**
     * @return list<Album>
     */
    public function albums(int $limit, int $offset): array
    {
        return array_map(
            Album::fromRow(...),
            $this->db->fetchAll(self::ALBUMS . self::ALBUM_ORDER . ' LIMIT ? OFFSET ?', [$limit, $offset]),
        );
    }

    public function countAlbums(): int
    {
        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM music_albums');
    }

    public function countTracks(): int
    {
        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM music_tracks');
    }

    public function album(int $id): ?Album
    {
        $row = $this->db->fetchOne(self::ALBUMS . ' WHERE a.id = ?', [$id]);

        return $row === null ? null : Album::fromRow($row);
    }

    /**
     * @return list<Track> in play order
     */
    public function tracks(int $albumId): array
    {
        return array_map(Track::fromRow(...), $this->db->fetchAll(
            self::TRACKS . ' WHERE t.album_id = ?
             ORDER BY COALESCE(t.disc_no, 1), COALESCE(t.track_no, 9999), t.path',
            [$albumId],
        ));
    }

    public function track(int $id): ?Track
    {
        $row = $this->db->fetchOne(self::TRACKS . ' WHERE t.id = ?', [$id]);

        return $row === null ? null : Track::fromRow($row);
    }

    /**
     * Albums whose title or artist match, and tracks whose title or artist match.
     *
     * @return array{albums: list<Album>, tracks: list<Track>}
     */
    public function search(string $query, int $limit = 50): array
    {
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $query) . '%';

        return [
            'albums' => array_map(Album::fromRow(...), $this->db->fetchAll(
                self::ALBUMS . " WHERE a.title LIKE ? ESCAPE '\\' OR a.artist LIKE ? ESCAPE '\\'"
                . self::ALBUM_ORDER . ' LIMIT ?',
                [$like, $like, $limit],
            )),
            'tracks' => array_map(Track::fromRow(...), $this->db->fetchAll(
                self::TRACKS . " WHERE t.title LIKE ? ESCAPE '\\' OR t.artist LIKE ? ESCAPE '\\'
                 ORDER BY t.title COLLATE NOCASE LIMIT ?",
                [$like, $like, $limit],
            )),
        ];
    }
}

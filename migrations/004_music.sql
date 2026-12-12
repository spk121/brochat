-- The music library, filled by `bin/brochat music-scan` from the files in music_dir.
-- AUTOINCREMENT so a deleted album's or track's id is never given to another: players
-- remember queues of track ids, and pages and covers are cached by album id.
CREATE TABLE music_albums (
    id           INTEGER PRIMARY KEY AUTOINCREMENT,
    -- What makes tracks one album: album artist + title, or folder + title.
    grouping_key TEXT    NOT NULL UNIQUE,
    title        TEXT    NOT NULL,
    artist       TEXT    NOT NULL,
    year         INTEGER,
    has_cover    INTEGER NOT NULL DEFAULT 0,
    created_at   TEXT    NOT NULL
);

CREATE INDEX music_albums_artist ON music_albums (artist COLLATE NOCASE, year, title COLLATE NOCASE);

CREATE TABLE music_tracks (
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    album_id   INTEGER NOT NULL REFERENCES music_albums (id) ON DELETE CASCADE,
    -- Relative to music_dir.
    path       TEXT    NOT NULL UNIQUE,
    title      TEXT    NOT NULL,
    artist     TEXT    NOT NULL,
    disc_no    INTEGER,
    track_no   INTEGER,
    year       INTEGER,
    genre      TEXT    NOT NULL DEFAULT '',
    duration   REAL,
    mime       TEXT    NOT NULL,
    size       INTEGER NOT NULL,
    mtime      INTEGER NOT NULL,
    created_at TEXT    NOT NULL
);

CREATE INDEX music_tracks_album ON music_tracks (album_id, disc_no, track_no);

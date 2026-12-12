<?php

declare(strict_types=1);

namespace BroChat\Music;

/**
 * Reads tags, duration and format from music files, in plain PHP.
 *
 * Understands ID3v1 and ID3v2.2–2.4 (MP3), FLAC, Ogg Vorbis and Opus,
 * MP4/M4A (AAC and ALAC) and WAV. Anything it can't read comes back with
 * empty fields; the scanner then falls back to folder and file names.
 * Files are read through a handle, a little at a time, so a big file or a
 * hostile one costs no more memory than the limits below.
 */
final class TagReader
{
    /** The most tag data read from one file, cover art included. */
    private const int MAX_TAG_BYTES = 16 * 1024 * 1024;
    private const int MAX_PICTURE_BYTES = 8 * 1024 * 1024;

    /** ID3v2.3+ frame → TrackTags field. */
    private const array ID3_FRAMES = [
        'TIT2' => 'title', 'TPE1' => 'artist', 'TALB' => 'album', 'TPE2' => 'albumArtist',
        'TRCK' => 'track', 'TPOS' => 'disc', 'TDRC' => 'year', 'TYER' => 'year', 'TORY' => 'year',
        'TDOR' => 'year', 'TCON' => 'genre', 'TCMP' => 'compilation',
        // ID3v2.2 uses three-letter names.
        'TT2' => 'title', 'TP1' => 'artist', 'TAL' => 'album', 'TP2' => 'albumArtist',
        'TRK' => 'track', 'TPA' => 'disc', 'TYE' => 'year', 'TOR' => 'year', 'TCO' => 'genre', 'TCP' => 'compilation',
    ];

    /** Vorbis comment (FLAC, Ogg) field → TrackTags field. */
    private const array VORBIS_FIELDS = [
        'TITLE' => 'title', 'ARTIST' => 'artist', 'ALBUM' => 'album', 'ALBUMARTIST' => 'albumArtist',
        'ALBUM ARTIST' => 'albumArtist', 'ALBUM_ARTIST' => 'albumArtist', 'TRACKNUMBER' => 'track',
        'DISCNUMBER' => 'disc', 'DATE' => 'year', 'YEAR' => 'year', 'ORIGINALDATE' => 'year',
        'GENRE' => 'genre', 'COMPILATION' => 'compilation',
    ];

    /** MP4 ilst item → TrackTags field, for the text items. */
    private const array MP4_ITEMS = [
        "\xA9nam" => 'title', "\xA9ART" => 'artist', "\xA9alb" => 'album', 'aART' => 'albumArtist',
        "\xA9day" => 'year', "\xA9gen" => 'genre',
    ];

    /** MP4 boxes that only contain other boxes, on the way to the ones we read. */
    private const array MP4_CONTAINERS = ['moov', 'mdia', 'minf', 'stbl', 'udta', 'ilst'];

    /** The ID3v1 genre list, which ID3v2 TCON frames and MP4 gnre atoms also refer to. */
    private const array GENRES = [
        'Blues', 'Classic Rock', 'Country', 'Dance', 'Disco', 'Funk', 'Grunge', 'Hip-Hop', 'Jazz', 'Metal',
        'New Age', 'Oldies', 'Other', 'Pop', 'R&B', 'Rap', 'Reggae', 'Rock', 'Techno', 'Industrial',
        'Alternative', 'Ska', 'Death Metal', 'Pranks', 'Soundtrack', 'Euro-Techno', 'Ambient', 'Trip-Hop',
        'Vocal', 'Jazz+Funk', 'Fusion', 'Trance', 'Classical', 'Instrumental', 'Acid', 'House', 'Game',
        'Sound Clip', 'Gospel', 'Noise', 'Alternative Rock', 'Bass', 'Soul', 'Punk', 'Space', 'Meditative',
        'Instrumental Pop', 'Instrumental Rock', 'Ethnic', 'Gothic', 'Darkwave', 'Techno-Industrial',
        'Electronic', 'Pop-Folk', 'Eurodance', 'Dream', 'Southern Rock', 'Comedy', 'Cult', 'Gangsta',
        'Top 40', 'Christian Rap', 'Pop/Funk', 'Jungle', 'Native American', 'Cabaret', 'New Wave',
        'Psychedelic', 'Rave', 'Showtunes', 'Trailer', 'Lo-Fi', 'Tribal', 'Acid Punk', 'Acid Jazz', 'Polka',
        'Retro', 'Musical', 'Rock & Roll', 'Hard Rock', 'Folk', 'Folk-Rock', 'National Folk', 'Swing',
        'Fast Fusion', 'Bebop', 'Latin', 'Revival', 'Celtic', 'Bluegrass', 'Avantgarde', 'Gothic Rock',
        'Progressive Rock', 'Psychedelic Rock', 'Symphonic Rock', 'Slow Rock', 'Big Band', 'Chorus',
        'Easy Listening', 'Acoustic', 'Humour', 'Speech', 'Chanson', 'Opera', 'Chamber Music', 'Sonata',
        'Symphony', 'Booty Bass', 'Primus', 'Porn Groove', 'Satire', 'Slow Jam', 'Club', 'Tango', 'Samba',
        'Folklore', 'Ballad', 'Power Ballad', 'Rhythmic Soul', 'Freestyle', 'Duet', 'Punk Rock', 'Drum Solo',
        'A Cappella', 'Euro-House', 'Dance Hall', 'Goa', 'Drum & Bass', 'Club-House', 'Hardcore Techno',
        'Terror', 'Indie', 'BritPop', 'Negerpunk', 'Polsk Punk', 'Beat', 'Christian Gangsta Rap',
        'Heavy Metal', 'Black Metal', 'Crossover', 'Contemporary Christian', 'Christian Rock', 'Merengue',
        'Salsa', 'Thrash Metal', 'Anime', 'J-Pop', 'Synthpop',
    ];

    /** Extensions the scanner picks up, and the type to serve when the content doesn't say. */
    public const array EXTENSIONS = [
        'mp3' => 'audio/mpeg', 'm4a' => 'audio/mp4', 'm4b' => 'audio/mp4', 'aac' => 'audio/aac',
        'ogg' => 'audio/ogg', 'oga' => 'audio/ogg', 'opus' => 'audio/ogg; codecs="opus"', 'flac' => 'audio/flac',
        'wav' => 'audio/wav', 'aif' => 'audio/aiff', 'aiff' => 'audio/aiff', 'wma' => 'audio/x-ms-wma',
        'ape' => 'audio/x-ape', 'wv' => 'audio/x-wavpack',
    ];

    /** Formats read() understands; a file with one of these extensions that it can't read is broken. */
    public const array PARSED_EXTENSIONS = ['mp3', 'm4a', 'm4b', 'ogg', 'oga', 'opus', 'flac', 'wav'];

    /** @var resource */
    private $file;
    private int $size;

    public function read(string $path): TrackTags
    {
        $tags = new TrackTags();
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $tags->mime = self::EXTENSIONS[$extension] ?? $tags->mime;

        $file = @fopen($path, 'rb');
        if ($file === false) {
            throw new \RuntimeException("Cannot open {$path}");
        }
        $this->file = $file;
        $this->size = (int) (fstat($file)['size'] ?? 0);

        try {
            $magic = $this->at(0, 12);
            match (true) {
                str_starts_with($magic, 'fLaC') => $this->readFlac($tags, 0),
                str_starts_with($magic, 'OggS') => $this->readOgg($tags),
                substr($magic, 4, 4) === 'ftyp' => $this->readMp4($tags),
                str_starts_with($magic, 'RIFF') && substr($magic, 8, 4) === 'WAVE' => $this->readWav($tags),
                str_starts_with($magic, 'ID3') => $this->readId3File($tags),
                $extension === 'mp3' => $this->readMp3($tags, 0),
                default => null,
            };
        } finally {
            fclose($file);
        }

        return $tags;
    }

    // ---- MP3 -----------------------------------------------------------------

    /**
     * An ID3v2 tag at the start of the file, then whatever follows it (usually MP3, sometimes FLAC).
     */
    private function readId3File(TrackTags $tags): void
    {
        $audioStart = $this->readId3v2($tags);
        if ($this->at($audioStart, 4) === 'fLaC') {
            $this->readFlac($tags, $audioStart);

            return;
        }
        $this->readMp3($tags, $audioStart);
    }

    private function readMp3(TrackTags $tags, int $audioStart): void
    {
        $tags->mime = 'audio/mpeg';
        $this->readId3v1($tags);
        $tags->duration = $this->mp3Duration($audioStart);
        // An MP3 is its frames: finding one (which is what gives a duration) is what recognises it.
        $tags->recognised = $tags->duration !== null;
    }

    /**
     * @return int where the audio starts, after the tag
     */
    private function readId3v2(TrackTags $tags): int
    {
        $header = $this->at(0, 10);
        $version = ord($header[3]);
        $flags = ord($header[5]);
        $size = self::syncsafe(substr($header, 6, 4));
        $end = 10 + $size + (($flags & 0x10) !== 0 ? 10 : 0);  // footer
        if ($version < 2 || $version > 4 || $size > self::MAX_TAG_BYTES) {
            return $version >= 2 && $version <= 4 ? $end : 0;
        }

        $data = $this->at(10, $size);
        if ($version < 4 && ($flags & 0x80) !== 0) {
            $data = self::unsynchronise($data);
        }
        $offset = 0;
        if (($flags & 0x40) !== 0 && $version >= 3) {
            // Extended header: v2.3 gives its size without these 4 bytes, v2.4 with, syncsafe.
            $offset = $version === 3 ? 4 + self::uint32(substr($data, 0, 4)) : self::syncsafe(substr($data, 0, 4));
        }

        $idLength = $version === 2 ? 3 : 4;
        $headerLength = $version === 2 ? 6 : 10;
        while ($offset + $headerLength <= strlen($data)) {
            $id = substr($data, $offset, $idLength);
            if (preg_match('/^[A-Z0-9]{3,4}$/', $id) !== 1) {
                break;  // padding
            }
            $frameSize = match ($version) {
                2 => self::uint24(substr($data, $offset + 3, 3)),
                3 => self::uint32(substr($data, $offset + 4, 4)),
                default => self::syncsafe(substr($data, $offset + 4, 4)),
            };
            $frameFlags = $version === 2 ? 0 : (ord($data[$offset + 9]));
            $body = substr($data, $offset + $headerLength, $frameSize);
            $offset += $headerLength + $frameSize;

            // Skip compressed or encrypted frames; undo per-frame unsynchronisation (v2.4).
            $skip = $version === 3 ? ($frameFlags & 0xC0) !== 0 : ($version === 4 && ($frameFlags & 0x0C) !== 0);
            if ($skip || $body === '') {
                continue;
            }
            if ($version === 4 && ($frameFlags & 0x02) !== 0) {
                $body = self::unsynchronise($body);
            }
            if ($version === 4 && ($frameFlags & 0x01) !== 0) {
                $body = substr($body, 4);  // data length indicator
            }

            if (isset(self::ID3_FRAMES[$id])) {
                $field = self::ID3_FRAMES[$id];
                $text = self::id3Text($body);
                $tags->offer($field, $field === 'genre' ? self::genreName($text) : $text);
            } elseif (($id === 'APIC' || $id === 'PIC') && $tags->picture === null) {
                $tags->picture = self::id3Picture($body, $version);
            }
        }

        return $end;
    }

    private function readId3v1(TrackTags $tags): void
    {
        if ($this->size < 128) {
            return;
        }
        $tag = $this->at($this->size - 128, 128);
        if (!str_starts_with($tag, 'TAG')) {
            return;
        }
        $field = static fn(int $offset, int $length): string => self::latin1(rtrim(substr($tag, $offset, $length), "\0 "));
        $tags->offer('title', $field(3, 30));
        $tags->offer('artist', $field(33, 30));
        $tags->offer('album', $field(63, 30));
        $tags->offer('year', $field(93, 4));
        if ($tag[125] === "\0" && $tag[126] !== "\0") {
            $tags->offer('track', (string) ord($tag[126]));  // ID3v1.1
        }
        $tags->offer('genre', self::GENRES[ord($tag[127])] ?? '');
    }

    /**
     * From the Xing/Info or VBRI header if there is one, otherwise from the first frame's bitrate.
     */
    private function mp3Duration(int $start): ?float
    {
        $chunk = $this->at($start, 64 * 1024);
        for ($i = 0, $n = strlen($chunk) - 4; $i < $n; $i++) {
            if ($chunk[$i] !== "\xFF" || (ord($chunk[$i + 1]) & 0xE0) !== 0xE0) {
                continue;
            }
            $frame = self::mp3Frame(substr($chunk, $i, 4));
            if ($frame === null) {
                continue;
            }
            [$bitrate, $sampleRate, $samplesPerFrame, $sideInfo] = $frame;

            foreach ([4 + $sideInfo, 36] as $at) {
                $tag = substr($chunk, $i + $at, 4);
                if (($tag === 'Xing' || $tag === 'Info') && (ord($chunk[$i + $at + 7] ?? "\0") & 0x01) !== 0) {
                    return self::uint32(substr($chunk, $i + $at + 8, 4)) * $samplesPerFrame / $sampleRate;
                }
                if ($tag === 'VBRI') {
                    return self::uint32(substr($chunk, $i + $at + 14, 4)) * $samplesPerFrame / $sampleRate;
                }
            }

            $hasV1 = $this->size >= 128 && $this->at($this->size - 128, 3) === 'TAG';
            $audioBytes = $this->size - $start - $i - ($hasV1 ? 128 : 0);

            return $audioBytes * 8 / ($bitrate * 1000);
        }

        return null;
    }

    /**
     * @return array{int, int, int, int}|null bitrate (kbps), sample rate, samples per frame, side-info length
     */
    private static function mp3Frame(string $header): ?array
    {
        $b1 = ord($header[1]);
        $b2 = ord($header[2]);
        $version = ($b1 >> 3) & 0x03;   // 0 = MPEG 2.5, 2 = MPEG 2, 3 = MPEG 1
        $layer = ($b1 >> 1) & 0x03;     // 1 = layer III
        $bitrateIndex = $b2 >> 4;
        $rateIndex = ($b2 >> 2) & 0x03;
        if ($version === 1 || $layer !== 1 || $bitrateIndex === 0 || $bitrateIndex === 15 || $rateIndex === 3) {
            return null;  // only layer III; everything else here is an unlikely false sync
        }
        $mpeg1 = $version === 3;
        $bitrates = $mpeg1
            ? [0, 32, 40, 48, 56, 64, 80, 96, 112, 128, 160, 192, 224, 256, 320]
            : [0, 8, 16, 24, 32, 40, 48, 56, 64, 80, 96, 112, 128, 144, 160];
        $rates = [[11025, 12000, 8000], [], [22050, 24000, 16000], [44100, 48000, 32000]][$version];
        $mono = (ord($header[3]) >> 6) === 3;
        $sideInfo = $mpeg1 ? ($mono ? 17 : 32) : ($mono ? 9 : 17);

        return [$bitrates[$bitrateIndex], $rates[$rateIndex], $mpeg1 ? 1152 : 576, $sideInfo];
    }

    private static function id3Text(string $body): string
    {
        $text = self::decodeText(ord($body[0]), substr($body, 1));
        // v2.4 separates multiple values with NULs; keep the first.
        return explode("\0", $text)[0];
    }

    private static function id3Picture(string $body, int $version): ?string
    {
        $encoding = ord($body[0]);
        if ($version === 2) {
            $offset = 4;  // encoding, 3-letter image format
        } else {
            $offset = strpos($body, "\0", 1);  // MIME type
            if ($offset === false) {
                return null;
            }
            $offset++;
        }
        $offset++;  // picture type
        // Skip the description, NUL-terminated in the frame's text encoding.
        $terminator = $encoding === 1 || $encoding === 2 ? "\0\0" : "\0";
        $step = strlen($terminator);
        for ($end = $offset; $end < strlen($body); $end += $step) {
            if (substr($body, $end, $step) === $terminator) {
                break;
            }
        }
        $picture = substr($body, $end + $step);

        return $picture !== '' && strlen($picture) <= self::MAX_PICTURE_BYTES ? $picture : null;
    }

    private static function genreName(string $genre): string
    {
        // "(17)", "17" or "(17)Rock" all mean genre 17; "(RX)" and "(CR)" are Remix and Cover.
        if (preg_match('/^\((\d+)\)(.*)$/', $genre, $m) === 1) {
            return $m[2] !== '' ? $m[2] : (self::GENRES[(int) $m[1]] ?? '');
        }
        if (ctype_digit($genre)) {
            return self::GENRES[(int) $genre] ?? '';
        }

        return match ($genre) {
            '(RX)', 'RX' => 'Remix',
            '(CR)', 'CR' => 'Cover',
            default => $genre,
        };
    }

    private static function decodeText(int $encoding, string $bytes): string
    {
        return match ($encoding) {
            0 => self::latin1($bytes),
            1 => self::utf16($bytes),
            2 => (string) mb_convert_encoding($bytes, 'UTF-8', 'UTF-16BE'),
            default => $bytes,
        };
    }

    private static function utf16(string $bytes): string
    {
        // Each value starts with its own byte-order mark; a two-byte NUL separates values.
        $values = [];
        $current = '';
        for ($i = 0; $i + 1 < strlen($bytes); $i += 2) {
            $unit = substr($bytes, $i, 2);
            if ($unit === "\0\0") {
                $values[] = $current;
                $current = '';
            } else {
                $current .= $unit;
            }
        }
        $values[] = $current;

        $decoded = [];
        foreach ($values as $value) {
            $endian = str_starts_with($value, "\xFF\xFE") ? 'UTF-16LE' : 'UTF-16BE';
            if (str_starts_with($value, "\xFF\xFE") || str_starts_with($value, "\xFE\xFF")) {
                $value = substr($value, 2);
            }
            $decoded[] = (string) mb_convert_encoding($value, 'UTF-8', $endian);
        }

        return implode("\0", $decoded);
    }

    private static function latin1(string $bytes): string
    {
        return (string) mb_convert_encoding($bytes, 'UTF-8', 'ISO-8859-1');
    }

    private static function unsynchronise(string $data): string
    {
        return str_replace("\xFF\x00", "\xFF", $data);
    }

    // ---- FLAC ----------------------------------------------------------------

    private function readFlac(TrackTags $tags, int $start): void
    {
        $tags->mime = 'audio/flac';
        $offset = $start + 4;
        $read = 0;
        do {
            $header = $this->at($offset, 4);
            if (strlen($header) < 4) {
                return;
            }
            $last = (ord($header[0]) & 0x80) !== 0;
            $type = ord($header[0]) & 0x7F;
            $length = self::uint24(substr($header, 1, 3));
            $offset += 4;

            if ($type === 0) {
                $tags->recognised = true;  // a STREAMINFO block; a total of 0 samples just means "unknown"
                $info = $this->at($offset, 18);
                // Sample rate: 20 bits; total samples: 36 bits.
                $bits = self::uint64(substr($info, 10, 8));
                $sampleRate = ($bits >> 44) & 0xFFFFF;
                $samples = $bits & 0xFFFFFFFFF;
                if ($sampleRate > 0 && $samples > 0) {
                    $tags->duration = $samples / $sampleRate;
                }
            } elseif ($type === 4 && ($read += $length) <= self::MAX_TAG_BYTES) {
                $this->readVorbisComment($tags, $this->at($offset, $length));
            } elseif ($type === 6 && $tags->picture === null && $length <= self::MAX_PICTURE_BYTES) {
                $tags->picture = self::flacPicture($this->at($offset, $length));
            }
            $offset += $length;
        } while (!$last && $offset < $this->size);
    }

    /** A FLAC PICTURE block, also found base64-encoded in Vorbis comments. */
    private static function flacPicture(string $block): ?string
    {
        $offset = 4;
        $mimeLength = self::uint32(substr($block, $offset, 4));
        $offset += 4 + $mimeLength;
        $descriptionLength = self::uint32(substr($block, $offset, 4));
        $offset += 4 + $descriptionLength + 16;  // width, height, depth, colours
        $length = self::uint32(substr($block, $offset, 4));
        $picture = substr($block, $offset + 4, $length);

        return $picture !== '' ? $picture : null;
    }

    private function readVorbisComment(TrackTags $tags, string $data): void
    {
        $offset = 4 + self::uint32le(substr($data, 0, 4));  // vendor string
        $count = self::uint32le(substr($data, $offset, 4));
        $offset += 4;
        for ($i = 0; $i < $count && $offset + 4 <= strlen($data); $i++) {
            $length = self::uint32le(substr($data, $offset, 4));
            $comment = substr($data, $offset + 4, $length);
            $offset += 4 + $length;

            $eq = strpos($comment, '=');
            if ($eq === false) {
                continue;
            }
            $key = strtoupper(substr($comment, 0, $eq));
            $value = substr($comment, $eq + 1);
            if (isset(self::VORBIS_FIELDS[$key])) {
                $tags->offer(self::VORBIS_FIELDS[$key], $value);
            } elseif ($key === 'METADATA_BLOCK_PICTURE' && $tags->picture === null) {
                $block = base64_decode($value, true);
                $tags->picture = $block !== false ? self::flacPicture($block) : null;
            }
        }
    }

    // ---- Ogg (Vorbis, Opus) --------------------------------------------------

    private function readOgg(TrackTags $tags): void
    {
        $packets = $this->oggPackets(2);
        $first = $packets[0] ?? '';
        $rate = 0;
        $preSkip = 0;

        $tags->recognised = str_starts_with($first, "\x01vorbis") || str_starts_with($first, 'OpusHead')
            || str_starts_with($first, "\x7FFLAC");
        if (str_starts_with($first, "\x01vorbis")) {
            $tags->mime = 'audio/ogg; codecs="vorbis"';
            $rate = self::uint32le(substr($first, 12, 4));
            $comments = $packets[1] ?? '';
            if (str_starts_with($comments, "\x03vorbis")) {
                $this->readVorbisComment($tags, substr($comments, 7));
            }
        } elseif (str_starts_with($first, 'OpusHead')) {
            $tags->mime = 'audio/ogg; codecs="opus"';
            $rate = 48000;  // Opus granule positions always count 48 kHz samples
            $preSkip = ord($first[10]) | (ord($first[11]) << 8);
            $comments = $packets[1] ?? '';
            if (str_starts_with($comments, 'OpusTags')) {
                $this->readVorbisComment($tags, substr($comments, 8));
            }
        } elseif (str_starts_with($first, "\x7FFLAC")) {
            $tags->mime = 'audio/ogg; codecs="flac"';
        }

        // The last page's granule position is the stream's length in samples.
        $tail = $this->at(max(0, $this->size - 65536), 65536);
        $last = strrpos($tail, 'OggS');
        if ($rate > 0 && $last !== false && strlen($tail) >= $last + 14) {
            $granule = self::uint64le(substr($tail, $last + 6, 8));
            if ($granule > $preSkip) {
                $tags->duration = ($granule - $preSkip) / $rate;
            }
        }
    }

    /**
     * The first $count packets of the first logical stream.
     *
     * @return list<string>
     */
    private function oggPackets(int $count): array
    {
        $packets = [];
        $packet = '';
        $offset = 0;
        $serial = null;
        while (count($packets) < $count && $offset < $this->size && strlen($packet) <= self::MAX_TAG_BYTES) {
            $header = $this->at($offset, 27);
            if (strlen($header) < 27 || !str_starts_with($header, 'OggS')) {
                break;
            }
            $pageSerial = substr($header, 14, 4);
            $segments = ord($header[26]);
            $lacing = $this->at($offset + 27, $segments);
            $offset += 27 + $segments;
            $body = $this->at($offset, array_sum(array_map(ord(...), str_split($lacing))));
            $offset += strlen($body);
            if ($serial !== null && $pageSerial !== $serial) {
                continue;  // another stream interleaved in the file
            }
            $serial = $pageSerial;

            $position = 0;
            foreach (str_split($lacing) as $byte) {
                $length = ord($byte);
                $packet .= substr($body, $position, $length);
                $position += $length;
                if ($length < 255) {
                    $packets[] = $packet;
                    $packet = '';
                    if (count($packets) === $count) {
                        break;
                    }
                }
            }
        }

        return $packets;
    }

    // ---- MP4 / M4A -----------------------------------------------------------

    private function readMp4(TrackTags $tags): void
    {
        $tags->mime = 'audio/mp4';
        $this->readMp4Boxes($tags, 0, $this->size, 0);
    }

    private function readMp4Boxes(TrackTags $tags, int $start, int $end, int $depth): void
    {
        $offset = $start;
        while ($offset + 8 <= $end && $depth < 10) {
            $header = $this->at($offset, 16);
            $size = self::uint32(substr($header, 0, 4));
            $type = substr($header, 4, 4);
            $headerLength = 8;
            if ($size === 1) {
                $size = self::uint64(substr($header, 8, 8));
                $headerLength = 16;
            } elseif ($size === 0) {
                $size = $end - $offset;  // runs to the end
            }
            if ($size < $headerLength || $offset + $size > $end) {
                return;
            }
            $bodyStart = $offset + $headerLength;
            $bodyEnd = $offset + $size;

            if (in_array($type, self::MP4_CONTAINERS, true)) {
                if ($type === 'ilst') {
                    $this->readMp4Items($tags, $bodyStart, $bodyEnd);
                } else {
                    $this->readMp4Boxes($tags, $bodyStart, $bodyEnd, $depth + 1);
                }
            } elseif ($type === 'meta') {
                // A full box (4 bytes of version and flags) in MP4; a plain one in QuickTime.
                $skip = $this->at($bodyStart + 4, 4) === 'hdlr' ? 0 : 4;
                $this->readMp4Boxes($tags, $bodyStart + $skip, $bodyEnd, $depth + 1);
            } elseif ($type === 'mvhd') {
                $box = $this->at($bodyStart, 32);
                [$scale, $duration] = ord($box[0]) === 1
                    ? [self::uint32(substr($box, 20, 4)), self::uint64(substr($box, 24, 8))]
                    : [self::uint32(substr($box, 12, 4)), self::uint32(substr($box, 16, 4))];
                if ($scale > 0) {
                    $tags->duration = $duration / $scale;
                }
            } elseif ($type === 'trak') {
                $tags->recognised = true;
                $this->readMp4Boxes($tags, $bodyStart, $bodyEnd, $depth + 1);
            } elseif ($type === 'stsd') {
                // The first sample entry's type is the codec.
                $codec = $this->at($bodyStart + 12, 4);
                $tags->mime = match ($codec) {
                    'mp4a' => 'audio/mp4; codecs="mp4a.40.2"',
                    'alac' => 'audio/mp4; codecs="alac"',
                    'fLaC' => 'audio/mp4; codecs="flac"',
                    'Opus' => 'audio/mp4; codecs="opus"',
                    default => $tags->mime,
                };
            }
            $offset = $bodyEnd;
        }
    }

    private function readMp4Items(TrackTags $tags, int $start, int $end): void
    {
        $offset = $start;
        while ($offset + 8 <= $end) {
            $size = self::uint32($this->at($offset, 4));
            $item = $this->at($offset + 4, 4);
            if ($size < 8 || $offset + $size > $end) {
                return;
            }
            // Each item holds a 'data' box: type indicator (4), locale (4), value.
            $data = $this->at($offset + 8, min($size - 8, self::MAX_TAG_BYTES));
            $offset += $size;
            if (substr($data, 4, 4) !== 'data') {
                continue;
            }
            $value = substr($data, 16, self::uint32(substr($data, 0, 4)) - 16);

            if (isset(self::MP4_ITEMS[$item])) {
                $tags->offer(self::MP4_ITEMS[$item], $value);
            } elseif ($item === 'trkn' || $item === 'disk') {
                $number = strlen($value) >= 4 ? (ord($value[2]) << 8) | ord($value[3]) : 0;
                $tags->offer($item === 'trkn' ? 'track' : 'disc', (string) $number);
            } elseif ($item === 'gnre' && strlen($value) >= 2) {
                $tags->offer('genre', self::GENRES[((ord($value[0]) << 8) | ord($value[1])) - 1] ?? '');
            } elseif ($item === 'cpil') {
                $tags->offer('compilation', $value !== '' && ord($value[0]) === 1 ? '1' : '0');
            } elseif ($item === 'covr' && $tags->picture === null && strlen($value) <= self::MAX_PICTURE_BYTES) {
                $tags->picture = $value;
            }
        }
    }

    // ---- WAV -----------------------------------------------------------------

    private function readWav(TrackTags $tags): void
    {
        $tags->mime = 'audio/wav';
        $offset = 12;
        $byteRate = 0;
        while ($offset + 8 <= $this->size) {
            $header = $this->at($offset, 8);
            $id = substr($header, 0, 4);
            $length = self::uint32le(substr($header, 4, 4));
            $body = $offset + 8;
            if ($id === 'fmt ') {
                $tags->recognised = true;
                $byteRate = self::uint32le($this->at($body + 8, 4));
            } elseif ($id === 'data' && $byteRate > 0) {
                $tags->duration = min($length, $this->size - $body) / $byteRate;
            } elseif ($id === 'LIST' && $this->at($body, 4) === 'INFO' && $length <= self::MAX_TAG_BYTES) {
                $info = $this->at($body + 4, $length - 4);
                for ($i = 0; $i + 8 <= strlen($info);) {
                    $key = substr($info, $i, 4);
                    $size = self::uint32le(substr($info, $i + 4, 4));
                    $value = rtrim(substr($info, $i + 8, $size), "\0");
                    $field = ['INAM' => 'title', 'IART' => 'artist', 'IPRD' => 'album', 'ICRD' => 'year',
                        'IGNR' => 'genre', 'ITRK' => 'track'][$key] ?? null;
                    if ($field !== null) {
                        $tags->offer($field, mb_check_encoding($value, 'UTF-8') ? $value : self::latin1($value));
                    }
                    $i += 8 + $size + ($size & 1);
                }
            }
            $offset = $body + $length + ($length & 1);
        }
    }

    // ---- Bytes ---------------------------------------------------------------

    private function at(int $offset, int $length): string
    {
        if ($length <= 0 || $offset < 0 || $offset >= $this->size) {
            return '';
        }
        fseek($this->file, $offset);
        $bytes = '';
        while (strlen($bytes) < $length && !feof($this->file)) {
            $chunk = fread($this->file, max(1, min($length - strlen($bytes), 1 << 20)));
            if ($chunk === false || $chunk === '') {
                break;
            }
            $bytes .= $chunk;
        }

        return $bytes;
    }

    private static function syncsafe(string $bytes): int
    {
        $value = 0;
        foreach (str_split(str_pad($bytes, 4, "\0")) as $byte) {
            $value = ($value << 7) | (ord($byte) & 0x7F);
        }

        return $value;
    }

    private static function uint24(string $bytes): int
    {
        return self::bigEndian($bytes, 3);
    }

    private static function uint32(string $bytes): int
    {
        return self::bigEndian($bytes, 4);
    }

    private static function uint64(string $bytes): int
    {
        return self::bigEndian($bytes, 8);
    }

    private static function bigEndian(string $bytes, int $length): int
    {
        $value = 0;
        foreach (str_split(str_pad(substr($bytes, 0, $length), $length, "\0")) as $byte) {
            $value = ($value << 8) | ord($byte);
        }

        return $value;
    }

    private static function uint32le(string $bytes): int
    {
        return self::bigEndian(strrev(str_pad(substr($bytes, 0, 4), 4, "\0")), 4);
    }

    private static function uint64le(string $bytes): int
    {
        return self::bigEndian(strrev(str_pad(substr($bytes, 0, 8), 8, "\0")), 8);
    }
}

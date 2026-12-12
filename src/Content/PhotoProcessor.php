<?php

declare(strict_types=1);

namespace BroChat\Content;

use GdImage;

/**
 * Validates uploaded images and re-encodes them into a full-size copy and a thumbnail.
 *
 * Re-encoding with GD means only pixels survive: camera metadata,
 * including GPS location, is dropped, and anything that merely
 * pretends to be an image is rejected.
 */
final class PhotoProcessor
{
    public const int MAX_PHOTOS_PER_POST = 4;
    public const int MAX_UPLOAD_BYTES = 25 * 1024 * 1024;
    private const int MAX_PIXELS = 50_000_000;
    private const int FULL_EDGE = 2048;
    private const int THUMB_EDGE = 800;
    private const int JPEG_QUALITY = 85;

    private const array ACCEPTED_TYPES = [
        'image/jpeg' => IMAGETYPE_JPEG,
        'image/png' => IMAGETYPE_PNG,
        'image/gif' => IMAGETYPE_GIF,
        'image/webp' => IMAGETYPE_WEBP,
    ];

    public function __construct(private readonly string $mediaDir) {}

    /**
     * @throws PhotoException if the file is not an acceptable image
     */
    public function process(string $uploadedPath): ProcessedPhoto
    {
        $size = @filesize($uploadedPath);
        if ($size === false || $size === 0) {
            throw new PhotoException('The upload was empty.');
        }
        if ($size > self::MAX_UPLOAD_BYTES) {
            throw new PhotoException('Photos must be smaller than ' . (self::MAX_UPLOAD_BYTES >> 20) . ' MB.');
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($uploadedPath);
        $info = @getimagesize($uploadedPath);
        if (!isset(self::ACCEPTED_TYPES[$mime]) || $info === false || $info[2] !== self::ACCEPTED_TYPES[$mime]) {
            throw new PhotoException('Only JPEG, PNG, GIF and WebP photos are supported.');
        }
        [$width, $height] = $info;
        if ($width < 1 || $height < 1 || $width * $height > self::MAX_PIXELS) {
            throw new PhotoException('That photo has too many pixels.');
        }

        // Decoding a large photo takes width × height × ~5 bytes.
        $this->raiseMemoryLimit($width * $height * 6 + 64 * 1024 * 1024);

        $image = @imagecreatefromstring((string) file_get_contents($uploadedPath));
        if ($image === false) {
            throw new PhotoException('That photo could not be read.');
        }

        if ($mime === 'image/jpeg') {
            $image = $this->applyExifOrientation($image, $uploadedPath);
        }

        // Keep PNG and GIF (screenshots, graphics) lossless; photos become JPEG.
        $extension = in_array($mime, ['image/png', 'image/gif'], true) ? 'png' : 'jpg';
        $name = date('Y/m/') . bin2hex(random_bytes(12));

        $full = $this->resize($image, self::FULL_EDGE);
        $thumb = $this->resize($image, self::THUMB_EDGE);

        $processed = new ProcessedPhoto(
            filename: "{$name}.{$extension}",
            thumbnail: "{$name}.thumb.{$extension}",
            width: imagesx($full),
            height: imagesy($full),
        );
        try {
            $this->save($full, $processed->filename, $extension);
            $this->save($thumb, $processed->thumbnail, $extension);
        } catch (\Throwable $e) {
            // Don't leave half a photo behind: the caller never learns these names.
            $this->deleteFiles($processed->filename, $processed->thumbnail);
            throw $e;
        }

        return $processed;
    }

    /**
     * Delete a photo's files. Missing files are ignored.
     */
    public function deleteFiles(string ...$filenames): void
    {
        foreach ($filenames as $filename) {
            $path = $this->mediaDir . '/' . $filename;
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    private function applyExifOrientation(GdImage $image, string $path): GdImage
    {
        $exif = function_exists('exif_read_data') ? @exif_read_data($path) : false;
        $orientation = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;

        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        }
        // imagerotate() turns counter-clockwise.
        $angle = match ($orientation) {
            3, 4 => 180,
            6, 7 => 270,
            5, 8 => 90,
            default => 0,
        };
        if ($angle === 0) {
            return $image;
        }

        $rotated = imagerotate($image, $angle, 0);

        return $rotated === false ? $image : $rotated;
    }

    private function resize(GdImage $image, int $maxEdge): GdImage
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $scale = min(1.0, $maxEdge / max($width, $height));
        $newWidth = max(1, (int) round($width * $scale));
        $newHeight = max(1, (int) round($height * $scale));

        $resized = imagecreatetruecolor($newWidth, $newHeight);
        imagealphablending($resized, false);
        imagesavealpha($resized, true);
        imagecopyresampled($resized, $image, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);

        return $resized;
    }

    private function save(GdImage $image, string $filename, string $extension): void
    {
        $path = $this->mediaDir . '/' . $filename;
        $dir = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new \RuntimeException("Cannot create directory {$dir}");
        }

        if ($extension === 'png') {
            $ok = imagepng($image, $path, 6);
        } else {
            // JPEG has no transparency: flatten onto white.
            $flat = imagecreatetruecolor(imagesx($image), imagesy($image));
            imagefill($flat, 0, 0, (int) imagecolorallocate($flat, 255, 255, 255));
            imagecopy($flat, $image, 0, 0, 0, 0, imagesx($image), imagesy($image));
            imageinterlace($flat, true);
            $ok = imagejpeg($flat, $path, self::JPEG_QUALITY);
        }
        if (!$ok) {
            throw new \RuntimeException("Cannot write {$path}");
        }
    }

    private function raiseMemoryLimit(int $bytes): void
    {
        $current = ini_get('memory_limit');
        if ($current === '-1') {
            return;
        }
        if (ini_parse_quantity($current) < $bytes) {
            ini_set('memory_limit', (string) $bytes);
        }
    }
}

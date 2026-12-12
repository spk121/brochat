<?php

declare(strict_types=1);

namespace BroChat\Http;

/**
 * Serves a file, with byte ranges so audio players can seek.
 *
 * Behind nginx, pass an X-Accel-Redirect URI and nginx does the sending;
 * otherwise PHP streams the file in chunks.
 */
final class FileResponse
{
    private const int CHUNK = 256 * 1024;

    public static function create(
        Request $request,
        string $path,
        string $contentType,
        ?string $accelUri = null,
        string $cacheControl = 'private, max-age=86400',
    ): Response {
        $headers = ['Content-Type' => $contentType, 'Cache-Control' => $cacheControl];
        if ($accelUri !== null) {
            // nginx answers the Range header itself, from the file at this internal location.
            return new Response('', 200, $headers + ['X-Accel-Redirect' => $accelUri]);
        }
        $headers['Accept-Ranges'] = 'bytes';

        $size = (int) filesize($path);
        $range = self::range((string) ($request->server['HTTP_RANGE'] ?? ''), $size);
        if ($range === false) {
            return new Response('', 416, $headers + ['Content-Range' => "bytes */{$size}"]);
        }
        [$start, $end] = $range ?? [0, $size - 1];
        $length = max(0, $end - $start + 1);
        if ($range !== null) {
            $headers['Content-Range'] = "bytes {$start}-{$end}/{$size}";
        }
        $headers['Content-Length'] = (string) $length;

        $response = new Response('', $range !== null ? 206 : 200, $headers);
        if ($request->method === 'HEAD') {
            return $response;
        }

        return $response->withStream(static function () use ($path, $start, $length): void {
            $file = fopen($path, 'rb');
            if ($file === false) {
                return;
            }
            fseek($file, $start);
            $left = $length;
            while ($left > 0 && !feof($file) && connection_status() === CONNECTION_NORMAL) {
                $chunk = fread($file, min(self::CHUNK, $left));
                if ($chunk === false || $chunk === '') {
                    break;
                }
                echo $chunk;
                flush();
                $left -= strlen($chunk);
            }
            fclose($file);
        });
    }

    /**
     * Parse a single "bytes=" range.
     *
     * @return array{int, int}|false|null [start, end] inclusive; null for the whole file; false if unsatisfiable
     */
    public static function range(string $header, int $size): array|false|null
    {
        if (preg_match('/^bytes=(\d*)-(\d*)$/', trim($header), $m) !== 1 || ($m[1] === '' && $m[2] === '')) {
            return null;  // absent, malformed or several ranges: send it all, which is always allowed
        }
        if ($m[1] === '') {
            $suffix = (int) $m[2];  // the last N bytes
            if ($suffix === 0) {
                return false;
            }

            return [max(0, $size - $suffix), $size - 1];
        }
        $start = (int) $m[1];
        $end = $m[2] === '' ? $size - 1 : min((int) $m[2], $size - 1);
        if ($start >= $size || $start > $end) {
            return false;
        }

        return [$start, $end];
    }
}

<?php

declare(strict_types=1);

namespace BroChat\Http;

final readonly class Request
{
    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed> $post
     * @param array<string, mixed> $files
     * @param array<string, mixed> $server
     */
    public function __construct(
        public string $method,
        public string $path,
        public array $query = [],
        public array $post = [],
        public array $files = [],
        public array $server = [],
    ) {}

    public static function fromGlobals(): self
    {
        $path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);

        return new self(
            method: strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')),
            path: is_string($path) && $path !== '' ? $path : '/',
            query: $_GET,
            post: $_POST,
            files: $_FILES,
            server: $_SERVER,
        );
    }

    public function query(string $key, string $default = ''): string
    {
        $value = $this->query[$key] ?? $default;

        return is_string($value) ? $value : $default;
    }

    public function input(string $key, string $default = ''): string
    {
        $value = $this->post[$key] ?? $default;

        return is_string($value) ? $value : $default;
    }

    /**
     * @return list<string>
     */
    public function inputList(string $key): array
    {
        $value = $this->post[$key] ?? [];

        return is_array($value) ? array_values(array_filter($value, is_string(...))) : [];
    }

    /**
     * @return array<int|string, string>
     */
    public function inputMap(string $key): array
    {
        $value = $this->post[$key] ?? [];

        return is_array($value) ? array_filter($value, is_string(...)) : [];
    }

    public function page(): int
    {
        return max(1, (int) $this->query('page', '1'));
    }

    public function clientIp(): string
    {
        // Behind nginx on the same host REMOTE_ADDR is the real client.
        return (string) ($this->server['REMOTE_ADDR'] ?? '0.0.0.0');
    }

    public function isHttps(): bool
    {
        $https = (string) ($this->server['HTTPS'] ?? '');

        return ($https !== '' && $https !== 'off')
            || ($this->server['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    }

    /**
     * True when PHP threw the request body away because it exceeded post_max_size.
     */
    public function exceededPostMaxSize(): bool
    {
        return $this->method === 'POST'
            && $this->post === []
            && $this->files === []
            && (int) ($this->server['CONTENT_LENGTH'] ?? 0) > 0;
    }

    /**
     * Uploaded files for a multiple file input such as name="photos[]", one array per file.
     *
     * @return list<array{name: string, tmp_name: string, error: int, size: int}>
     */
    public function uploadedFiles(string $key): array
    {
        $field = $this->files[$key] ?? null;
        if (!is_array($field) || !is_array($field['error'] ?? null)) {
            return [];
        }

        $files = [];
        foreach ($field['error'] as $i => $error) {
            if ((int) $error === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            $files[] = [
                'name' => (string) ($field['name'][$i] ?? ''),
                'tmp_name' => (string) ($field['tmp_name'][$i] ?? ''),
                'error' => (int) $error,
                'size' => (int) ($field['size'][$i] ?? 0),
            ];
        }

        return $files;
    }
}

<?php

declare(strict_types=1);

namespace BroChat;

use RuntimeException;

/**
 * Immutable application settings, loaded from an INI file.
 */
final readonly class Config
{
    public function __construct(
        public string $siteTitle = 'BroChat',
        public string $siteDescription = '',
        public string $baseUrl = 'http://localhost:8080',
        public string $dataDir = 'data',
        public string $mediaDir = 'public/media',
        public string $mediaUrl = '/media',
        public string $timezone = 'UTC',
        public int $sessionDays = 30,
        public int $postMaxLength = 5000,
        public bool $debug = false,
        public string $chatListen = 'tcp://127.0.0.1:8765',
        public string $chatUrl = '',
        public string $musicDir = '',
        public string $musicAccelPrefix = '',
    ) {}

    /**
     * Load settings from an INI file. Relative paths are resolved against $rootDir.
     */
    public static function fromIniFile(string $path, string $rootDir): self
    {
        if (!is_file($path)) {
            throw new RuntimeException("Configuration file not found: {$path}");
        }

        $values = parse_ini_file($path, false, INI_SCANNER_TYPED);
        if ($values === false) {
            throw new RuntimeException("Configuration file is not valid INI: {$path}");
        }

        $defaults = new self();
        $string = static fn(string $key, string $default): string => (string) ($values[$key] ?? $default);

        return new self(
            siteTitle: $string('site_title', $defaults->siteTitle),
            siteDescription: $string('site_description', $defaults->siteDescription),
            baseUrl: rtrim($string('base_url', $defaults->baseUrl), '/'),
            dataDir: self::resolvePath($string('data_dir', $defaults->dataDir), $rootDir),
            mediaDir: self::resolvePath($string('media_dir', $defaults->mediaDir), $rootDir),
            mediaUrl: rtrim($string('media_url', $defaults->mediaUrl), '/'),
            timezone: $string('timezone', $defaults->timezone),
            sessionDays: (int) ($values['session_days'] ?? $defaults->sessionDays),
            postMaxLength: (int) ($values['post_max_length'] ?? $defaults->postMaxLength),
            debug: (bool) ($values['debug'] ?? $defaults->debug),
            chatListen: $string('chat_listen', $defaults->chatListen),
            chatUrl: $string('chat_url', $defaults->chatUrl),
            musicDir: $string('music_dir', '') === '' ? '' : self::resolvePath($string('music_dir', ''), $rootDir),
            musicAccelPrefix: $string('music_accel_prefix', $defaults->musicAccelPrefix),
        );
    }

    /**
     * Locate the configuration file: $BROCHAT_CONFIG, else config/brochat.ini.
     */
    public static function load(string $rootDir): self
    {
        $path = getenv('BROCHAT_CONFIG') ?: $rootDir . '/config/brochat.ini';

        return self::fromIniFile($path, $rootDir);
    }

    public function databasePath(): string
    {
        return $this->dataDir . '/brochat.sqlite';
    }

    public function sessionDir(): string
    {
        return $this->dataDir . '/sessions';
    }

    public function musicEnabled(): bool
    {
        return $this->musicDir !== '';
    }

    /** Album covers, made by the music scanner. */
    public function coverDir(): string
    {
        return $this->dataDir . '/covers';
    }

    /**
     * The site's origin, e.g. "https://bro.example": the only page origin the chat server accepts.
     */
    public function origin(): string
    {
        $parts = parse_url($this->baseUrl);
        $origin = ($parts['scheme'] ?? 'http') . '://' . ($parts['host'] ?? 'localhost');

        $port = $parts['port'] ?? null;
        $defaultPort = ($parts['scheme'] ?? 'http') === 'https' ? 443 : 80;

        // Browsers leave a default port out of Origin, so it must be left out here too.
        return $port !== null && $port !== $defaultPort ? "{$origin}:{$port}" : $origin;
    }

    /**
     * Where browsers open the chat WebSocket: chat_url, or /chat/socket on the site itself.
     */
    public function chatSocketUrl(): string
    {
        if ($this->chatUrl !== '') {
            return $this->chatUrl;
        }

        return (string) preg_replace('#^http#', 'ws', $this->origin()) . '/chat/socket';
    }

    private static function resolvePath(string $path, string $rootDir): string
    {
        return str_starts_with($path, '/') ? $path : rtrim($rootDir, '/') . '/' . $path;
    }
}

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

    private static function resolvePath(string $path, string $rootDir): string
    {
        return str_starts_with($path, '/') ? $path : rtrim($rootDir, '/') . '/' . $path;
    }
}

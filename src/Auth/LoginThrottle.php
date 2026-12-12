<?php

declare(strict_types=1);

namespace BroChat\Auth;

use BroChat\Clock;
use BroChat\Database;

/**
 * Slows down password guessing: after too many failures for an IP address
 * or a username within the window, further attempts are refused.
 */
final class LoginThrottle
{
    public function __construct(
        private readonly Database $db,
        private readonly int $maxFailures = 5,
        private readonly int $windowMinutes = 15,
    ) {}

    public function isLocked(string $ip, string $username): bool
    {
        $since = Clock::now("-{$this->windowMinutes} minutes");
        foreach (self::keys($ip, $username) as $key) {
            $failures = (int) $this->db->fetchValue(
                'SELECT COUNT(*) FROM login_failures WHERE throttle_key = ? AND attempted_at > ?',
                [$key, $since],
            );
            if ($failures >= $this->maxFailures) {
                return true;
            }
        }

        return false;
    }

    public function recordFailure(string $ip, string $username): void
    {
        foreach (self::keys($ip, $username) as $key) {
            $this->db->execute(
                'INSERT INTO login_failures (throttle_key, attempted_at) VALUES (?, ?)',
                [$key, Clock::now()],
            );
        }
        // Old rows are useless; prune them as we go.
        $this->db->execute('DELETE FROM login_failures WHERE attempted_at < ?', [Clock::now('-1 day')]);
    }

    public function clear(string $ip, string $username): void
    {
        $this->db->execute(
            'DELETE FROM login_failures WHERE throttle_key IN (?, ?)',
            self::keys($ip, $username),
        );
    }

    /**
     * @return array{string, string}
     */
    private static function keys(string $ip, string $username): array
    {
        return ['ip:' . $ip, 'user:' . mb_strtolower($username)];
    }
}

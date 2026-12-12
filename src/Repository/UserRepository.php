<?php

declare(strict_types=1);

namespace BroChat\Repository;

use BroChat\Clock;
use BroChat\Database;
use BroChat\Model\User;

final class UserRepository
{
    public const string USERNAME_PATTERN = '/^[A-Za-z0-9_]{2,30}$/';
    public const int MIN_PASSWORD_LENGTH = 10;
    /** bcrypt ignores everything after the first 72 bytes. */
    public const int MAX_PASSWORD_BYTES = 72;
    private const string DUMMY_HASH = '$2y$10$45O.UIC3gsWy1EvG8L/9dOxOjFMT1u5hdcxyXbFWrusSECxg1tgtC';

    public function __construct(private readonly Database $db) {}

    public function find(int $id): ?User
    {
        $row = $this->db->fetchOne('SELECT * FROM users WHERE id = ?', [$id]);

        return $row === null ? null : User::fromRow($row);
    }

    public function findByUsername(string $username): ?User
    {
        $row = $this->db->fetchOne('SELECT * FROM users WHERE username = ?', [$username]);

        return $row === null ? null : User::fromRow($row);
    }

    /**
     * @return list<User>
     */
    public function all(): array
    {
        return array_map(
            User::fromRow(...),
            $this->db->fetchAll('SELECT * FROM users ORDER BY is_active DESC, username COLLATE NOCASE'),
        );
    }

    public function count(): int
    {
        return (int) $this->db->fetchValue('SELECT COUNT(*) FROM users');
    }

    public function create(string $username, string $displayName, string $password, ?int $invitedBy = null): User
    {
        $now = Clock::now();
        $this->db->execute(
            'INSERT INTO users (username, display_name, password_hash, invited_by, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?)',
            [$username, $displayName, password_hash($password, PASSWORD_DEFAULT), $invitedBy, $now, $now],
        );

        return $this->find($this->db->lastInsertId()) ?? throw new \LogicException('Inserted user vanished');
    }

    /**
     * Return the user if the password is right and the account is active.
     */
    public function verifyCredentials(string $username, string $password): ?User
    {
        $row = $this->db->fetchOne('SELECT * FROM users WHERE username = ?', [$username]);

        // Check against a dummy hash for unknown usernames, so the response
        // time doesn't reveal which usernames exist.
        $hash = $row !== null ? (string) $row['password_hash'] : self::DUMMY_HASH;
        $valid = password_verify($password, $hash);
        if ($row === null || !$valid || !$row['is_active']) {
            return null;
        }

        if (password_needs_rehash($hash, PASSWORD_DEFAULT)) {
            // Same password, stronger hash: not a credential change, so sessions stay valid.
            // Only if the hash is still the one we checked, so a concurrent reset isn't undone.
            $this->db->execute(
                'UPDATE users SET password_hash = ? WHERE id = ? AND password_hash = ?',
                [password_hash($password, PASSWORD_DEFAULT), (int) $row['id'], $hash],
            );
        }

        return User::fromRow($row);
    }

    /**
     * Replace a password. This ends every existing session for the user and
     * cancels their unused password-reset links.
     *
     * @param ?int $expectedEpoch if given, only change the password if the account's
     *        session epoch is still this, i.e. nobody has changed the password since
     * @return bool false if $expectedEpoch no longer matched and nothing changed
     */
    public function setPassword(int $userId, string $password, ?int $expectedEpoch = null): bool
    {
        $hash = password_hash($password, PASSWORD_DEFAULT);

        return $this->db->transaction(function () use ($userId, $hash, $expectedEpoch): bool {
            $changed = $this->db->execute(
                'UPDATE users SET password_hash = ?, session_epoch = session_epoch + 1, updated_at = ?
                 WHERE id = ? AND (? IS NULL OR session_epoch = ?)',
                [$hash, Clock::now(), $userId, $expectedEpoch, $expectedEpoch],
            );
            if ($changed !== 1) {
                return false;
            }
            $this->db->execute('DELETE FROM password_resets WHERE user_id = ? AND used_at IS NULL', [$userId]);

            return true;
        });
    }

    public function updateProfile(int $userId, string $displayName, string $bio): void
    {
        $this->db->execute(
            'UPDATE users SET display_name = ?, bio = ?, updated_at = ? WHERE id = ?',
            [$displayName, $bio, Clock::now(), $userId],
        );
    }

    /**
     * Switch an account on or off. Switching off also ends its sessions, so they
     * stay ended even if the account is switched back on before they make a request.
     */
    public function setActive(int $userId, bool $active): void
    {
        $this->db->execute(
            'UPDATE users SET is_active = ?, session_epoch = session_epoch + ?, updated_at = ? WHERE id = ?',
            [$active ? 1 : 0, $active ? 0 : 1, Clock::now(), $userId],
        );
    }

    public function recordLogin(int $userId): void
    {
        $this->db->execute('UPDATE users SET last_login_at = ? WHERE id = ?', [Clock::now(), $userId]);
    }

    /**
     * Check a proposed new account. Returns a list of problems, empty if it is fine.
     *
     * @return list<string>
     */
    public function validateNewAccount(string $username, string $displayName, string $password, string $confirm): array
    {
        $errors = [];
        if (preg_match(self::USERNAME_PATTERN, $username) !== 1) {
            $errors[] = 'Usernames are 2–30 letters, digits or underscores.';
        } elseif ($this->findByUsername($username) !== null) {
            $errors[] = 'That username is taken.';
        }
        if (trim($displayName) === '' || mb_strlen($displayName) > 50) {
            $errors[] = 'Display name must be 1–50 characters.';
        }

        return [...$errors, ...self::validatePassword($password, $confirm)];
    }

    /**
     * @return list<string>
     */
    public static function validatePassword(string $password, string $confirm): array
    {
        $errors = [];
        if (mb_strlen($password) < self::MIN_PASSWORD_LENGTH) {
            $errors[] = 'Passwords must be at least ' . self::MIN_PASSWORD_LENGTH . ' characters.';
        }
        if (strlen($password) > self::MAX_PASSWORD_BYTES) {
            $errors[] = 'Passwords can be at most ' . self::MAX_PASSWORD_BYTES . ' bytes (72 plain letters, fewer with accents or emoji).';
        }
        if ($password !== $confirm) {
            $errors[] = 'The two passwords do not match.';
        }

        return $errors;
    }
}

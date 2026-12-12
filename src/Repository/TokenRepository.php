<?php

declare(strict_types=1);

namespace BroChat\Repository;

use BroChat\Clock;
use BroChat\Database;
use BroChat\Model\Invite;

/**
 * Single-use secret links: invitations for new authors and password resets.
 *
 * Only a SHA-256 hash of each token is stored, so a leaked database
 * does not leak working links.
 */
final class TokenRepository
{
    public const int INVITE_DAYS = 7;
    public const int RESET_HOURS = 48;

    public function __construct(private readonly Database $db) {}

    public function createInvite(?int $createdBy, string $note = ''): string
    {
        $token = self::newToken();
        $this->db->execute(
            'INSERT INTO invites (token_hash, note, created_by, created_at, expires_at) VALUES (?, ?, ?, ?, ?)',
            [self::hash($token), $note, $createdBy, Clock::now(), Clock::now('+' . self::INVITE_DAYS . ' days')],
        );

        return $token;
    }

    public function findValidInvite(string $token): ?Invite
    {
        $row = $this->db->fetchOne(
            'SELECT i.*, u.username AS created_by_username
             FROM invites i LEFT JOIN users u ON u.id = i.created_by
             WHERE i.token_hash = ? AND i.used_at IS NULL AND i.expires_at > ?',
            [self::hash($token), Clock::now()],
        );

        return $row === null ? null : Invite::fromRow($row);
    }

    public function markInviteUsed(int $inviteId, int $usedBy): void
    {
        $this->db->execute(
            'UPDATE invites SET used_by = ?, used_at = ? WHERE id = ?',
            [$usedBy, Clock::now(), $inviteId],
        );
    }

    /**
     * @return list<Invite>
     */
    public function pendingInvites(): array
    {
        return array_map(Invite::fromRow(...), $this->db->fetchAll(
            'SELECT i.*, u.username AS created_by_username
             FROM invites i LEFT JOIN users u ON u.id = i.created_by
             WHERE i.used_at IS NULL AND i.expires_at > ?
             ORDER BY i.created_at DESC',
            [Clock::now()],
        ));
    }

    public function revokeInvite(int $inviteId): void
    {
        $this->db->execute('DELETE FROM invites WHERE id = ? AND used_at IS NULL', [$inviteId]);
    }

    public function createPasswordReset(int $userId, ?int $createdBy): string
    {
        // Any older unused link for this user stops working.
        $this->db->execute('DELETE FROM password_resets WHERE user_id = ? AND used_at IS NULL', [$userId]);

        $token = self::newToken();
        $this->db->execute(
            'INSERT INTO password_resets (user_id, token_hash, created_by, created_at, expires_at) VALUES (?, ?, ?, ?, ?)',
            [$userId, self::hash($token), $createdBy, Clock::now(), Clock::now('+' . self::RESET_HOURS . ' hours')],
        );

        return $token;
    }

    /**
     * @return array{id: int, user_id: int}|null
     */
    public function findValidPasswordReset(string $token): ?array
    {
        $row = $this->db->fetchOne(
            'SELECT id, user_id FROM password_resets WHERE token_hash = ? AND used_at IS NULL AND expires_at > ?',
            [self::hash($token), Clock::now()],
        );

        return $row === null ? null : ['id' => (int) $row['id'], 'user_id' => (int) $row['user_id']];
    }

    public function markPasswordResetUsed(int $resetId): void
    {
        $this->db->execute('UPDATE password_resets SET used_at = ? WHERE id = ?', [Clock::now(), $resetId]);
    }

    private static function newToken(): string
    {
        return bin2hex(random_bytes(24));
    }

    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}

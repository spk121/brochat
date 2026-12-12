<?php

declare(strict_types=1);

namespace BroChat\Chat;

use BroChat\Model\User;
use RuntimeException;

/**
 * Short-lived proof that a logged-in author may join the chat.
 *
 * The web app and the chat server are separate processes that share only the
 * database and the data directory. The web app signs "user N, session epoch E,
 * valid until T" with a secret kept in the data directory; the chat server
 * checks the signature. A ticket is good for a minute: long enough to open a
 * socket, too short to be worth stealing.
 */
final class ChatTicket
{
    public const int LIFETIME = 60;
    private const string SECRET_FILE = 'chat.secret';

    private ?string $secret = null;

    public function __construct(private readonly string $dataDir) {}

    public function issue(User $user, int $now): string
    {
        $payload = self::base64url((string) json_encode([
            'u' => $user->id,
            'e' => $user->sessionEpoch,
            'x' => $now + self::LIFETIME,
        ]));

        return $payload . '.' . $this->sign($payload);
    }

    /**
     * @return array{userId: int, sessionEpoch: int}|null null if forged, mangled or expired
     */
    public function verify(string $ticket, int $now): ?array
    {
        $parts = explode('.', $ticket);
        if (count($parts) !== 2 || !hash_equals($this->sign($parts[0]), $parts[1])) {
            return null;
        }
        $data = json_decode((string) base64_decode(strtr($parts[0], '-_', '+/'), true), true);
        if (!is_array($data) || !is_int($data['u'] ?? null) || !is_int($data['e'] ?? null) || !is_int($data['x'] ?? null)) {
            return null;
        }
        if ($data['x'] < $now) {
            return null;
        }

        return ['userId' => $data['u'], 'sessionEpoch' => $data['e']];
    }

    private function sign(string $payload): string
    {
        return self::base64url(hash_hmac('sha256', $payload, $this->secret(), true));
    }

    private function secret(): string
    {
        if ($this->secret !== null) {
            return $this->secret;
        }

        $path = $this->dataDir . '/' . self::SECRET_FILE;
        if (!is_file($path)) {
            // Whichever process needs it first creates it. Write it aside and link it into
            // place, so nobody ever reads a half-written file and a lost race is harmless.
            $temp = tempnam($this->dataDir, 'secret');
            if ($temp !== false) {
                chmod($temp, 0600);
                file_put_contents($temp, bin2hex(random_bytes(32)));
                @link($temp, $path);
                unlink($temp);
            }
        }
        $secret = trim((string) @file_get_contents($path));
        if (strlen($secret) < 64) {
            throw new RuntimeException("Cannot read the chat secret in {$path}");
        }

        return $this->secret = $secret;
    }

    private static function base64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}

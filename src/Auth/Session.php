<?php

declare(strict_types=1);

namespace BroChat\Auth;

/**
 * Session storage, flash messages and the CSRF token.
 *
 * A Session built with `new Session()` is a plain in-memory array, which
 * is what the tests use. `Session::startNative()` binds it to PHP's
 * own session instead.
 */
final class Session
{
    /** @var array<string, mixed> */
    private array $data = [];
    private bool $native = false;

    public static function startNative(string $savePath, int $lifetimeSeconds, bool $secure): self
    {
        if (!is_dir($savePath)) {
            mkdir($savePath, 0700, true);
        }

        // Use our own directory and our own garbage collection. Debian's
        // cron-based session cleaner only looks at the system directory and
        // would otherwise delete sessions after php.ini's default 24 minutes.
        session_save_path($savePath);
        ini_set('session.gc_maxlifetime', (string) $lifetimeSeconds);
        ini_set('session.gc_probability', '1');
        ini_set('session.gc_divisor', '100');
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        session_name('brochat');
        session_set_cookie_params([
            'lifetime' => $lifetimeSeconds,
            'path' => '/',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();

        $session = new self();
        $session->data = &$_SESSION;
        $session->native = true;

        return $session;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->data[$key] ?? $default;
    }

    public function set(string $key, mixed $value): void
    {
        $this->data[$key] = $value;
    }

    public function remove(string $key): void
    {
        unset($this->data[$key]);
    }

    /**
     * Issue a new session ID. Call when the user logs in or out, to defeat session fixation.
     */
    public function regenerate(): void
    {
        if ($this->native && session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        $this->remove('csrf_token');
    }

    public function clear(): void
    {
        foreach (array_keys($this->data) as $key) {
            unset($this->data[$key]);
        }
    }

    public function csrfToken(): string
    {
        $token = $this->get('csrf_token');
        if (!is_string($token)) {
            $token = bin2hex(random_bytes(32));
            $this->set('csrf_token', $token);
        }

        return $token;
    }

    public function isValidCsrfToken(mixed $token): bool
    {
        $expected = $this->get('csrf_token');

        return is_string($expected) && is_string($token) && hash_equals($expected, $token);
    }

    public function flash(string $type, string $message): void
    {
        /** @var list<array{type: string, message: string}> $messages */
        $messages = $this->get('flash', []);
        $messages[] = ['type' => $type, 'message' => $message];
        $this->set('flash', $messages);
    }

    /**
     * Return and forget the pending flash messages.
     *
     * @return list<array{type: string, message: string}>
     */
    public function takeFlashes(): array
    {
        /** @var list<array{type: string, message: string}> $messages */
        $messages = $this->get('flash', []);
        $this->remove('flash');

        return $messages;
    }
}

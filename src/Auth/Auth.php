<?php

declare(strict_types=1);

namespace BroChat\Auth;

use BroChat\Model\User;
use BroChat\Repository\UserRepository;

final class Auth
{
    private ?User $user = null;
    private bool $loaded = false;

    public function __construct(
        private readonly Session $session,
        private readonly UserRepository $users,
        private readonly LoginThrottle $throttle,
    ) {}

    /**
     * The logged-in author, or null. A session ends on its next request if the
     * account was switched off or its password changed since it logged in.
     */
    public function user(): ?User
    {
        if (!$this->loaded) {
            $this->loaded = true;
            $id = $this->session->get('user_id');
            $user = is_int($id) ? $this->users->find($id) : null;
            $stale = $user !== null && $this->session->get('session_epoch') !== $user->sessionEpoch;
            if ($user !== null && (!$user->isActive || $stale)) {
                $this->logout();
                $user = null;
            }
            $this->user = $user;
        }

        return $this->user;
    }

    public function attempt(string $username, string $password, string $ip): LoginResult
    {
        if ($this->throttle->isLocked($ip, $username)) {
            return LoginResult::Throttled;
        }

        $user = $this->users->verifyCredentials($username, $password);
        if ($user === null) {
            $this->throttle->recordFailure($ip, $username);

            return LoginResult::Failed;
        }

        $this->throttle->clear($ip, $username);
        $this->login($user);

        return LoginResult::Success;
    }

    public function login(User $user): void
    {
        $this->session->regenerate();
        $this->session->set('user_id', $user->id);
        $this->session->set('session_epoch', $user->sessionEpoch);
        $this->users->recordLogin($user->id);
        $this->user = $user;
        $this->loaded = true;
    }

    public function logout(): void
    {
        $this->session->clear();
        $this->session->regenerate();
        $this->user = null;
        $this->loaded = true;
    }
}

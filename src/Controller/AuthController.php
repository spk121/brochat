<?php

declare(strict_types=1);

namespace BroChat\Controller;

use BroChat\Auth\Auth;
use BroChat\Auth\LoginResult;
use BroChat\Auth\Session;
use BroChat\Http\HttpException;
use BroChat\Http\Request;
use BroChat\Http\Response;
use BroChat\Repository\TokenRepository;
use BroChat\Repository\UserRepository;
use BroChat\View;

/**
 * Logging in and out, accepting an invite, and using a password-reset link.
 */
final class AuthController extends Controller
{
    public function __construct(
        View $view,
        Session $session,
        Auth $auth,
        private readonly UserRepository $users,
        private readonly TokenRepository $tokens,
    ) {
        parent::__construct($view, $session, $auth);
    }

    /**
     * @param array<string, string> $params
     */
    public function loginForm(Request $request, array $params): Response
    {
        if ($this->auth->user() !== null) {
            return $this->redirect('/');
        }

        return $this->loginPage($request->query('next'));
    }

    /**
     * @param array<string, string> $params
     */
    public function login(Request $request, array $params): Response
    {
        $username = trim($request->input('username'));
        $next = $request->input('next');

        $result = $this->auth->attempt($username, $request->input('password'), $request->clientIp());

        return match ($result) {
            LoginResult::Success => $this->redirect(self::safeNext($next)),
            LoginResult::Failed => $this->loginPage($next, $username, 'Wrong username or password.', 401),
            LoginResult::Throttled => $this->loginPage($next, $username, 'Too many failed attempts. Wait 15 minutes and try again.', 429),
        };
    }

    /**
     * @param array<string, string> $params
     */
    public function logout(Request $request, array $params): Response
    {
        $this->auth->logout();

        return $this->redirect('/', 'Logged out.');
    }

    /**
     * @param array<string, string> $params
     */
    public function joinForm(Request $request, array $params): Response
    {
        $invite = $this->tokens->findValidInvite($params['token']) ?? throw self::deadLink();

        return $this->page('join', ['invite' => $invite, 'username' => '', 'displayName' => '', 'errors' => []], 'Join');
    }

    /**
     * @param array<string, string> $params
     */
    public function join(Request $request, array $params): Response
    {
        $invite = $this->tokens->findValidInvite($params['token']) ?? throw self::deadLink();
        $username = trim($request->input('username'));
        $displayName = trim($request->input('display_name'));

        $errors = $this->users->validateNewAccount(
            $username,
            $displayName,
            $request->input('password'),
            $request->input('password_confirm'),
        );
        if ($errors !== []) {
            return $this->page('join', [
                'invite' => $invite,
                'username' => $username,
                'displayName' => $displayName,
                'errors' => $errors,
            ], 'Join', 422);
        }

        $user = $this->users->create($username, $displayName, $request->input('password'), $invite->createdBy);
        $this->tokens->markInviteUsed($invite->id, $user->id);
        $this->auth->login($user);

        return $this->redirect('/write', "Welcome, {$user->displayName}! Write your first post.");
    }

    /**
     * @param array<string, string> $params
     */
    public function resetForm(Request $request, array $params): Response
    {
        $reset = $this->tokens->findValidPasswordReset($params['token']) ?? throw self::deadLink();
        $user = $this->users->find($reset['user_id']) ?? throw self::deadLink();

        return $this->page('reset', ['resetUser' => $user, 'errors' => []], 'Choose a new password');
    }

    /**
     * @param array<string, string> $params
     */
    public function reset(Request $request, array $params): Response
    {
        $reset = $this->tokens->findValidPasswordReset($params['token']) ?? throw self::deadLink();
        $user = $this->users->find($reset['user_id']) ?? throw self::deadLink();

        $password = $request->input('password');
        $errors = UserRepository::validatePassword($password, $request->input('password_confirm'));
        if ($errors !== []) {
            return $this->page('reset', ['resetUser' => $user, 'errors' => $errors], 'Choose a new password', 422);
        }

        $this->users->setPassword($user->id, $password);
        $this->tokens->markPasswordResetUsed($reset['id']);
        if (!$user->isActive) {
            return $this->redirect('/', 'Password changed, but this account is switched off. Ask another author to turn it back on.');
        }
        $this->auth->login($user);

        return $this->redirect('/', 'Password changed.');
    }

    private function loginPage(string $next, string $username = '', string $error = '', int $status = 200): Response
    {
        return $this->page('login', [
            'next' => self::safeNext($next),
            'username' => $username,
            'error' => $error,
        ], 'Log in', $status);
    }

    /**
     * Only follow redirects to paths on this site, never to another host.
     */
    private static function safeNext(string $next): string
    {
        return preg_match('#^/(?![/\\\\])#', $next) === 1 ? $next : '/';
    }

    private static function deadLink(): HttpException
    {
        return HttpException::notFound('That link has expired or has already been used. Ask a friend for a new one.');
    }
}

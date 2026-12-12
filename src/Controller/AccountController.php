<?php

declare(strict_types=1);

namespace BroChat\Controller;

use BroChat\Auth\Auth;
use BroChat\Auth\Session;
use BroChat\Http\Request;
use BroChat\Http\Response;
use BroChat\Repository\UserRepository;
use BroChat\View;

/**
 * The logged-in author's own profile and password.
 */
final class AccountController extends Controller
{
    public function __construct(
        View $view,
        Session $session,
        Auth $auth,
        private readonly UserRepository $users,
    ) {
        parent::__construct($view, $session, $auth);
    }

    /**
     * @param array<string, string> $params
     */
    public function edit(Request $request, array $params): Response
    {
        $user = $this->requireUser();

        return $this->form($user->displayName, $user->bio);
    }

    /**
     * @param array<string, string> $params
     */
    public function updateProfile(Request $request, array $params): Response
    {
        $user = $this->requireUser();
        $displayName = trim($request->input('display_name'));
        $bio = trim($request->input('bio'));

        $errors = [];
        if ($displayName === '' || mb_strlen($displayName) > 50) {
            $errors[] = 'Display name must be 1–50 characters.';
        }
        if (mb_strlen($bio) > 500) {
            $errors[] = 'Keep the bio under 500 characters.';
        }
        if ($errors !== []) {
            return $this->form($displayName, $bio, $errors);
        }

        $this->users->updateProfile($user->id, $displayName, $bio);

        return $this->redirect('/account', 'Profile saved.');
    }

    /**
     * @param array<string, string> $params
     */
    public function changePassword(Request $request, array $params): Response
    {
        $user = $this->requireUser();
        $password = $request->input('password');

        $errors = UserRepository::validatePassword($password, $request->input('password_confirm'));
        if ($this->users->verifyCredentials($user->username, $request->input('current_password')) === null) {
            array_unshift($errors, 'Your current password was wrong.');
        }
        if ($errors !== []) {
            return $this->form($user->displayName, $user->bio, passwordErrors: $errors);
        }

        $this->users->setPassword($user->id, $password);
        // That logged out every session; log this one back in under the new password.
        $this->auth->login($this->users->find($user->id) ?? $user);

        return $this->redirect('/account', 'Password changed.');
    }

    /**
     * @param list<string> $errors
     * @param list<string> $passwordErrors
     */
    private function form(string $displayName, string $bio, array $errors = [], array $passwordErrors = []): Response
    {
        return $this->page('account', [
            'displayName' => $displayName,
            'bio' => $bio,
            'errors' => $errors,
            'passwordErrors' => $passwordErrors,
        ], 'Your account', $errors === [] && $passwordErrors === [] ? 200 : 422);
    }
}

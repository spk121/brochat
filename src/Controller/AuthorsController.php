<?php

declare(strict_types=1);

namespace BroChat\Controller;

use BroChat\Auth\Auth;
use BroChat\Auth\Session;
use BroChat\Config;
use BroChat\Http\HttpException;
use BroChat\Http\Request;
use BroChat\Http\Response;
use BroChat\Model\User;
use BroChat\Repository\TokenRepository;
use BroChat\Repository\UserRepository;
use BroChat\View;

/**
 * Cooperative management of who can post. Every author is trusted equally:
 * any of them can invite a friend, switch an account off or on, or make a
 * password-reset link for someone who is locked out.
 */
final class AuthorsController extends Controller
{
    public function __construct(
        View $view,
        Session $session,
        Auth $auth,
        private readonly UserRepository $users,
        private readonly TokenRepository $tokens,
        private readonly Config $config,
    ) {
        parent::__construct($view, $session, $auth);
    }

    /**
     * @param array<string, string> $params
     */
    public function index(Request $request, array $params): Response
    {
        $this->requireUser();
        $newLink = $this->session->get('new_link');
        $this->session->remove('new_link');

        return $this->page('authors', [
            'authors' => $this->users->all(),
            'invites' => $this->tokens->pendingInvites(),
            'newLink' => is_array($newLink) ? $newLink : null,
            'inviteDays' => TokenRepository::INVITE_DAYS,
        ], 'Authors');
    }

    /**
     * @param array<string, string> $params
     */
    public function invite(Request $request, array $params): Response
    {
        $user = $this->requireUser();
        $note = mb_substr(trim($request->input('note')), 0, 100);
        $token = $this->tokens->createInvite($user->id, $note);

        return $this->showLink('Invite link', "/join/{$token}", 'Send this to your friend. It works once, for ' . TokenRepository::INVITE_DAYS . ' days.');
    }

    /**
     * @param array<string, string> $params
     */
    public function revokeInvite(Request $request, array $params): Response
    {
        $this->requireUser();
        $this->tokens->revokeInvite((int) $params['id']);

        return $this->redirect('/authors', 'Invite cancelled.');
    }

    /**
     * @param array<string, string> $params
     */
    public function deactivate(Request $request, array $params): Response
    {
        $user = $this->requireUser();
        $author = $this->findAuthor($params['username']);
        if ($author->id === $user->id) {
            throw new HttpException(400, 'You can’t switch off your own account. Ask another author.');
        }
        $this->users->setActive($author->id, false);

        return $this->redirect('/authors', "{$author->displayName} can no longer log in or post. Their posts stay up.");
    }

    /**
     * @param array<string, string> $params
     */
    public function activate(Request $request, array $params): Response
    {
        $this->requireUser();
        $author = $this->findAuthor($params['username']);
        $this->users->setActive($author->id, true);

        return $this->redirect('/authors', "{$author->displayName} can log in again.");
    }

    /**
     * @param array<string, string> $params
     */
    public function resetLink(Request $request, array $params): Response
    {
        $user = $this->requireUser();
        $author = $this->findAuthor($params['username']);
        $token = $this->tokens->createPasswordReset($author->id, $user->id);

        return $this->showLink(
            "Password link for {$author->displayName}",
            "/reset/{$token}",
            'Send this to them. It lets them choose a new password, works once, and expires in ' . TokenRepository::RESET_HOURS . ' hours.',
        );
    }

    private function findAuthor(string $username): User
    {
        return $this->users->findByUsername($username) ?? throw HttpException::notFound('No such author.');
    }

    /**
     * Show a freshly made secret link once, on the next page load.
     */
    private function showLink(string $label, string $path, string $hint): Response
    {
        $this->session->set('new_link', [
            'label' => $label,
            'url' => $this->config->baseUrl . $path,
            'hint' => $hint,
        ]);

        return $this->redirect('/authors');
    }
}

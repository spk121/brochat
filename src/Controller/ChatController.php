<?php

declare(strict_types=1);

namespace BroChat\Controller;

use BroChat\Auth\Auth;
use BroChat\Auth\Session;
use BroChat\Chat\ChatTicket;
use BroChat\Http\Request;
use BroChat\Http\Response;
use BroChat\Repository\ChatRepository;
use BroChat\View;

/**
 * The authors' chat room. The page works on its own, as a form and a list
 * that refreshes on reload; app.js upgrades it to a live WebSocket chat.
 */
final class ChatController extends Controller
{
    private const int HISTORY = 50;

    public function __construct(
        View $view,
        Session $session,
        Auth $auth,
        private readonly ChatRepository $messages,
        private readonly ChatTicket $tickets,
    ) {
        parent::__construct($view, $session, $auth);
    }

    /**
     * @param array<string, string> $params
     */
    public function index(Request $request, array $params): Response
    {
        $this->requireUser();

        return $this->room();
    }

    /**
     * The no-JavaScript way to talk.
     *
     * @param array<string, string> $params
     */
    public function say(Request $request, array $params): Response
    {
        $user = $this->requireUser();
        $text = $request->input('text');

        $refusal = $this->messages->refusal($user->id, $text);
        if ($refusal !== null) {
            return $this->room($text, [$refusal]);
        }
        $this->messages->add($user->id, $text);

        return $this->redirect('/chat#latest');
    }

    /**
     * A fresh ticket for app.js to (re)connect with.
     *
     * @param array<string, string> $params
     */
    public function ticket(Request $request, array $params): Response
    {
        $user = $this->auth->user();
        if ($user === null) {
            return self::json(['error' => 'Log in first.'], 401);
        }

        return self::json(['ticket' => $this->tickets->issue($user, time())]);
    }

    /**
     * @param list<string> $errors
     */
    private function room(string $text = '', array $errors = []): Response
    {
        $user = $this->requireUser();
        $response = $this->page('chat', [
            'messages' => $this->messages->recent(self::HISTORY),
            'text' => $text,
            'errors' => $errors,
            'maxLength' => ChatRepository::MAX_LENGTH,
            'socketUrl' => $this->view->config->chatSocketUrl(),
            'ticket' => $this->tickets->issue($user, time()),
        ], 'Chat', $errors === [] ? 200 : 422);

        // The page carries a ticket; keep it out of caches and the back-forward cache.
        return $response->withHeader('Cache-Control', 'no-store');
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function json(array $data, int $status = 200): Response
    {
        return new Response((string) json_encode($data), $status, [
            'Content-Type' => 'application/json',
            'Cache-Control' => 'no-store',
        ]);
    }
}

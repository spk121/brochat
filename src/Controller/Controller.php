<?php

declare(strict_types=1);

namespace BroChat\Controller;

use BroChat\Auth\Auth;
use BroChat\Auth\Session;
use BroChat\Http\HttpException;
use BroChat\Http\Response;
use BroChat\Model\User;
use BroChat\View;

abstract class Controller
{
    public function __construct(
        protected readonly View $view,
        protected readonly Session $session,
        protected readonly Auth $auth,
    ) {}

    /**
     * @param array<string, mixed> $vars
     */
    protected function page(string $template, array $vars = [], string $title = '', int $status = 200): Response
    {
        return new Response($this->view->page($template, $vars, $title), $status);
    }

    protected function redirect(string $location, ?string $success = null): Response
    {
        if ($success !== null) {
            $this->session->flash('success', $success);
        }

        return Response::redirect($location);
    }

    /**
     * The logged-in author. Anyone else is sent to the login page (see App::handle).
     */
    protected function requireUser(): User
    {
        return $this->auth->user() ?? throw new HttpException(401, 'Log in first.');
    }
}

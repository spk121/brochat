<?php

declare(strict_types=1);

namespace BroChat;

use BroChat\Auth\Auth;
use BroChat\Auth\LoginThrottle;
use BroChat\Auth\Session;
use BroChat\Chat\ChatTicket;
use BroChat\Content\PhotoProcessor;
use BroChat\Content\PostFormatter;
use BroChat\Controller\AccountController;
use BroChat\Controller\AuthController;
use BroChat\Controller\AuthorsController;
use BroChat\Controller\ChatController;
use BroChat\Controller\FeedController;
use BroChat\Controller\MusicController;
use BroChat\Controller\PostController;
use BroChat\Http\HttpException;
use BroChat\Http\Request;
use BroChat\Http\Response;
use BroChat\Http\Router;
use BroChat\Repository\ChatRepository;
use BroChat\Repository\MusicRepository;
use BroChat\Repository\PostRepository;
use BroChat\Repository\TokenRepository;
use BroChat\Repository\UserRepository;
use Throwable;

/**
 * Wires the services together and turns a Request into a Response.
 */
final class App
{
    private const string CONTENT_SECURITY_POLICY = "default-src 'self'; img-src 'self' data: blob:; "
        . "connect-src 'self' %s; object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'";

    public readonly UserRepository $users;
    public readonly PostRepository $posts;
    public readonly TokenRepository $tokens;
    public readonly PhotoProcessor $photos;
    public readonly ChatRepository $chat;
    public readonly ChatTicket $chatTickets;
    public readonly MusicRepository $music;
    public readonly PostFormatter $formatter;

    /** @var Router<array{class-string, string}> */
    private readonly Router $router;

    public function __construct(
        public readonly Config $config,
        public readonly Database $db,
        private readonly string $rootDir,
    ) {
        $this->users = new UserRepository($db);
        $this->posts = new PostRepository($db);
        $this->tokens = new TokenRepository($db);
        $this->photos = new PhotoProcessor($config->mediaDir);
        $this->chat = new ChatRepository($db);
        $this->chatTickets = new ChatTicket($config->dataDir);
        $this->music = new MusicRepository($db);
        $this->formatter = new PostFormatter(
            fn(string $name): ?string => $this->users->findByUsername($name)?->username,
        );
        $this->router = self::routes();
    }

    /**
     * @return Router<array{class-string, string}>
     */
    private static function routes(): Router
    {
        /** @var Router<array{class-string, string}> $r */
        $r = new Router();

        $r->get('/', [FeedController::class, 'index']);
        $r->get('/tag/{tag}', [FeedController::class, 'tag']);
        $r->get('/author/{username}', [FeedController::class, 'author']);
        $r->get('/feed.xml', [FeedController::class, 'atom']);

        $r->get('/write', [PostController::class, 'create']);
        $r->post('/write', [PostController::class, 'store']);
        $r->get('/post/{slug}', [PostController::class, 'show']);
        $r->get('/post/{slug}/edit', [PostController::class, 'edit']);
        $r->post('/post/{slug}/edit', [PostController::class, 'update']);
        $r->post('/post/{slug}/delete', [PostController::class, 'delete']);

        $r->get('/login', [AuthController::class, 'loginForm']);
        $r->post('/login', [AuthController::class, 'login']);
        $r->post('/logout', [AuthController::class, 'logout']);
        $r->get('/join/{token}', [AuthController::class, 'joinForm']);
        $r->post('/join/{token}', [AuthController::class, 'join']);
        $r->get('/reset/{token}', [AuthController::class, 'resetForm']);
        $r->post('/reset/{token}', [AuthController::class, 'reset']);

        $r->get('/account', [AccountController::class, 'edit']);
        $r->post('/account', [AccountController::class, 'updateProfile']);
        $r->post('/account/password', [AccountController::class, 'changePassword']);

        $r->get('/authors', [AuthorsController::class, 'index']);
        $r->post('/authors/invite', [AuthorsController::class, 'invite']);
        $r->post('/invites/{id}/revoke', [AuthorsController::class, 'revokeInvite']);
        $r->post('/authors/{username}/deactivate', [AuthorsController::class, 'deactivate']);
        $r->post('/authors/{username}/activate', [AuthorsController::class, 'activate']);
        $r->post('/authors/{username}/reset-link', [AuthorsController::class, 'resetLink']);

        $r->get('/music', [MusicController::class, 'index']);
        $r->get('/music/album/{id}', [MusicController::class, 'album']);
        $r->get('/music/track/{id}', [MusicController::class, 'file']);
        $r->get('/music/cover/{id}', [MusicController::class, 'cover']);

        $r->get('/chat', [ChatController::class, 'index']);
        $r->post('/chat', [ChatController::class, 'say']);
        $r->get('/chat/ticket', [ChatController::class, 'ticket']);

        return $r;
    }

    public function handle(Request $request, Session $session): Response
    {
        $auth = new Auth($session, $this->users, new LoginThrottle($this->db));

        try {
            $response = $this->dispatch($request, $session, $auth);
        } catch (HttpException $e) {
            $response = $e->status === 401 && $request->method === 'GET'
                ? Response::redirect('/login?next=' . rawurlencode($request->path))
                : $this->errorPage($session, $auth, $e->status, $e->getMessage());
        } catch (Throwable $e) {
            error_log((string) $e);
            $message = $this->config->debug ? (string) $e : 'Something broke. It has been logged.';
            $response = $this->errorPage($session, $auth, 500, $message);
        }

        return $response
            ->withHeader('Content-Security-Policy', $this->contentSecurityPolicy())
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Referrer-Policy', 'same-origin')
            ->withHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
    }

    private function dispatch(Request $request, Session $session, Auth $auth): Response
    {
        if ($request->exceededPostMaxSize()) {
            throw new HttpException(413, 'That upload was larger than the server accepts. Try fewer or smaller photos.');
        }
        if ($request->method === 'POST' && !$session->isValidCsrfToken($request->post['_csrf'] ?? null)) {
            throw new HttpException(400, 'Your form expired. Go back, reload the page and try again.');
        }

        [[$class, $method], $params] = $this->router->match($request->method, $request->path);
        $view = $this->view($session, $auth);

        $controller = match ($class) {
            FeedController::class => new FeedController($view, $this->posts, $this->users),
            PostController::class => new PostController(
                $view,
                $session,
                $auth,
                $this->posts,
                $this->photos,
                $this->config,
            ),
            AuthController::class => new AuthController($view, $session, $auth, $this->users, $this->tokens, $this->db),
            AccountController::class => new AccountController($view, $session, $auth, $this->users),
            AuthorsController::class => new AuthorsController($view, $session, $auth, $this->users, $this->tokens, $this->config),
            ChatController::class => new ChatController($view, $session, $auth, $this->chat, $this->chatTickets),
            MusicController::class => new MusicController($view, $session, $auth, $this->music, $this->config),
            default => throw new \LogicException("Unknown controller {$class}"),
        };

        return $controller->{$method}($request, $params);
    }

    /**
     * The chat socket may live on another origin (another port in development),
     * and older browsers don't count ws:/wss: as 'self', so name it explicitly.
     */
    private function contentSecurityPolicy(): string
    {
        $parts = parse_url($this->config->chatSocketUrl());
        $origin = isset($parts['scheme'], $parts['host'])
            ? $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '')
            : '';

        return sprintf(self::CONTENT_SECURITY_POLICY, $origin);
    }

    private function view(Session $session, Auth $auth): View
    {
        return new View($this->rootDir . '/templates', $this->config, $session, $this->formatter, $auth->user());
    }

    private function errorPage(Session $session, Auth $auth, int $status, string $message): Response
    {
        $title = $status === 404 ? 'Not found' : 'Error';
        $body = $this->view($session, $auth)->page('error', ['status' => $status, 'message' => $message], $title);

        return new Response($body, $status);
    }
}

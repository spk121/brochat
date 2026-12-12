<?php

declare(strict_types=1);

namespace BroChat\Tests\Integration;

use BroChat\App;
use BroChat\Auth\Session;
use BroChat\Config;
use BroChat\Database;
use BroChat\Http\Request;
use BroChat\Http\Response;
use BroChat\Migrator;
use BroChat\Model\User;
use BroChat\Tests\TempDirectory;
use PHPUnit\Framework\TestCase;

/**
 * Runs requests through the whole application against an in-memory database.
 */
abstract class AppTestCase extends TestCase
{
    use TempDirectory;

    protected App $app;
    protected Session $session;

    protected function setUp(): void
    {
        $root = dirname(__DIR__, 2);
        $db = Database::inMemory();
        (new Migrator($db, $root . '/migrations'))->migrate();

        $config = new Config(
            siteTitle: 'Test Chat',
            baseUrl: 'https://bro.example',
            dataDir: $this->makeTempDirectory(),
            mediaDir: $this->makeTempDirectory(),
        );
        $this->app = new App($config, $db, $root);
        $this->session = new Session();
    }

    protected function get(string $uri): Response
    {
        $path = (string) parse_url($uri, PHP_URL_PATH);
        parse_str((string) parse_url($uri, PHP_URL_QUERY), $query);

        /** @var array<string, mixed> $query */
        return $this->app->handle(new Request('GET', $path, $query, server: ['REMOTE_ADDR' => '192.0.2.1']), $this->session);
    }

    /**
     * Submit a form. The CSRF token is added unless $withCsrf is false.
     *
     * @param array<string, mixed> $data
     */
    protected function post(string $path, array $data = [], bool $withCsrf = true): Response
    {
        if ($withCsrf) {
            $data['_csrf'] = $this->session->csrfToken();
        }

        return $this->app->handle(
            new Request('POST', $path, post: $data, server: ['REMOTE_ADDR' => '192.0.2.1', 'CONTENT_LENGTH' => '1']),
            $this->session,
        );
    }

    protected function createAuthor(string $username = 'mike', string $password = 'correct horse'): User
    {
        return $this->app->users->create($username, ucfirst($username), $password);
    }

    protected function loginAs(User $user, string $password = 'correct horse'): void
    {
        $response = $this->post('/login', ['username' => $user->username, 'password' => $password]);
        self::assertSame(303, $response->status, 'Login failed');
    }

    protected function logout(): void
    {
        $this->post('/logout');
    }

    protected static function assertRedirect(Response $response, string $location): void
    {
        self::assertSame(303, $response->status, 'Expected a redirect, got: ' . strip_tags($response->body));
        self::assertSame($location, $response->headers['Location'] ?? null);
    }

    protected function followFlash(): string
    {
        return implode(' ', array_column($this->session->takeFlashes(), 'message'));
    }
}

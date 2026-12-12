<?php

declare(strict_types=1);

namespace BroChat\Tests\Unit;

use BroChat\Http\HttpException;
use BroChat\Http\Router;
use PHPUnit\Framework\TestCase;

final class RouterTest extends TestCase
{
    /** @var Router<string> */
    private Router $router;

    protected function setUp(): void
    {
        $this->router = new Router();
        $this->router->get('/', 'home');
        $this->router->get('/post/{slug}', 'show');
        $this->router->post('/post/{slug}/edit', 'update');
        $this->router->get('/feed.xml', 'feed');
    }

    public function testMatchesAndDecodesParameters(): void
    {
        self::assertSame(['show', ['slug' => 'caf é']], $this->router->match('GET', '/post/caf%20%C3%A9'));
        self::assertSame(['update', ['slug' => 'x']], $this->router->match('POST', '/post/x/edit'));
    }

    public function testHeadIsTreatedAsGet(): void
    {
        self::assertSame(['home', []], $this->router->match('HEAD', '/'));
    }

    public function testDotIsLiteral(): void
    {
        $this->expectExceptionObject(new HttpException(404));
        $this->router->match('GET', '/feedxxml');
    }

    public function testUnknownPathIs404(): void
    {
        try {
            $this->router->match('GET', '/post/a/b');
            self::fail('Expected an exception');
        } catch (HttpException $e) {
            self::assertSame(404, $e->status);
        }
    }

    public function testWrongMethodIs405(): void
    {
        try {
            $this->router->match('POST', '/post/x');
            self::fail('Expected an exception');
        } catch (HttpException $e) {
            self::assertSame(405, $e->status);
        }
    }
}

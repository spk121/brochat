<?php

declare(strict_types=1);

namespace BroChat\Http;

/**
 * Maps "METHOD /path/{param}" routes to handlers.
 *
 * @template THandler
 */
final class Router
{
    /** @var list<array{method: string, regex: string, handler: THandler}> */
    private array $routes = [];

    /**
     * @param THandler $handler
     */
    public function get(string $pattern, mixed $handler): void
    {
        $this->add('GET', $pattern, $handler);
    }

    /**
     * @param THandler $handler
     */
    public function post(string $pattern, mixed $handler): void
    {
        $this->add('POST', $pattern, $handler);
    }

    /**
     * @param THandler $handler
     */
    public function add(string $method, string $pattern, mixed $handler): void
    {
        $regex = preg_replace_callback(
            '/\{(\w+)\}/',
            static fn(array $m): string => "(?<{$m[1]}>[^/]+)",
            str_replace('.', '\.', $pattern),
        );
        $this->routes[] = ['method' => $method, 'regex' => "#^{$regex}$#", 'handler' => $handler];
    }

    /**
     * @return array{THandler, array<string, string>}
     * @throws HttpException 404 if no route matches, 405 if only the method is wrong
     */
    public function match(string $method, string $path): array
    {
        // HEAD is answered like GET; the web server drops the body.
        $method = $method === 'HEAD' ? 'GET' : $method;
        $pathMatched = false;

        foreach ($this->routes as $route) {
            if (preg_match($route['regex'], $path, $matches) !== 1) {
                continue;
            }
            $pathMatched = true;
            if ($route['method'] !== $method) {
                continue;
            }
            $params = array_map(rawurldecode(...), array_filter($matches, is_string(...), ARRAY_FILTER_USE_KEY));

            return [$route['handler'], $params];
        }

        throw new HttpException($pathMatched ? 405 : 404);
    }
}

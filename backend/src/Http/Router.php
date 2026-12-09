<?php

declare(strict_types=1);

namespace App\Http;

final class Router
{
    /** @var array<string, array<string, callable(Request): void>> */
    private array $routes = [];

    public function get(string $path, callable $handler): void
    {
        $this->add('GET', $path, $handler);
    }

    public function post(string $path, callable $handler): void
    {
        $this->add('POST', $path, $handler);
    }

    public function add(string $method, string $path, callable $handler): void
    {
        $this->routes[$path][strtoupper($method)] = $handler;
    }

    public function dispatch(Request $request): void
    {
        $methods = $this->routes[$request->path] ?? null;
        if ($methods === null) {
            throw new ApiException(404, 'NOT_FOUND', 'The requested endpoint does not exist.');
        }

        $handler = $methods[$request->method] ?? null;
        if ($handler === null) {
            throw new ApiException(405, 'METHOD_NOT_ALLOWED', 'This HTTP method is not allowed for the endpoint.');
        }

        $handler($request);
    }
}

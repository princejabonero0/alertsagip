<?php

namespace SagipAlert\Core;

use Closure;

final class Router
{
    /** @var array<string,array<string,Closure>> */
    private array $routes = [];

    public function get(string $path, Closure $handler): void
    {
        $this->add('GET', $path, $handler);
    }

    public function post(string $path, Closure $handler): void
    {
        $this->add('POST', $path, $handler);
    }

    public function put(string $path, Closure $handler): void
    {
        $this->add('PUT', $path, $handler);
    }

    public function delete(string $path, Closure $handler): void
    {
        $this->add('DELETE', $path, $handler);
    }

    private function add(string $method, string $path, Closure $handler): void
    {
        $this->routes[$method][$path] = $handler;
    }

    public function dispatch(string $method, string $uri): void
    {
        $path = '/' . trim(parse_url($uri, PHP_URL_PATH) ?: '/', '/');
        if ($path === '//') {
            $path = '/';
        }

        foreach ($this->routes[$method] ?? [] as $route => $handler) {
            $pattern = preg_replace('#\{([a-zA-Z_][a-zA-Z0-9_]*)\}#', '(?P<$1>[A-Za-z0-9-]+)', rtrim($route, '/') ?: '/');
            if (preg_match('#^' . $pattern . '$#', $path, $matches) === 1) {
                $parameters = array_filter($matches, 'is_string', ARRAY_FILTER_USE_KEY);
                $handler($parameters);
                return;
            }
        }

        if (($this->routes['GET'][$path] ?? null) === null && $method !== 'HEAD') {
            Response::json(['error' => 'Route not found'], 404);
        }
    }
}

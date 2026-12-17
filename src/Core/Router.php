<?php

declare(strict_types=1);

namespace Mythos\Core;

final class Router
{
    /** @var list<array{method: string, pattern: string, regex: string, handler: callable, requireAuth: bool}> */
    private array $routes = [];

    public function get(string $pattern, callable $handler, bool $requireAuth = true): void
    {
        $this->add('GET', $pattern, $handler, $requireAuth);
    }

    public function post(string $pattern, callable $handler, bool $requireAuth = true): void
    {
        $this->add('POST', $pattern, $handler, $requireAuth);
    }

    public function put(string $pattern, callable $handler, bool $requireAuth = true): void
    {
        $this->add('PUT', $pattern, $handler, $requireAuth);
    }

    private function add(string $method, string $pattern, callable $handler, bool $requireAuth): void
    {
        $regex = preg_replace('/\{([a-zA-Z_][a-zA-Z0-9_]*)\}/', '(?P<$1>[^/]+)', $pattern);
        $this->routes[] = [
            'method' => strtoupper($method),
            'pattern' => $pattern,
            'regex' => '#^' . $regex . '$#',
            'handler' => $handler,
            'requireAuth' => $requireAuth,
        ];
    }

    public function dispatch(Request $request, Auth $auth, View $view): Response
    {
        foreach ($this->routes as $route) {
            if ($route['method'] !== $request->method()) {
                continue;
            }

            if (preg_match($route['regex'], $request->path(), $matches) !== 1) {
                continue;
            }

            // Server-side authentication guard for every private route
            if ($route['requireAuth'] && !$auth->isAuthenticated()) {
                if ($request->expectsJson() || $request->method() !== 'GET') {
                    return Response::json(['error' => 'Authentication required.'], 401);
                }

                $next = Auth::sanitizeNextPath($request->fullPathWithQuery());
                $target = $next !== '/library'
                    ? '/?next=' . rawurlencode($next)
                    : '/';
                return Response::redirect($target);
            }

            $params = [];
            foreach ($matches as $key => $val) {
                if (is_string($key)) {
                    $params[$key] = $val;
                }
            }

            return ($route['handler'])($request, $params);
        }

        // Unauthenticated visitors hitting unknown routes are sent to the PIN lock screen
        if (!$auth->isAuthenticated()) {
            if ($request->expectsJson()) {
                return Response::json(['error' => 'Not found.'], 404);
            }
            return Response::redirect('/');
        }

        $html = $view->render('errors/404', [
            'pageTitle' => 'Page Not Found',
            'csrfToken' => Csrf::token(),
        ], 'layouts/base');
        return Response::html($html, 404);
    }
}

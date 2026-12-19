<?php

declare(strict_types=1);

namespace Mythos\Core;

final class Router
{
    /** @var list<array{method: string, pattern: string, regex: string, handler: callable, requireAuth: bool, requireCsrf: bool, authMode: string}> */
    private array $routes = [];
    private ?AuditLogger $audit = null;
    private ?MobileAuth $mobileAuth = null;

    public function setAuditLogger(?AuditLogger $audit): void
    {
        $this->audit = $audit;
    }

    public function setMobileAuth(?MobileAuth $mobileAuth): void
    {
        $this->mobileAuth = $mobileAuth;
    }

    public function get(string $pattern, callable $handler, bool $requireAuth = true, string $authMode = 'session'): void
    {
        $this->add('GET', $pattern, $handler, $requireAuth, false, $authMode);
    }

    public function post(string $pattern, callable $handler, bool $requireAuth = true, bool $requireCsrf = true, string $authMode = 'session'): void
    {
        $this->add('POST', $pattern, $handler, $requireAuth, $requireCsrf, $authMode);
    }

    public function put(string $pattern, callable $handler, bool $requireAuth = true, bool $requireCsrf = true, string $authMode = 'session'): void
    {
        $this->add('PUT', $pattern, $handler, $requireAuth, $requireCsrf, $authMode);
    }

    public function patch(string $pattern, callable $handler, bool $requireAuth = true, bool $requireCsrf = true, string $authMode = 'session'): void
    {
        $this->add('PATCH', $pattern, $handler, $requireAuth, $requireCsrf, $authMode);
    }

    public function delete(string $pattern, callable $handler, bool $requireAuth = true, bool $requireCsrf = true, string $authMode = 'session'): void
    {
        $this->add('DELETE', $pattern, $handler, $requireAuth, $requireCsrf, $authMode);
    }

    /**
     * Returns route metadata for diagnostics and security policy tests.
     *
     * @return list<array{method: string, pattern: string, requireAuth: bool, requireCsrf: bool, authMode: string}>
     */
    public function routes(): array
    {
        $out = [];
        foreach ($this->routes as $route) {
            $out[] = [
                'method' => $route['method'],
                'pattern' => $route['pattern'],
                'requireAuth' => $route['requireAuth'],
                'requireCsrf' => $route['requireCsrf'],
                'authMode' => $route['authMode'],
            ];
        }
        return $out;
    }

    private function add(
        string $method,
        string $pattern,
        callable $handler,
        bool $requireAuth,
        bool $requireCsrf,
        string $authMode = 'session'
    ): void {
        $regex = preg_replace('/\{([a-zA-Z_][a-zA-Z0-9_]*)\}/', '(?P<$1>[^/]+)', $pattern);
        $this->routes[] = [
            'method' => strtoupper($method),
            'pattern' => $pattern,
            'regex' => '#^' . $regex . '$#',
            'handler' => $handler,
            'requireAuth' => $requireAuth,
            'requireCsrf' => $requireCsrf,
            'authMode' => $authMode,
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
            if ($route['authMode'] === 'bearer') {
                if ($route['requireAuth']) {
                    $token = $this->mobileAuth?->authenticate($request);
                    if ($token === null) {
                        return Response::json(['error' => 'Authentication required.'], 401)
                            ->withHeader('WWW-Authenticate', 'Bearer realm="Mythos Library"');
                    }
                }
            } else {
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

                // Server-side CSRF guard for state-changing session routes (enabled by default on POST/PUT/PATCH/DELETE)
                if ($route['requireCsrf'] && !Csrf::verify($request->csrfToken())) {
                    $this->audit?->record('security.csrf_mismatch', 'denied', $request->clientIp(), $request->path(), [
                        'method' => $request->method(),
                    ]);
                    if ($request->expectsJson()) {
                        return Response::json(['error' => 'Invalid security token. Please refresh and try again.'], 403);
                    }

                    Flash::set('error', 'Security token mismatch. Please try submitting again.');
                    return Response::redirect($auth->isAuthenticated() ? '/library' : '/');
                }
            }

            $params = [];
            foreach ($matches as $key => $val) {
                if (is_string($key)) {
                    $params[$key] = $val;
                }
            }

            return ($route['handler'])($request, $params);
        }

        // Stateless Mobile API v1 always returns clean JSON 404 without touching browser sessions
        if (str_starts_with($request->path(), '/api/v1/')) {
            return Response::json(['error' => 'Not found.'], 404);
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

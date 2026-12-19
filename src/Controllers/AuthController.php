<?php

declare(strict_types=1);

namespace Mythos\Controllers;

use Mythos\Config\Config;
use Mythos\Core\AuditLogger;
use Mythos\Core\Auth;
use Mythos\Core\Csrf;
use Mythos\Core\Request;
use Mythos\Core\Response;
use Mythos\Core\View;

final class AuthController
{
    private Config $config;
    private Auth $auth;
    private View $view;
    private ?AuditLogger $audit;

    public function __construct(Config $config, Auth $auth, View $view, ?AuditLogger $audit = null)
    {
        $this->config = $config;
        $this->auth = $auth;
        $this->view = $view;
        $this->audit = $audit;
    }

    public function showLockScreen(Request $request): Response
    {
        if ($this->auth->isAuthenticated()) {
            return Response::redirect('/library');
        }

        $next = Auth::sanitizeNextPath($request->query('next'));
        $flashError = $_SESSION['_flash_error'] ?? null;
        unset($_SESSION['_flash_error']);

        $pinConfigured = $this->config->pinHash() !== null;
        $lockedSeconds = $this->auth->remainingLockoutSeconds();

        $lockedParam = (string) ($request->query('locked') ?? '');
        $autoLockReason = match ($lockedParam) {
            'idle' => 'idle',
            '1' => 'switch',
            default => null,
        };

        $html = $this->view->render('auth/lock', [
            'pageTitle' => 'Unlock — Mythos Library',
            'csrfToken' => Csrf::token(),
            'nextPath' => $next,
            'errorMessage' => is_string($flashError) ? $flashError : null,
            'pinConfigured' => $pinConfigured,
            'isProduction' => $this->config->isProduction(),
            'lockedSeconds' => $lockedSeconds,
            'wasAutoLocked' => $autoLockReason !== null,
            'autoLockReason' => $autoLockReason,
        ], 'layouts/auth');

        return Response::html($html);
    }

    public function login(Request $request): Response
    {
        $next = Auth::sanitizeNextPath($request->post('next'));

        if (!Csrf::verify($request->post('_csrf'))) {
            $_SESSION['_flash_error'] = 'Your security token expired. Please try entering your PIN again.';
            return $this->redirectToLock($next);
        }

        // Honeypot trap: real humans never populate this hidden field
        if (trim((string) ($request->post('website_url') ?? '')) !== '') {
            $this->audit?->record('auth.honeypot', 'blocked', $request->clientIp(), '/login');
            $this->auth->attemptLogin('', $request->clientIp());
            return new Response(403, '', ['Cache-Control' => 'no-store']);
        }

        $pin = (string) ($request->post('pin') ?? '');
        $result = $this->auth->attemptLogin($pin, $request->clientIp());

        if ($result['ok'] === true) {
            return Response::redirect($next);
        }

        $reason = $result['reason'] ?? 'invalid_pin';
        if ($reason === 'not_configured') {
            $_SESSION['_flash_error'] = 'Library PIN is not configured yet. Set PIN_HASH_B64 in your environment variables.';
        } elseif ($reason === 'locked') {
            $seconds = (int) ($result['locked_seconds'] ?? 300);
            $_SESSION['_flash_error'] = sprintf(
                'Too many failed attempts. Please wait %s before trying again.',
                $this->formatDuration($seconds)
            );
        } else {
            $remaining = (int) ($result['attempts_until_lock'] ?? 0);
            $_SESSION['_flash_error'] = $remaining > 0
                ? sprintf('Incorrect 6-digit PIN. %d attempt%s left before temporary lockout.', $remaining, $remaining === 1 ? '' : 's')
                : 'Incorrect 6-digit PIN.';
        }

        return $this->redirectToLock($next);
    }

    public function logout(Request $request): Response
    {
        if (($_SESSION['authenticated'] ?? false) !== true) {
            return Response::redirect('/');
        }

        if (!Csrf::verify($request->post('_csrf'))) {
            return Response::redirect('/library');
        }

        $this->audit?->record('auth.logout', 'ok', $request->clientIp());
        $this->auth->lock();
        return Response::redirect('/');
    }

    /**
     * Beacon endpoint called automatically when the owner switches tabs, switches apps,
     * locks the device screen, idles out, or closes the tab. Immediately destroys the DB session.
     */
    public function lockBeacon(Request $request): Response
    {
        if (($_SESSION['authenticated'] ?? false) !== true) {
            return Response::noContent();
        }

        if (!Csrf::verify($request->post('_csrf'))) {
            return Response::json(['error' => 'Invalid CSRF token.'], 403);
        }

        $this->audit?->record('auth.auto_lock', 'ok', $request->clientIp());
        $this->auth->lock();
        return Response::noContent();
    }

    /**
     * Lightweight heartbeat called ONLY while the browser tab is actively visible,
     * keeping long reading sessions alive without triggering the idle fallback timeout.
     */
    public function heartbeat(Request $request): Response
    {
        if (!Csrf::verify($request->header('x-csrf-token') ?? $request->post('_csrf'))) {
            return Response::json(['error' => 'Invalid CSRF token.'], 403);
        }

        $this->auth->touch();
        return Response::json(['ok' => true]);
    }

    private function redirectToLock(string $next): Response
    {
        $url = $next !== '/library'
            ? '/?next=' . rawurlencode($next)
            : '/';
        return Response::redirect($url);
    }

    private function formatDuration(int $seconds): string
    {
        if ($seconds >= 3600) {
            $hours = (int) ceil($seconds / 3600);
            return $hours === 1 ? '1 hour' : "{$hours} hours";
        }
        if ($seconds >= 60) {
            $minutes = (int) ceil($seconds / 60);
            return $minutes === 1 ? '1 minute' : "{$minutes} minutes";
        }
        return "{$seconds} seconds";
    }
}

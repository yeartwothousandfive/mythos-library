<?php

declare(strict_types=1);

namespace Mythos\Controllers;

use Mythos\Config\Config;
use Mythos\Core\Csrf;
use Mythos\Core\Response;
use Mythos\Core\View;

/**
 * Shared utilities for Mythos Library controllers.
 */
abstract class BaseController
{
    /**
     * Parses a strictly positive integer route parameter without PHP_INT_MAX overflow clamping.
     */
    protected function parseId(?string $raw): ?int
    {
        if ($raw === null || preg_match('/^[1-9]\d{0,17}$/', $raw) !== 1) {
            return null;
        }
        $id = (int) $raw;
        return $id > 0 ? $id : null;
    }

    /**
     * Parses a 1-based page query parameter safely.
     */
    protected function parsePage(?string $raw): int
    {
        if ($raw === null || preg_match('/^[1-9]\d{0,5}$/', trim($raw)) !== 1) {
            return 1;
        }
        return max(1, (int) trim($raw));
    }

    /**
     * RFC 9110 If-None-Match matching (handles weak tags W/"...", comma lists, and *).
     */
    protected static function matchesIfNoneMatch(?string $header, string $etag): bool
    {
        if ($header === null || trim($header) === '') {
            return false;
        }
        $cleanEtag = trim($etag);
        $stripWeak = static fn (string $v): string => str_starts_with($v, 'W/') ? substr($v, 2) : $v;
        $target = $stripWeak($cleanEtag);

        foreach (explode(',', $header) as $candidate) {
            $item = trim($candidate);
            if ($item === '*' || $item === $cleanEtag || $stripWeak($item) === $target) {
                return true;
            }
        }
        return false;
    }

    /**
     * Renders a standard authenticated 404 Not Found page.
     */
    protected function renderNotFound(View $view, Config $config, string $pageTitle = 'Not Found — Mythos Library'): Response
    {
        $html = $view->render('errors/404', [
            'pageTitle' => $pageTitle,
            'csrfToken' => Csrf::token(),
            'sessionIdleMinutes' => $config->sessionIdleMinutes(),
        ], 'layouts/base');

        return Response::html($html, 404);
    }
}

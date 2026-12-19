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
     * Parses a strictly positive integer route parameter.
     */
    protected function parseId(?string $raw): ?int
    {
        if ($raw === null || preg_match('/^\d+$/', $raw) !== 1) {
            return null;
        }
        $id = (int) $raw;
        return $id > 0 ? $id : null;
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

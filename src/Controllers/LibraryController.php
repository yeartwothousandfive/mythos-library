<?php

declare(strict_types=1);

namespace Mythos\Controllers;

use Mythos\Config\Config;
use Mythos\Core\Csrf;
use Mythos\Core\Request;
use Mythos\Core\Response;
use Mythos\Core\View;
use PDO;

final class LibraryController
{
    private Config $config;
    private PDO $pdo;
    private View $view;

    public function __construct(Config $config, PDO $pdo, View $view)
    {
        $this->config = $config;
        $this->pdo = $pdo;
        $this->view = $view;
    }

    public function index(Request $request): Response
    {
        $bookCount = 0;
        try {
            $stmt = $this->pdo->query('SELECT COUNT(*) FROM `books`');
            if ($stmt !== false) {
                $bookCount = (int) $stmt->fetchColumn();
            }
        } catch (\Throwable) {
            $bookCount = 0;
        }

        $html = $this->view->render('library/index', [
            'pageTitle' => 'Bookshelf — Mythos Library',
            'activeNav' => 'library',
            'csrfToken' => Csrf::token(),
            'sessionIdleMinutes' => $this->config->sessionIdleMinutes(),
            'bookCount' => $bookCount,
        ], 'layouts/base');

        return Response::html($html);
    }

    /**
     * Public minimal health check for Render zero-downtime deploys.
     * Exposes no internal state, version numbers, or secrets.
     */
    public function health(Request $request): Response
    {
        return Response::json(['status' => 'ok'], 200);
    }
}

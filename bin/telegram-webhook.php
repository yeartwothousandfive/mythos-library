#!/usr/bin/env php
<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/autoload.php';

use Mythos\Config\Config;
use Mythos\Services\TelegramBotService;

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This script must be run from the command line.\n");
    exit(1);
}

$action = strtolower(trim((string) ($argv[1] ?? 'status')));
if (in_array($action, ['-h', '--help', 'help'], true)) {
    echo <<<'TXT'
Mythos Library — Telegram Bot Webhook Manager

Usage:
  php bin/telegram-webhook.php status    Show bot identity & active Telegram webhook info
  php bin/telegram-webhook.php register  Register APP_URL/webhook/telegram & bot commands
  php bin/telegram-webhook.php remove    Delete the registered webhook from Telegram

Environment variables:
  TELEGRAM_BOT_TOKEN          Bot token from @BotFather (required)
  TELEGRAM_ALLOWED_USER_ID    Your numeric Telegram user ID (comma-separated for multiple)
  TELEGRAM_WEBHOOK_SECRET     Optional custom secret (auto-derived from APP_KEY if omitted)

TXT;
    exit(0);
}

$config = Config::load(dirname(__DIR__));
$token = $config->telegramBotToken();

if ($token === '') {
    fwrite(STDERR, "[FAIL] TELEGRAM_BOT_TOKEN is not set.\n");
    exit(1);
}

$telegram = new TelegramBotService($token);

try {
    if ($action === 'register') {
        if (!$config->isTelegramConfigured()) {
            fwrite(STDERR, "[FAIL] Set TELEGRAM_BOT_TOKEN, TELEGRAM_ALLOWED_USER_ID, and a strong APP_KEY (or TELEGRAM_WEBHOOK_SECRET).\n");
            exit(1);
        }
        $url = $config->telegramWebhookUrl();
        $secret = $config->telegramWebhookSecret();
        $telegram->setWebhook($url, $secret);
        $telegram->setMyCommands();
        echo "[OK] Registered Telegram webhook: {$url}\n";
        echo "[OK] Synced bot commands (/start, /status, /search, /help).\n";
        exit(0);
    }

    if ($action === 'remove' || $action === 'delete') {
        $telegram->deleteWebhook(false);
        echo "[OK] Removed Telegram webhook.\n";
        exit(0);
    }

    if ($action === 'status') {
        $me = $telegram->getMe();
        $info = $telegram->getWebhookInfo();
        $expected = $config->telegramWebhookUrl();
        $live = (string) ($info['url'] ?? '');

        echo "=== Mythos Library — Telegram Bot Status ===\n";
        echo 'Bot:              @' . ($me['username'] ?? 'unknown') . ' (' . ($me['first_name'] ?? '') . ")\n";
        echo 'Allowed Users:    ' . (count($config->telegramAllowedUserIds()) > 0 ? implode(', ', $config->telegramAllowedUserIds()) : 'NONE (set TELEGRAM_ALLOWED_USER_ID)') . "\n";
        echo "Expected Webhook: {$expected}\n";
        echo 'Live Webhook:     ' . ($live !== '' ? $live : '(not registered)') . "\n";
        echo 'Pending Updates:  ' . (int) ($info['pending_update_count'] ?? 0) . "\n";
        if (!empty($info['last_error_message'])) {
            echo 'Last Error:       ' . (string) $info['last_error_message'] . "\n";
        }
        exit(0);
    }

    fwrite(STDERR, "Unknown action '{$action}'. Use: status | register | remove\n");
    exit(1);
} catch (Throwable $e) {
    fwrite(STDERR, '[FAIL] ' . TelegramBotService::maskToken($e->getMessage(), $token) . "\n");
    exit(1);
}

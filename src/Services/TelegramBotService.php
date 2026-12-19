<?php

declare(strict_types=1);

namespace Mythos\Services;

use Closure;
use RuntimeException;

/**
 * Zero-dependency Telegram Bot API client (plain HTTPS + cURL).
 *
 * Supports webhook management, file downloads (up to Telegram's 20 MB Bot API cap),
 * and HTML replies. Never exposes or logs the raw bot token in error messages.
 */
final class TelegramBotService
{
    public const API_BASE = 'https://api.telegram.org';
    public const MAX_BOT_DOWNLOAD_BYTES = 20971520; // 20 MB Telegram Bot API download limit

    private const TIMEOUT_SECONDS = 15;
    private const DOWNLOAD_TIMEOUT_SECONDS = 45;
    private const MAX_MESSAGE_CHARS = 4000;

    private string $botToken;

    /** @var Closure(string, array<string, mixed>): array{status: int, body: string} */
    private Closure $apiCaller;

    /** @var Closure(string, string, int): int */
    private Closure $fileDownloader;

    /**
     * @param (Closure(string, array<string, mixed>): array{status: int, body: string})|null $apiCaller
     * @param (Closure(string, string, int): int)|null $fileDownloader
     */
    public function __construct(
        string $botToken,
        ?Closure $apiCaller = null,
        ?Closure $fileDownloader = null
    ) {
        $this->botToken = trim($botToken);
        $this->apiCaller = $apiCaller ?? $this->defaultApiCall(...);
        $this->fileDownloader = $fileDownloader ?? $this->defaultDownloadFile(...);
    }

    public function isConfigured(): bool
    {
        return $this->botToken !== '';
    }

    /**
     * Fetches bot identity (`username`, `first_name`, `id`) via getMe.
     *
     * @return array<string, mixed>
     */
    public function getMe(): array
    {
        $result = $this->call('getMe', []);
        return is_array($result) ? $result : [];
    }

    /**
     * Fetches current live webhook status from Telegram via getWebhookInfo.
     *
     * @return array<string, mixed>
     */
    public function getWebhookInfo(): array
    {
        $result = $this->call('getWebhookInfo', []);
        return is_array($result) ? $result : [];
    }

    /**
     * Registers the HTTPS webhook endpoint and secret token with Telegram.
     *
     * @return array<string, mixed>
     */
    public function setWebhook(string $url, string $secretToken): array
    {
        $url = trim($url);
        if (!str_starts_with(strtolower($url), 'https://')) {
            throw new RuntimeException('Telegram requires an HTTPS webhook URL (set APP_URL to https://...).');
        }
        if ($secretToken === '' || preg_match('/^[A-Za-z0-9_-]{1,256}$/', $secretToken) !== 1) {
            throw new RuntimeException('Invalid Telegram webhook secret token format.');
        }

        $result = $this->call('setWebhook', [
            'url' => $url,
            'secret_token' => $secretToken,
            'allowed_updates' => ['message'],
            'drop_pending_updates' => false,
        ]);

        return [
            'ok' => $result === true,
            'url' => $url,
        ];
    }

    /**
     * Removes the active webhook from Telegram.
     */
    public function deleteWebhook(bool $dropPendingUpdates = false): bool
    {
        $result = $this->call('deleteWebhook', [
            'drop_pending_updates' => $dropPendingUpdates,
        ]);
        return $result === true;
    }

    /**
     * Registers convenient slash commands in Telegram's bot command menu.
     */
    public function setMyCommands(): bool
    {
        $result = $this->call('setMyCommands', [
            'commands' => [
                ['command' => 'start', 'description' => 'Show quick-start guide'],
                ['command' => 'status', 'description' => 'Library book count and storage usage'],
                ['command' => 'search', 'description' => 'Search books in your library'],
                ['command' => 'help', 'description' => 'Show supported formats and caption tips'],
            ],
        ]);
        return $result === true;
    }

    /**
     * Sends an HTML-formatted message to a Telegram chat with link previews disabled for privacy.
     */
    public function sendMessage(
        int|string $chatId,
        string $htmlText,
        ?int $replyToMessageId = null
    ): bool {
        $text = trim($htmlText);
        if ($text === '') {
            return false;
        }
        if (mb_strlen($text, 'UTF-8') > self::MAX_MESSAGE_CHARS) {
            $text = mb_substr($text, 0, self::MAX_MESSAGE_CHARS - 3, 'UTF-8') . '...';
        }

        $payload = [
            'chat_id' => $chatId,
            'text' => $text,
            'parse_mode' => 'HTML',
            'link_preview_options' => ['is_disabled' => true],
        ];
        if ($replyToMessageId !== null && $replyToMessageId > 0) {
            $payload['reply_parameters'] = [
                'message_id' => $replyToMessageId,
                'allow_sending_without_reply' => true,
            ];
        }

        try {
            $this->call('sendMessage', $payload);
            return true;
        } catch (\Throwable $e) {
            error_log('[Mythos Telegram sendMessage] ' . self::maskToken($e->getMessage(), $this->botToken));
            return false;
        }
    }

    /**
     * Sends a best-effort chat action indicator (e.g., "upload_document" or "typing").
     */
    public function sendChatAction(int|string $chatId, string $action = 'typing'): bool
    {
        try {
            $this->call('sendChatAction', [
                'chat_id' => $chatId,
                'action' => $action,
            ]);
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Resolves Telegram file metadata (`file_id`, `file_path`, `file_size`) via getFile.
     *
     * @return array{file_id: string, file_path: string, file_size: ?int}
     */
    public function getFile(string $fileId): array
    {
        $fileId = trim($fileId);
        if ($fileId === '') {
            throw new RuntimeException('Missing Telegram file_id.');
        }

        $result = $this->call('getFile', ['file_id' => $fileId]);
        if (!is_array($result) || empty($result['file_path']) || !is_string($result['file_path'])) {
            throw new RuntimeException('Telegram did not return a downloadable file path.');
        }

        $filePath = trim($result['file_path']);
        if (!self::isSafeTelegramFilePath($filePath)) {
            throw new RuntimeException('Telegram returned an invalid file path.');
        }

        return [
            'file_id' => (string) ($result['file_id'] ?? $fileId),
            'file_path' => $filePath,
            'file_size' => isset($result['file_size']) && is_numeric($result['file_size'])
                ? (int) $result['file_size']
                : null,
        ];
    }

    /**
     * Streams a Telegram file to a local temporary path while enforcing a strict byte cap.
     * Returns the exact number of bytes written.
     */
    public function downloadFile(
        string $filePath,
        string $destPath,
        int $maxBytes = self::MAX_BOT_DOWNLOAD_BYTES
    ): int {
        $this->assertConfigured();

        if (!self::isSafeTelegramFilePath($filePath)) {
            throw new RuntimeException('Invalid Telegram file path.');
        }

        $effectiveMax = max(1, min(self::MAX_BOT_DOWNLOAD_BYTES, $maxBytes));
        return ($this->fileDownloader)($filePath, $destPath, $effectiveMax);
    }

    public static function isSafeTelegramFilePath(string $filePath): bool
    {
        if ($filePath === '' || strlen($filePath) > 512) {
            return false;
        }
        if (str_starts_with($filePath, '/') || str_contains($filePath, '..') || str_contains($filePath, '://')) {
            return false;
        }
        return preg_match('/^[\x21-\x7E]+$/', $filePath) === 1;
    }

    public static function escapeHtml(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Scrubs the raw and URL-encoded bot token from any error string before logging or displaying.
     */
    public static function maskToken(string $message, string $botToken): string
    {
        if ($botToken === '') {
            return $message;
        }
        $masked = str_replace($botToken, '[REDACTED_BOT_TOKEN]', $message);
        $encoded = rawurlencode($botToken);
        if ($encoded !== $botToken) {
            $masked = str_ireplace($encoded, '[REDACTED_BOT_TOKEN]', $masked);
        }
        return $masked;
    }

    /**
     * @param array<string, mixed> $params
     * @return mixed
     */
    private function call(string $method, array $params): mixed
    {
        $this->assertConfigured();

        $response = ($this->apiCaller)($method, $params);
        $status = (int) ($response['status'] ?? 0);
        $rawBody = (string) ($response['body'] ?? '');
        $decoded = json_decode($rawBody, true);

        if (!is_array($decoded)) {
            throw new RuntimeException("Telegram API {$method} returned invalid JSON (HTTP {$status}).");
        }

        if (empty($decoded['ok'])) {
            $desc = isset($decoded['description']) && is_string($decoded['description'])
                ? self::maskToken($decoded['description'], $this->botToken)
                : "HTTP {$status}";
            throw new RuntimeException("Telegram API {$method} failed: {$desc}");
        }

        return $decoded['result'] ?? null;
    }

    /**
     * @param array<string, mixed> $params
     * @return array{status: int, body: string}
     */
    private function defaultApiCall(string $method, array $params): array
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('PHP cURL extension is required for Telegram Bot integration.');
        }

        $url = self::API_BASE . '/bot' . rawurlencode($this->botToken) . '/' . rawurlencode($method);
        $jsonPayload = json_encode($params, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($jsonPayload)) {
            throw new RuntimeException('Failed to encode Telegram API request payload.');
        }

        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('Failed to initialize HTTP client for Telegram API.');
        }

        try {
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => $jsonPayload,
                CURLOPT_HTTPHEADER => [
                    'Content-Type: application/json',
                    'Accept: application/json',
                ],
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 8,
                CURLOPT_TIMEOUT => self::TIMEOUT_SECONDS,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_USERAGENT => 'MythosLibrary/1.0',
            ]);

            $body = curl_exec($ch);
            if ($body === false) {
                $err = self::maskToken(curl_error($ch), $this->botToken);
                throw new RuntimeException("Telegram API network error: {$err}");
            }

            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            return [
                'status' => $status,
                'body' => is_string($body) ? $body : '',
            ];
        } finally {
            if (PHP_VERSION_ID < 80500) {
                curl_close($ch);
            }
        }
    }

    private function defaultDownloadFile(string $filePath, string $destPath, int $maxBytes): int
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('PHP cURL extension is required for Telegram file downloads.');
        }

        $encodedPath = implode('/', array_map('rawurlencode', explode('/', $filePath)));
        $url = self::API_BASE . '/file/bot' . rawurlencode($this->botToken) . '/' . $encodedPath;

        $fp = @fopen($destPath, 'wb');
        if ($fp === false) {
            throw new RuntimeException('Unable to open temporary file for Telegram download.');
        }

        $ch = curl_init($url);
        if ($ch === false) {
            fclose($fp);
            throw new RuntimeException('Failed to initialize HTTP client for Telegram file download.');
        }

        $written = 0;
        $exceeded = false;

        try {
            curl_setopt_array($ch, [
                CURLOPT_HTTPGET => true,
                CURLOPT_RETURNTRANSFER => false,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => self::DOWNLOAD_TIMEOUT_SECONDS,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_USERAGENT => 'MythosLibrary/1.0',
                CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use ($fp, $maxBytes, &$written, &$exceeded): int {
                    $len = strlen($chunk);
                    if (($written + $len) > $maxBytes) {
                        $exceeded = true;
                        return 0; // Abort transfer cleanly via CURLE_WRITE_ERROR
                    }
                    $bytes = fwrite($fp, $chunk);
                    if ($bytes === false || $bytes !== $len) {
                        return 0;
                    }
                    $written += $bytes;
                    return $bytes;
                },
            ]);

            $ok = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err = self::maskToken(curl_error($ch), $this->botToken);

            if ($exceeded) {
                throw new RuntimeException('Downloaded file exceeded the maximum allowed size.');
            }
            if ($ok === false) {
                throw new RuntimeException("Telegram file download failed: {$err}");
            }
            if ($status < 200 || $status >= 300) {
                throw new RuntimeException("Telegram file download returned HTTP {$status}.");
            }

            return $written;
        } finally {
            if (PHP_VERSION_ID < 80500) {
                curl_close($ch);
            }
            fclose($fp);
        }
    }

    private function assertConfigured(): void
    {
        if ($this->botToken === '') {
            throw new RuntimeException('TELEGRAM_BOT_TOKEN is not configured.');
        }
    }
}

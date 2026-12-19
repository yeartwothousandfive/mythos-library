<?php

declare(strict_types=1);

namespace Mythos\Controllers;

use Mythos\Config\Config;
use Mythos\Core\AuditLogger;
use Mythos\Core\RateLimiter;
use Mythos\Core\Request;
use Mythos\Core\Response;
use Mythos\Repositories\BookRepository;
use Mythos\Services\BookExtractor;
use Mythos\Services\FileValidator;
use Mythos\Services\TelegramBotService;
use Mythos\Storage\StorageInterface;
use Throwable;

/**
 * Private Telegram Bot Webhook Controller.
 *
 * Accepts forwarded ebook documents from allowlisted Telegram user ID(s),
 * validates file magic bytes & storage quota, deduplicates via SHA-256,
 * extracts metadata & embedded covers, stores objects in R2/storage,
 * and replies with direct links to the imported book.
 */
final class TelegramController
{
    /** @var array<string, string> Fallback MIME-to-format map when Telegram omits filename extension */
    private const MIME_FORMAT_FALLBACKS = [
        'application/epub+zip' => 'epub',
        'application/pdf' => 'pdf',
        'application/vnd.comicbook+zip' => 'cbz',
        'application/x-cbz' => 'cbz',
        'application/vnd.comicbook-rar' => 'cbr',
        'application/x-cbr' => 'cbr',
        'application/x-mobipocket-ebook' => 'mobi',
        'text/plain' => 'txt',
    ];

    private Config $config;
    private BookRepository $books;
    private StorageInterface $storage;
    private TelegramBotService $telegram;
    private ?RateLimiter $rateLimiter;
    private ?AuditLogger $audit;

    public function __construct(
        Config $config,
        BookRepository $books,
        StorageInterface $storage,
        TelegramBotService $telegram,
        ?RateLimiter $rateLimiter = null,
        ?AuditLogger $audit = null
    ) {
        $this->config = $config;
        $this->books = $books;
        $this->storage = $storage;
        $this->telegram = $telegram;
        $this->rateLimiter = $rateLimiter;
        $this->audit = $audit;
    }

    /**
     * POST /webhook/telegram
     */
    public function webhook(Request $request): Response
    {
        if (!$this->config->isTelegramConfigured()) {
            return Response::json(['error' => 'Not found.'], 404);
        }

        $expectedSecret = $this->config->telegramWebhookSecret();
        $providedSecret = trim((string) ($request->header('x-telegram-bot-api-secret-token') ?? ''));
        if ($providedSecret === '' || !hash_equals($expectedSecret, $providedSecret)) {
            $this->audit?->record('telegram.webhook_auth', 'denied', $request->clientIp(), '/webhook/telegram');
            return Response::json(['error' => 'Forbidden.'], 403);
        }

        if ($this->rateLimiter !== null) {
            $rl = $this->rateLimiter->consumeBucket('telegram_webhook', $request->clientIp(), 60, 60);
            if (!$rl['allowed']) {
                return Response::json(['error' => 'Too many webhook requests.'], 429)
                    ->withHeader('Retry-After', (string) $rl['retry_after']);
            }
        }

        $rawBody = $request->rawBody();
        if ($rawBody === '') {
            return Response::json(['error' => 'Empty webhook payload.'], 400);
        }

        $update = json_decode($rawBody, true);
        if (!is_array($update)) {
            return Response::json(['error' => 'Invalid JSON payload.'], 400);
        }

        $message = $update['message'] ?? null;
        if (!is_array($message)) {
            return Response::json(['ok' => true, 'ignored' => 'non_message'], 200);
        }

        $chat = is_array($message['chat'] ?? null) ? $message['chat'] : [];
        $from = is_array($message['from'] ?? null) ? $message['from'] : [];

        $chatType = strtolower(trim((string) ($chat['type'] ?? '')));
        $chatId = isset($chat['id']) && (is_int($chat['id']) || is_string($chat['id'])) ? $chat['id'] : null;
        $userId = isset($from['id']) && is_numeric($from['id']) ? (int) $from['id'] : 0;
        $messageId = isset($message['message_id']) && is_numeric($message['message_id']) ? (int) $message['message_id'] : null;

        // Strictly restrict to private chats with explicitly allowlisted Telegram user IDs
        if ($chatType !== 'private' || $chatId === null || !$this->config->isTelegramAllowedUser($userId)) {
            error_log(sprintf(
                '[Mythos Telegram] Ignored unauthorized update (chat_type=%s, user_id=%d)',
                $chatType !== '' ? $chatType : 'unknown',
                $userId
            ));
            return Response::json(['ok' => true, 'ignored' => 'unauthorized'], 200);
        }

        // Handle forwarded or uploaded document files
        if (isset($message['document']) && is_array($message['document'])) {
            $caption = is_string($message['caption'] ?? null) ? $message['caption'] : '';
            $result = $this->handleDocument($chatId, $messageId, $message['document'], $caption);
            return Response::json(['ok' => true, 'action' => $result], 200);
        }

        // Handle slash commands and plain text messages
        if (isset($message['text']) && is_string($message['text'])) {
            $result = $this->handleTextCommand($chatId, $messageId, $message['text']);
            return Response::json(['ok' => true, 'action' => $result], 200);
        }

        $this->telegram->sendMessage(
            $chatId,
            "Forward any ebook file (<b>EPUB, PDF, CBZ, CBR, MOBI, TXT</b> — up to 20 MB) to add it to Mythos Library.\n"
            . 'Send /help for commands and caption tips.',
            $messageId
        );

        return Response::json(['ok' => true, 'action' => 'hint'], 200);
    }

    /**
     * Parses optional caption directives: `#tag` tokens and `status:<reading_status>`.
     *
     * @return array{tags: list<string>, reading_status: string}
     */
    public static function parseCaptionDirectives(string $caption): array
    {
        $caption = trim($caption);
        if ($caption === '') {
            return ['tags' => [], 'reading_status' => 'not_started'];
        }

        $readingStatus = 'not_started';
        if (preg_match('/\bstatus:([a-z_]+)\b/i', $caption, $statusMatch) === 1) {
            $candidate = strtolower($statusMatch[1]);
            $aliasMap = [
                'unread' => 'not_started',
                'new' => 'not_started',
                'not_started' => 'not_started',
                'reading' => 'reading',
                'paused' => 'paused',
                'finished' => 'finished',
                'done' => 'finished',
                'abandoned' => 'abandoned',
            ];
            if (isset($aliasMap[$candidate])) {
                $readingStatus = $aliasMap[$candidate];
            }
        }

        $tags = [];
        $seenLower = [];
        if (preg_match_all('/#([\p{L}\p{N}_-]{1,60})/u', $caption, $matches) > 0) {
            foreach ($matches[1] as $rawTag) {
                $clean = trim(preg_replace('/[_-]+/', ' ', $rawTag) ?? $rawTag);
                $clean = preg_replace('/\s+/u', ' ', $clean) ?? $clean;
                $clean = mb_substr($clean, 0, 60, 'UTF-8');
                if ($clean === '') {
                    continue;
                }
                $lower = mb_strtolower($clean, 'UTF-8');
                if (!isset($seenLower[$lower])) {
                    $seenLower[$lower] = true;
                    $tags[] = $clean;
                    if (count($tags) >= 10) {
                        break;
                    }
                }
            }
        }

        return [
            'tags' => $tags,
            'reading_status' => $readingStatus,
        ];
    }

    /**
     * @param array<string, mixed> $document
     */
    private function handleDocument(
        int|string $chatId,
        ?int $messageId,
        array $document,
        string $caption
    ): string {
        $fileId = trim((string) ($document['file_id'] ?? ''));
        $rawFilename = trim((string) ($document['file_name'] ?? ''));
        $declaredMime = strtolower(trim((string) ($document['mime_type'] ?? '')));
        $declaredSize = isset($document['file_size']) && is_numeric($document['file_size'])
            ? (int) $document['file_size']
            : 0;

        if ($fileId === '') {
            $this->telegram->sendMessage($chatId, 'Could not read the attached file from Telegram.', $messageId);
            return 'missing_file_id';
        }

        $format = $rawFilename !== '' ? FileValidator::detectFormatFromFilename($rawFilename) : null;
        if ($format === null && isset(self::MIME_FORMAT_FALLBACKS[$declaredMime])) {
            $format = self::MIME_FORMAT_FALLBACKS[$declaredMime];
            if ($rawFilename === '') {
                $rawFilename = 'telegram-book.' . $format;
            } elseif (!str_ends_with(strtolower($rawFilename), '.' . $format)) {
                $rawFilename .= '.' . $format;
            }
        }

        if ($format === null) {
            $shownName = $rawFilename !== '' ? TelegramBotService::escapeHtml($rawFilename) : 'this file';
            $this->telegram->sendMessage(
                $chatId,
                "Unsupported file format for <code>{$shownName}</code>.\n"
                . 'Allowed formats: <b>EPUB, PDF, CBZ, CBR, MOBI, TXT</b>.',
                $messageId
            );
            return 'unsupported_format';
        }

        if (!$this->storage->isConfigured()) {
            $this->telegram->sendMessage(
                $chatId,
                'Mythos Library storage (Cloudflare R2) is not configured yet. Please check your environment settings.',
                $messageId
            );
            return 'storage_unconfigured';
        }

        $maxUploadBytes = $this->config->maxUploadBytes();
        $botCapBytes = TelegramBotService::MAX_BOT_DOWNLOAD_BYTES;
        $effectiveMaxBytes = min($botCapBytes, $maxUploadBytes);

        if ($declaredSize > $botCapBytes) {
            $manageUrl = TelegramBotService::escapeHtml($this->config->appUrl() . '/manage');
            $this->telegram->sendMessage(
                $chatId,
                sprintf(
                    "File is <b>%s</b>, which exceeds Telegram Bot API's <b>20 MB</b> download limit.\n"
                    . "Upload larger files directly on the web app:\n%s",
                    TelegramBotService::escapeHtml(FileValidator::formatBytes($declaredSize)),
                    $manageUrl
                ),
                $messageId
            );
            return 'exceeds_telegram_limit';
        }

        if ($declaredSize > $maxUploadBytes) {
            $this->telegram->sendMessage(
                $chatId,
                sprintf(
                    'File exceeds your configured single-file upload limit (%s).',
                    TelegramBotService::escapeHtml(FileValidator::formatBytes($maxUploadBytes))
                ),
                $messageId
            );
            return 'exceeds_upload_limit';
        }

        $usedBytes = $this->books->totalStorageUsedBytes();
        $maxStorageBytes = $this->config->r2MaxStorageBytes();
        if ($declaredSize > 0 && ($usedBytes + $declaredSize) > $maxStorageBytes) {
            $remaining = max(0, $maxStorageBytes - $usedBytes);
            $this->telegram->sendMessage(
                $chatId,
                sprintf(
                    'Upload would exceed your library storage cap (%s remaining of %s).',
                    TelegramBotService::escapeHtml(FileValidator::formatBytes($remaining)),
                    TelegramBotService::escapeHtml(FileValidator::formatBytes($maxStorageBytes))
                ),
                $messageId
            );
            return 'quota_exceeded';
        }

        $this->telegram->sendChatAction($chatId, 'upload_document');

        $tmpFile = tempnam(sys_get_temp_dir(), 'mythos_tg_');
        if ($tmpFile === false) {
            $this->telegram->sendMessage($chatId, 'Server could not allocate temporary storage for download.', $messageId);
            return 'temp_error';
        }

        $storageKey = null;
        $coverStorageKey = null;

        try {
            $fileInfo = $this->telegram->getFile($fileId);
            if ($fileInfo['file_size'] !== null && $fileInfo['file_size'] > $effectiveMaxBytes) {
                $manageUrl = TelegramBotService::escapeHtml($this->config->appUrl() . '/manage');
                $this->telegram->sendMessage(
                    $chatId,
                    "File exceeds the maximum downloadable size (20 MB).\nUpload directly here: {$manageUrl}",
                    $messageId
                );
                return 'exceeds_telegram_limit';
            }

            $actualSize = $this->telegram->downloadFile($fileInfo['file_path'], $tmpFile, $effectiveMaxBytes);
            if ($actualSize <= 0) {
                $this->telegram->sendMessage($chatId, 'Downloaded file was empty.', $messageId);
                return 'empty_file';
            }

            // Re-verify storage quota against actual downloaded byte count
            $usedBytes = $this->books->totalStorageUsedBytes();
            if (($usedBytes + $actualSize) > $maxStorageBytes) {
                $remaining = max(0, $maxStorageBytes - $usedBytes);
                $this->telegram->sendMessage(
                    $chatId,
                    sprintf(
                        'File (%s) exceeds remaining library storage (%s left).',
                        TelegramBotService::escapeHtml(FileValidator::formatBytes($actualSize)),
                        TelegramBotService::escapeHtml(FileValidator::formatBytes($remaining))
                    ),
                    $messageId
                );
                return 'quota_exceeded';
            }

            // Strictly validate magic bytes before extracting or uploading
            $headerBytes = $this->readFileHeader($tmpFile, 8192);
            if (!FileValidator::validateMagicBytes($format, $headerBytes)) {
                $this->telegram->sendMessage(
                    $chatId,
                    sprintf(
                        'File validation failed: contents do not match a valid <b>.%s</b> file.',
                        TelegramBotService::escapeHtml(strtoupper($format))
                    ),
                    $messageId
                );
                return 'invalid_magic_bytes';
            }

            $sha256 = hash_file('sha256', $tmpFile);
            if (!is_string($sha256) || !FileValidator::isValidSha256($sha256)) {
                throw new \RuntimeException('Could not compute SHA-256 checksum.');
            }

            // Idempotent duplicate check BEFORE touching R2 (handles re-forwards & webhook retries)
            $duplicate = $this->books->findDuplicateByChecksum($sha256);
            if ($duplicate !== null) {
                $dupId = (int) $duplicate['book_id'];
                $dupTitle = TelegramBotService::escapeHtml((string) $duplicate['title']);
                $bookUrl = TelegramBotService::escapeHtml($this->config->appUrl() . '/books/' . $dupId);
                $this->telegram->sendMessage(
                    $chatId,
                    "Already in your library: <b>{$dupTitle}</b>\n{$bookUrl}",
                    $messageId
                );
                return 'duplicate';
            }

            // Extract embedded metadata & cover (EPUB, CBZ, MOBI)
            $extracted = BookExtractor::extractFromFile($format, $tmpFile);

            $safeFilename = FileValidator::sanitizeFilename($rawFilename);
            $canonicalMime = FileValidator::canonicalMimeForFormat($format);
            $storageKey = FileValidator::generateStorageKey('books', $format);

            // Stream file directly from disk to storage without loading up to 20 MB into PHP RAM
            $this->storage->putObjectFromFile($storageKey, $tmpFile, $canonicalMime);

            if (!empty($extracted['cover_bytes']) && !empty($extracted['cover_mime']) && !empty($extracted['cover_ext'])) {
                $candidateCoverKey = FileValidator::generateStorageKey('covers', (string) $extracted['cover_ext']);
                try {
                    $this->storage->putObject(
                        $candidateCoverKey,
                        (string) $extracted['cover_bytes'],
                        (string) $extracted['cover_mime']
                    );
                    $coverStorageKey = $candidateCoverKey;
                } catch (Throwable $e) {
                    error_log('[Mythos Telegram Cover Store] ' . $e->getMessage());
                }
            }

            $directives = self::parseCaptionDirectives($caption);
            $title = $extracted['title'] ?? FileValidator::titleFromFilename($safeFilename);

            $bookData = [
                'title' => $title,
                'subtitle' => $extracted['subtitle'],
                'authors' => $extracted['authors'],
                'translators' => [],
                'series_name' => $extracted['series_name'],
                'series_volume' => $extracted['series_volume'],
                'description' => $extracted['description'],
                'publisher' => $extracted['publisher'],
                'publication_date' => $extracted['publication_date'],
                'language' => $extracted['language'],
                'isbn' => $extracted['isbn'],
                'genres' => $extracted['genres'],
                'tags' => $directives['tags'],
                'cover_storage_key' => $coverStorageKey,
                'reading_status' => $directives['reading_status'],
                'personal_rating' => null,
                'is_favorite' => false,
            ];

            $fileData = [
                'format' => $format,
                'storage_key' => $storageKey,
                'original_filename' => $safeFilename,
                'mime_type' => $canonicalMime,
                'file_size_bytes' => $actualSize,
                'sha256_checksum' => $sha256,
            ];

            $bookId = $this->books->createBookWithFile($bookData, $fileData);

            $replyLines = ['<b>Added to Mythos Library</b>'];
            $replyLines[] = '<b>' . TelegramBotService::escapeHtml($title) . '</b>';

            if ($extracted['authors'] !== []) {
                $replyLines[] = 'by ' . TelegramBotService::escapeHtml(implode(', ', $extracted['authors']));
            }
            if (!empty($extracted['series_name'])) {
                $seriesLine = (string) $extracted['series_name'];
                if ($extracted['series_volume'] !== null) {
                    $vol = rtrim(rtrim(number_format((float) $extracted['series_volume'], 2, '.', ''), '0'), '.');
                    $seriesLine .= ' #' . $vol;
                }
                $replyLines[] = 'Series: ' . TelegramBotService::escapeHtml($seriesLine);
            }

            $metaParts = [
                strtoupper($format),
                FileValidator::formatBytes($actualSize),
            ];
            if ($coverStorageKey !== null) {
                $metaParts[] = 'Cover extracted';
            }
            if ($directives['reading_status'] !== 'not_started') {
                $metaParts[] = 'Status: ' . str_replace('_', ' ', $directives['reading_status']);
            }
            $replyLines[] = TelegramBotService::escapeHtml(implode(' · ', $metaParts));

            if ($directives['tags'] !== []) {
                $replyLines[] = 'Tags: ' . TelegramBotService::escapeHtml(implode(', ', $directives['tags']));
            }

            $baseUrl = $this->config->appUrl();
            $replyLines[] = '';
            $replyLines[] = 'Details: ' . TelegramBotService::escapeHtml($baseUrl . '/books/' . $bookId);
            $replyLines[] = 'Read now: ' . TelegramBotService::escapeHtml($baseUrl . '/books/' . $bookId . '/read');

            $this->telegram->sendMessage($chatId, implode("\n", $replyLines), $messageId);
            return 'imported';
        } catch (Throwable $e) {
            if ($storageKey !== null) {
                $this->safeDelete($storageKey);
            }
            if ($coverStorageKey !== null) {
                $this->safeDelete($coverStorageKey);
            }
            error_log('[Mythos Telegram Import] ' . TelegramBotService::maskToken($e->getMessage(), $this->config->telegramBotToken()));
            $this->telegram->sendMessage(
                $chatId,
                'Could not import this file right now. Please try forwarding it again or upload via the web app.',
                $messageId
            );
            return 'import_error';
        } finally {
            @unlink($tmpFile);
        }
    }

    private function handleTextCommand(int|string $chatId, ?int $messageId, string $rawText): string
    {
        $text = trim($rawText);
        if ($text === '') {
            return 'empty_text';
        }

        // Parse leading /command[@BotName] [args]
        $command = '';
        $args = '';
        if (preg_match('/^\/([a-zA-Z0-9_]+)(?:@[a-zA-Z0-9_]+)?(?:\s+(.*))?$/su', $text, $m) === 1) {
            $command = strtolower($m[1]);
            $args = trim((string) ($m[2] ?? ''));
        }

        if ($command === 'start' || $command === 'help') {
            $libraryUrl = TelegramBotService::escapeHtml($this->config->appUrl() . '/library');
            $this->telegram->sendMessage(
                $chatId,
                "<b>Mythos Library Bot</b>\n"
                . "Forward or send any ebook file (<b>EPUB, PDF, CBZ, CBR, MOBI, TXT</b> — up to 20 MB) to add it directly to your library.\n\n"
                . "<b>Optional caption tips:</b>\n"
                . "• Add tags: <code>#scifi #space_opera</code>\n"
                . "• Set status: <code>status:reading</code> or <code>status:finished</code>\n\n"
                . "<b>Commands:</b>\n"
                . "• /status — Book count &amp; storage usage\n"
                . "• /search &lt;query&gt; — Check if a book is already in your library\n"
                . "• /help — Show this message\n\n"
                . "Library: {$libraryUrl}",
                $messageId
            );
            return 'help';
        }

        if ($command === 'status' || $command === 'stats') {
            $bookCount = $this->books->countBooks();
            $usedBytes = $this->books->totalStorageUsedBytes();
            $maxBytes = $this->config->r2MaxStorageBytes();
            $pct = $maxBytes > 0 ? min(100.0, round(($usedBytes / $maxBytes) * 100, 1)) : 0.0;
            $libraryUrl = TelegramBotService::escapeHtml($this->config->appUrl() . '/library');

            $this->telegram->sendMessage(
                $chatId,
                "<b>Mythos Library Status</b>\n"
                . "Books: <b>{$bookCount}</b>\n"
                . sprintf(
                    "Storage: <b>%s</b> / %s (%.1f%%)\n",
                    TelegramBotService::escapeHtml(FileValidator::formatBytes($usedBytes)),
                    TelegramBotService::escapeHtml(FileValidator::formatBytes($maxBytes)),
                    $pct
                )
                . "Library: {$libraryUrl}",
                $messageId
            );
            return 'status';
        }

        if ($command === 'search') {
            if ($args === '') {
                $this->telegram->sendMessage(
                    $chatId,
                    'Usage: <code>/search Dune</code> (searches titles, authors, series, tags, and ISBN).',
                    $messageId
                );
                return 'search_usage';
            }

            $matches = $this->books->queryBooks(['q' => $args], 'title_asc');
            if ($matches === []) {
                $this->telegram->sendMessage(
                    $chatId,
                    'No books found matching <code>' . TelegramBotService::escapeHtml($args) . '</code>.',
                    $messageId
                );
                return 'search_empty';
            }

            $total = count($matches);
            $shown = array_slice($matches, 0, 8);
            $baseUrl = $this->config->appUrl();

            $lines = [
                sprintf(
                    '<b>Found %d book%s for</b> <code>%s</code>:',
                    $total,
                    $total === 1 ? '' : 's',
                    TelegramBotService::escapeHtml($args)
                ),
                '',
            ];

            foreach ($shown as $book) {
                $id = (int) $book['id'];
                $title = TelegramBotService::escapeHtml((string) ($book['title'] ?? 'Untitled'));
                $authorList = is_array($book['authors'] ?? null) ? $book['authors'] : [];
                $authorNames = [];
                foreach ($authorList as $a) {
                    if (is_array($a) && !empty($a['name'])) {
                        $authorNames[] = (string) $a['name'];
                    } elseif (is_string($a) && $a !== '') {
                        $authorNames[] = $a;
                    }
                }
                $fmt = !empty($book['primary_format']) ? strtoupper((string) $book['primary_format']) : '';
                $line = '• <b>' . $title . '</b>';
                if ($authorNames !== []) {
                    $line .= ' — ' . TelegramBotService::escapeHtml(implode(', ', $authorNames));
                }
                if ($fmt !== '') {
                    $line .= ' [' . TelegramBotService::escapeHtml($fmt) . ']';
                }
                $line .= "\n  " . TelegramBotService::escapeHtml($baseUrl . '/books/' . $id);
                $lines[] = $line;
            }

            if ($total > count($shown)) {
                $lines[] = '';
                $lines[] = sprintf('…and %d more in your library.', $total - count($shown));
            }

            $this->telegram->sendMessage($chatId, implode("\n", $lines), $messageId);
            return 'search_results';
        }

        $this->telegram->sendMessage(
            $chatId,
            "Forward an ebook file to add it to Mythos Library, or use:\n"
            . "• <code>/search title</code>\n"
            . "• <code>/status</code>\n"
            . "• <code>/help</code>",
            $messageId
        );
        return 'unknown_text';
    }

    private function readFileHeader(string $path, int $length): string
    {
        $fp = @fopen($path, 'rb');
        if ($fp === false) {
            return '';
        }
        try {
            $data = fread($fp, $length);
            return is_string($data) ? $data : '';
        } finally {
            fclose($fp);
        }
    }

    private function safeDelete(string $key): void
    {
        try {
            $this->storage->deleteObject($key);
        } catch (Throwable $e) {
            error_log('[Mythos Telegram Storage Cleanup] ' . $e->getMessage());
        }
    }
}

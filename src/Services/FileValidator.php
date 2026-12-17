<?php

declare(strict_types=1);

namespace Mythos\Services;

final class FileValidator
{
    /** @var array<string, string> */
    public const FORMAT_MIME_MAP = [
        'epub' => 'application/epub+zip',
        'pdf' => 'application/pdf',
        'cbz' => 'application/vnd.comicbook+zip',
        'cbr' => 'application/vnd.comicbook-rar',
        'mobi' => 'application/x-mobipocket-ebook',
        'txt' => 'text/plain',
    ];

    /** @var list<string> */
    public const READING_STATUSES = [
        'not_started',
        'reading',
        'paused',
        'finished',
        'abandoned',
    ];

    /** @var array<int, array{mime: string, ext: string}> */
    private const ALLOWED_IMAGE_TYPES = [
        IMAGETYPE_JPEG => ['mime' => 'image/jpeg', 'ext' => 'jpg'],
        IMAGETYPE_PNG => ['mime' => 'image/png', 'ext' => 'png'],
        IMAGETYPE_WEBP => ['mime' => 'image/webp', 'ext' => 'webp'],
        IMAGETYPE_GIF => ['mime' => 'image/gif', 'ext' => 'gif'],
    ];

    public static function detectFormatFromFilename(string $filename): ?string
    {
        $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        return isset(self::FORMAT_MIME_MAP[$ext]) ? $ext : null;
    }

    public static function canonicalMimeForFormat(string $format): string
    {
        return self::FORMAT_MIME_MAP[strtolower($format)] ?? 'application/octet-stream';
    }

    public static function sanitizeFilename(string $filename): string
    {
        $base = basename(str_replace('\\', '/', $filename));
        $base = preg_replace('/[\x00-\x1F\x7F]+/', '', $base) ?? '';
        $base = trim($base);
        if ($base === '') {
            return 'untitled-book';
        }
        if (mb_strlen($base, 'UTF-8') > 240) {
            $ext = pathinfo($base, PATHINFO_EXTENSION);
            $name = pathinfo($base, PATHINFO_FILENAME);
            $maxName = max(1, 235 - strlen($ext));
            $base = mb_substr($name, 0, $maxName, 'UTF-8') . ($ext !== '' ? '.' . $ext : '');
        }
        return $base;
    }

    public static function titleFromFilename(string $filename): string
    {
        $name = pathinfo(self::sanitizeFilename($filename), PATHINFO_FILENAME);
        $name = preg_replace('/[_\.\-]+/', ' ', $name) ?? $name;
        $name = preg_replace('/\s+/', ' ', trim($name)) ?? trim($name);
        if ($name === '') {
            return 'Untitled Book';
        }
        return mb_substr($name, 0, 500, 'UTF-8');
    }

    public static function generateStorageKey(string $prefix, string $extension): string
    {
        $safePrefix = preg_replace('/[^a-z0-9_-]/', '', strtolower($prefix)) ?: 'books';
        $safeExt = preg_replace('/[^a-z0-9]/', '', strtolower($extension)) ?: 'bin';
        $ym = gmdate('Y/m');
        $uuid = bin2hex(random_bytes(16));
        return "{$safePrefix}/{$ym}/{$uuid}.{$safeExt}";
    }

    public static function isValidSha256(?string $hash): bool
    {
        return $hash !== null && preg_match('/^[a-f0-9]{64}$/i', $hash) === 1;
    }

    /**
     * Validates file magic bytes against its declared format.
     */
    public static function validateMagicBytes(string $format, string $headerBytes): bool
    {
        if ($headerBytes === '') {
            return false;
        }

        return match (strtolower($format)) {
            'epub', 'cbz' => str_starts_with($headerBytes, "PK\x03\x04")
                || str_starts_with($headerBytes, "PK\x05\x06"),

            'pdf' => str_starts_with(ltrim($headerBytes, "\xEF\xBB\xBF \t\r\n"), '%PDF-'),

            'cbr' => str_starts_with($headerBytes, "Rar!\x1A\x07\x00")
                || str_starts_with($headerBytes, "Rar!\x1A\x07\x01\x00"),

            'mobi' => strlen($headerBytes) >= 68
                && in_array(substr($headerBytes, 60, 8), ['BOOKMOBI', 'TEXtREAd'], true),

            'txt' => self::looksLikePlainText($headerBytes),

            default => false,
        };
    }

    /**
     * Validates a cover image buffer strictly (JPEG, PNG, WebP, GIF only; blocks SVG/HTML/executables).
     *
     * @return array{ok: bool, error?: string, mime?: string, ext?: string, width?: int, height?: int}
     */
    public static function validateCoverImage(string $bytes, int $maxBytes = 5242880): array
    {
        $length = strlen($bytes);
        if ($length === 0) {
            return ['ok' => false, 'error' => 'Cover image file is empty.'];
        }
        if ($length > $maxBytes) {
            return ['ok' => false, 'error' => 'Cover image exceeds the 5 MB limit.'];
        }

        // Explicitly reject SVG/XML/HTML/script prefixes
        $trimmed = ltrim($bytes);
        if (str_starts_with($trimmed, '<') || str_starts_with($trimmed, '<?')) {
            return ['ok' => false, 'error' => 'Unsupported image format. Please use JPEG, PNG, WebP, or GIF.'];
        }

        $info = @getimagesizefromstring($bytes);
        if (!is_array($info) || !isset($info[0], $info[1], $info[2])) {
            return ['ok' => false, 'error' => 'Invalid image file. Please upload a JPEG, PNG, WebP, or GIF image.'];
        }

        $width = (int) $info[0];
        $height = (int) $info[1];
        $type = (int) $info[2];

        if (!isset(self::ALLOWED_IMAGE_TYPES[$type])) {
            return ['ok' => false, 'error' => 'Only JPEG, PNG, WebP, and GIF cover images are allowed.'];
        }

        if ($width < 1 || $height < 1 || $width > 6000 || $height > 6000) {
            return ['ok' => false, 'error' => 'Cover image dimensions are out of the allowed range (max 6000x6000).'];
        }

        return [
            'ok' => true,
            'mime' => self::ALLOWED_IMAGE_TYPES[$type]['mime'],
            'ext' => self::ALLOWED_IMAGE_TYPES[$type]['ext'],
            'width' => $width,
            'height' => $height,
        ];
    }

    public static function normalizeReadingStatus(?string $status): string
    {
        $status = strtolower(trim((string) $status));
        return in_array($status, self::READING_STATUSES, true) ? $status : 'not_started';
    }

    public static function readingStatusLabel(string $status): string
    {
        return match ($status) {
            'reading' => 'Reading',
            'paused' => 'Paused',
            'finished' => 'Finished',
            'abandoned' => 'Abandoned',
            default => 'Not Started',
        };
    }

    public static function formatBytes(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes . ' B';
        }
        $units = ['KB', 'MB', 'GB', 'TB'];
        $value = $bytes / 1024;
        foreach ($units as $unit) {
            if ($value < 1024 || $unit === 'TB') {
                return number_format($value, $value >= 100 ? 0 : ($value >= 10 ? 1 : 2)) . ' ' . $unit;
            }
            $value /= 1024;
        }
        return $bytes . ' B';
    }

    private static function looksLikePlainText(string $bytes): bool
    {
        // Reject NUL bytes (binary executable/archive indicator)
        if (str_contains($bytes, "\x00")) {
            return false;
        }

        // Reject common binary signatures disguised as .txt
        $binaryPrefixes = [
            "PK\x03\x04",
            "%PDF-",
            "\x7FELF",
            "\x89PNG\r\n\x1A\n",
            "\xFF\xD8\xFF",
            "Rar!\x1A\x07",
            "MZ",
        ];
        foreach ($binaryPrefixes as $prefix) {
            if (str_starts_with($bytes, $prefix)) {
                return false;
            }
        }

        // Check control characters ratio (allow tab, LF, CR, FF, and UTF-8 bytes >= 0x80)
        $len = strlen($bytes);
        $controlCount = 0;
        for ($i = 0; $i < $len; $i++) {
            $ord = ord($bytes[$i]);
            if ($ord < 32 && $ord !== 9 && $ord !== 10 && $ord !== 12 && $ord !== 13) {
                $controlCount++;
            }
        }

        return ($controlCount / $len) <= 0.05;
    }
}

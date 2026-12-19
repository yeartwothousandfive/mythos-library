<?php

declare(strict_types=1);

namespace Mythos\Core;

use RuntimeException;

final class View
{
    private string $templateDir;
    private string $publicDir;
    /** @var array<string, string> */
    private static array $assetVersionCache = [];

    public function __construct(string $templateDir, ?string $publicDir = null)
    {
        $this->templateDir = rtrim($templateDir, '/');
        $this->publicDir = rtrim($publicDir ?? (dirname($this->templateDir) . '/public'), '/');
    }

    /**
     * @param array<string, mixed> $data
     */
    public function render(string $template, array $data = [], ?string $layout = 'layouts/base'): string
    {
        $content = $this->renderFile($template, $data);
        if ($layout === null) {
            return $content;
        }

        return $this->renderFile($layout, array_merge($data, ['content' => $content]));
    }

    public static function e(string|int|float|null $value): string
    {
        return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Appends a filemtime-based version query parameter (?v=...) to local static assets
     * so browsers immediately pick up fresh CSS/JS after deployments with zero build step.
     */
    public function asset(string $path): string
    {
        if ($path === '' || !str_starts_with($path, '/') || str_contains($path, '?')) {
            return $path;
        }

        $cacheKey = $this->publicDir . '|' . $path;
        if (isset(self::$assetVersionCache[$cacheKey])) {
            return self::$assetVersionCache[$cacheKey];
        }

        $fullPath = $this->publicDir . $path;
        if (is_file($fullPath)) {
            $mtime = @filemtime($fullPath);
            if ($mtime !== false && $mtime > 0) {
                $versioned = $path . '?v=' . $mtime;
                self::$assetVersionCache[$cacheKey] = $versioned;
                return $versioned;
            }
        }

        self::$assetVersionCache[$cacheKey] = $path;
        return $path;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function renderFile(string $relativePath, array $data): string
    {
        $fullPath = $this->templateDir . '/' . ltrim($relativePath, '/') . '.php';
        if (!is_file($fullPath)) {
            throw new RuntimeException("Template not found: {$relativePath}");
        }

        $e = static fn (string|int|float|null $val): string => self::e($val);
        $asset = fn (string $path): string => $this->asset($path);
        extract($data, EXTR_SKIP);

        ob_start();
        require $fullPath;
        return (string) ob_get_clean();
    }
}

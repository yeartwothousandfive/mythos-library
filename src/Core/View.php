<?php

declare(strict_types=1);

namespace Mythos\Core;

use RuntimeException;

final class View
{
    private string $templateDir;

    public function __construct(string $templateDir)
    {
        $this->templateDir = rtrim($templateDir, '/');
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
     * @param array<string, mixed> $data
     */
    private function renderFile(string $relativePath, array $data): string
    {
        $fullPath = $this->templateDir . '/' . ltrim($relativePath, '/') . '.php';
        if (!is_file($fullPath)) {
            throw new RuntimeException("Template not found: {$relativePath}");
        }

        $e = static fn (string|int|float|null $val): string => self::e($val);
        extract($data, EXTR_SKIP);

        ob_start();
        require $fullPath;
        return (string) ob_get_clean();
    }
}

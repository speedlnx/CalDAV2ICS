<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Lightweight PHP template renderer with built-in HTML escaping.
 */
final class View
{
    private string $templateDir;

    public function __construct(string $templateDir)
    {
        $this->templateDir = rtrim($templateDir, '/\\');
    }

    public static function e(?string $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * @param array<string, mixed> $data
     */
    public function render(string $template, array $data = [], ?string $layout = 'layout'): string
    {
        $content = $this->renderPartial($template, $data);
        if ($layout === null) {
            return $content;
        }

        $data['content'] = $content;
        return $this->renderPartial($layout, $data);
    }

    /**
     * @param array<string, mixed> $data
     */
    public function renderPartial(string $template, array $data = []): string
    {
        $safeTemplate = str_replace(['..', "\0"], '', $template);
        $file = $this->templateDir . '/' . ltrim($safeTemplate, '/') . '.php';
        if (!is_file($file)) {
            throw new \RuntimeException('Template non trovato: ' . $safeTemplate);
        }

        extract($data, EXTR_SKIP);
        ob_start();
        try {
            include $file;
            return (string) ob_get_clean();
        } catch (\Throwable $e) {
            ob_end_clean();
            throw $e;
        }
    }
}

<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Context;

final class AppInfo
{
    public function __construct(private readonly string $root) {}

    /** @return array{version?: string, environment: string, stack: array{language: string, language_version: string, framework: string, framework_version: string}} */
    public function collect(): array
    {
        $info = [];

        $version = $this->version();

        if ($version !== null) {
            $info['version'] = $version;
        }

        $info['environment'] = app()->environment();
        $info['stack'] = [
            'language' => 'php',
            'language_version' => PHP_VERSION,
            'framework' => 'laravel',
            'framework_version' => app()->version(),
        ];

        return $info;
    }

    private function version(): ?string
    {
        $configured = config('feedback-board.context.app_version');

        if (is_string($configured) && trim($configured) !== '') {
            return mb_substr(trim($configured), 0, 64);
        }

        return $this->commit();
    }

    private function commit(): ?string
    {
        $head = $this->read($this->root.'/.git/HEAD');

        if ($head === null) {
            return null;
        }

        $head = trim($head);

        if ($this->isHash($head)) {
            return substr($head, 0, 7);
        }

        if (! str_starts_with($head, 'ref: refs/')) {
            return null;
        }

        $ref = trim(substr($head, 5));

        if (str_contains($ref, '..')) {
            return null;
        }

        $loose = $this->read($this->root.'/.git/'.$ref);

        if ($loose !== null && $this->isHash(trim($loose))) {
            return substr(trim($loose), 0, 7);
        }

        return $this->packed($ref);
    }

    private function packed(string $ref): ?string
    {
        $packed = $this->read($this->root.'/.git/packed-refs');

        if ($packed === null) {
            return null;
        }

        foreach (preg_split('/\R/', $packed) ?: [] as $line) {
            $parts = explode(' ', trim($line));

            if (count($parts) === 2 && $parts[1] === $ref && $this->isHash($parts[0])) {
                return substr($parts[0], 0, 7);
            }
        }

        return null;
    }

    private function read(string $path): ?string
    {
        if (! is_file($path) || ! is_readable($path)) {
            return null;
        }

        $contents = file_get_contents($path);

        return $contents === false ? null : $contents;
    }

    private function isHash(string $value): bool
    {
        return preg_match('/^[0-9a-f]{40}$/', $value) === 1;
    }
}

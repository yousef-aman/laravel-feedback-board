<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Context;

final class InertiaPage
{
    private const EXTENSIONS = ['js', 'jsx', 'ts', 'tsx', 'vue', 'svelte'];

    public function __construct(private readonly string $root) {}

    /** @return array{component: string, file: string}|null */
    public function resolve(?string $component): ?array
    {
        if (! $this->validName($component)) {
            return null;
        }

        $root = realpath($this->root);

        if ($root === false) {
            return null;
        }

        $prefix = rtrim($root, '/\\').DIRECTORY_SEPARATOR;
        $extensions = $this->extensions();

        foreach ($this->directories() as $directory) {
            foreach ($extensions as $extension) {
                $path = $directory.'/'.$component.'.'.$extension;

                if (! is_file($path)) {
                    continue;
                }

                $real = realpath($path);

                if ($real === false || ! str_starts_with($real, $prefix)) {
                    continue;
                }

                return [
                    'component' => $component,
                    'file' => str_replace('\\', '/', substr($real, strlen($prefix))),
                ];
            }
        }

        return null;
    }

    private function validName(?string $name): bool
    {
        if ($name === null || $name === '' || strlen($name) > 255 || ! preg_match('/^[A-Za-z0-9_.\/-]+$/D', $name)) {
            return false;
        }

        foreach (explode('/', $name) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return false;
            }
        }

        return true;
    }

    /** @return list<string> */
    private function directories(): array
    {
        $directories = [
            ...$this->strings('inertia.pages.paths'),
            ...$this->strings('inertia.page_paths'),
            ...$this->strings('inertia.testing.page_paths'),
            $this->root.'/resources/js/pages',
            $this->root.'/resources/js/Pages',
        ];

        return array_values(array_unique(array_map(fn (string $d) => rtrim($d, '/\\'), $directories)));
    }

    /** @return list<string> */
    private function extensions(): array
    {
        foreach (['inertia.pages.extensions', 'inertia.page_extensions', 'inertia.testing.page_extensions'] as $key) {
            $list = $this->strings($key);

            if ($list !== []) {
                return $list;
            }
        }

        return self::EXTENSIONS;
    }

    /** @return list<string> */
    private function strings(string $key): array
    {
        $value = config($key);

        if (! is_array($value) || ! array_is_list($value)) {
            return [];
        }

        foreach ($value as $item) {
            if (! is_string($item)) {
                return [];
            }
        }

        return array_values(array_filter($value, fn (string $s) => $s !== ''));
    }
}

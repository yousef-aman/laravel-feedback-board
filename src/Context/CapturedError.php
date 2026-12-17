<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Context;

use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Throwable;

final class CapturedError
{
    private const MAX_FRAMES = 8;

    private const MAX_MESSAGE = 500;

    /**
     * @return array{at: string, class: string, message: string, file?: string, line?: int,
     *   frames?: list<array{file: string, line: int, call: string}>,
     *   request?: array{method: string, path: string, route?: string, page?: string}}
     */
    public static function from(Throwable $e, ?Request $request, string $root): array
    {
        $root = self::realRoot($root);

        $error = [
            'at' => now()->toIso8601String(),
            'class' => self::className($e::class),
            'message' => self::scrub(self::message($e)),
        ];

        $file = self::relative($e->getFile(), $root);

        if ($file !== null) {
            $error['file'] = $file;
            $error['line'] = $e->getLine();
        }

        $frames = self::frames($e, $root);

        if ($frames !== []) {
            $error['frames'] = $frames;
        }

        if ($request !== null) {
            $error['request'] = self::request($request);
        }

        return $error;
    }

    public static function scrub(string $message): string
    {
        $message = mb_scrub($message, 'UTF-8');

        // Userinfo first, up to the last @ as parse_url reads it: a password may hold ' or ), which end a URL below.
        $message = preg_replace('~([a-z][a-z0-9+.\-]*://)[^\s/?#]*@~iu', '$1', $message);

        // Query and fragment up to whitespace, for the same reason: they may hold ' or ) as well.
        $message = preg_replace('~([a-z][a-z0-9+.\-]*://[^\s?#]*)[?#]\S*~iu', '$1', $message ?? '');

        // Any RFC 3986 scheme: a DSN such as redis://:pw@host carries its password the same way.
        $message = preg_replace_callback(
            '~[a-z][a-z0-9+.\-]*://[^\s"\'<>)]+~iu',
            fn (array $match): string => self::bareUrl($match[0]),
            $message ?? '',
        );

        return mb_substr($message ?? '', 0, self::MAX_MESSAGE);
    }

    private static function message(Throwable $e): string
    {
        if (! $e instanceof QueryException) {
            return $e->getMessage();
        }

        // The driver's own message: the query exception's names the SQL and its bindings.
        return $e->getPrevious()?->getMessage() ?? $e::class;
    }

    private static function bareUrl(string $url): string
    {
        $scheme = strtolower((string) strstr($url, '://', true));
        $parts = parse_url($url);

        if ($parts === false || ! isset($parts['host'])) {
            return $scheme.'://';
        }

        return $scheme.'://'.$parts['host']
            .(isset($parts['port']) ? ':'.$parts['port'] : '')
            .($parts['path'] ?? '');
    }

    /** @return list<array{file: string, line: int, call: string}> */
    private static function frames(Throwable $e, ?string $root): array
    {
        if ($root === null) {
            return [];
        }

        $frames = [];

        foreach ($e->getTrace() as $entry) {
            if (count($frames) === self::MAX_FRAMES) {
                break;
            }

            $file = is_string($entry['file'] ?? null) ? self::relative($entry['file'], $root) : null;

            if ($file === null || str_starts_with($file, 'vendor/') || ! is_int($entry['line'] ?? null)) {
                continue;
            }

            $frames[] = ['file' => $file, 'line' => $entry['line'], 'call' => self::call($entry, $root)];
        }

        return $frames;
    }

    // An anonymous class is named "Parent@anonymous\0/abs/path/File.php:12$0".
    private static function className(string $class): string
    {
        $cut = strpos($class, "\0");

        return $cut === false ? $class : substr($class, 0, $cut);
    }

    /** @param array<string, mixed> $entry */
    private static function call(array $entry, string $root): string
    {
        $function = (string) ($entry['function'] ?? '');
        $call = isset($entry['class']) ? self::className($entry['class']).($entry['type'] ?? '::').$function : $function;

        // PHP names a closure after its file's full path: "{closure:/var/www/routes/web.php:12}".
        return str_replace($root.DIRECTORY_SEPARATOR, '', $call);
    }

    /** @return array{method: string, path: string, route?: string, page?: string} */
    private static function request(Request $request): array
    {
        $described = [
            'method' => $request->getMethod(),
            'path' => '/'.ltrim($request->path(), '/'),
        ];

        $route = $request->route();
        $name = $route instanceof Route ? $route->getName() : null;

        if (is_string($name) && $name !== '' && ! str_starts_with($name, 'generated::')) {
            $described['route'] = $name;
        }

        $page = $request->hasHeader('X-Livewire') ? self::page($request) : null;

        if ($page !== null) {
            $described['page'] = $page;
        }

        return $described;
    }

    private static function page(Request $request): ?string
    {
        $referer = $request->headers->get('referer');
        $parts = is_string($referer) ? parse_url($referer) : false;

        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        $scheme = strtolower($parts['scheme']);

        if (! in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);

        if (strtolower($parts['host']) !== strtolower($request->getHost()) || $port !== (int) $request->getPort()) {
            return null;
        }

        $path = $parts['path'] ?? '/';
        $base = $request->getBasePath();

        if ($base !== '' && ($path === $base || str_starts_with($path, $base.'/'))) {
            $path = substr($path, strlen($base));
        }

        return '/'.ltrim($path, '/');
    }

    private static function realRoot(string $root): ?string
    {
        $real = realpath($root);

        return $real === false ? null : rtrim($real, '/\\');
    }

    private static function relative(string $file, ?string $root): ?string
    {
        $real = realpath($file);

        if ($real === false || $root === null) {
            return null;
        }

        $real = str_replace('\\', '/', $real);
        $root = str_replace('\\', '/', $root).'/';

        return str_starts_with($real, $root) ? substr($real, strlen($root)) : null;
    }
}

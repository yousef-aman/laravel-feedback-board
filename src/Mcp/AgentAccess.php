<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Mcp;

use Composer\InstalledVersions;
use Illuminate\Support\Str;

final class AgentAccess
{
    public static function available(): bool
    {
        return (bool) config('feedback-board.mcp.enabled', false)
            && class_exists('Laravel\\Mcp\\Server')
            && self::supports(InstalledVersions::isInstalled('laravel/mcp') ? InstalledVersions::getVersion('laravel/mcp') : null);
    }

    // Not InstalledVersions::satisfies(): it needs composer/semver, which production apps may lack.
    public static function supports(?string $version): bool
    {
        if ($version === null || ! preg_match('/^\d+\.\d+/', $version)) {
            return false;
        }

        return version_compare($version, '1.4.0.0', '>=') && version_compare($version, '2.0.0.0', '<');
    }

    public static function url(): string
    {
        $url = route('feedback-board.mcp');
        $app = parse_url((string) config('app.url'));
        $route = parse_url($url);

        if (($route['scheme'] ?? '') !== 'http' || ($app['scheme'] ?? '') !== 'https' || ($app['host'] ?? null) !== ($route['host'] ?? '')) {
            return $url;
        }

        $port = isset($app['port']) ? ':'.$app['port'] : '';

        return 'https://'.$route['host'].$port.($route['path'] ?? '').(isset($route['query']) ? '?'.$route['query'] : '');
    }

    public static function connectionName(): string
    {
        $slug = Str::slug((string) config('app.name'));

        return $slug === '' ? 'feedback-board' : 'feedback-'.$slug;
    }

    public static function claudeCommand(string $url, string $plain): string
    {
        return 'claude mcp add --transport http '.self::connectionName()." {$url} --header \"Authorization: Bearer {$plain}\"";
    }
}

<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Mcp;

use Composer\InstalledVersions;
use Illuminate\Support\Str;
use YousefAman\FeedbackBoard\Enums\AgentLevel;
use YousefAman\FeedbackBoard\Http\Middleware\AuthenticateAgentKey;
use YousefAman\FeedbackBoard\Models\FeedbackAgentKey;

final class AgentAccess
{
    public const TERMINAL_APPROVAL = false;

    public static function ceiling(): ?AgentLevel
    {
        if (! self::available()) {
            return null;
        }

        return match (config('feedback-board.mcp.outcomes')) {
            'drafts' => AgentLevel::Drafts,
            'send' => self::TERMINAL_APPROVAL ? AgentLevel::Send : AgentLevel::Drafts,
            default => null,
        };
    }

    public static function outcomesOn(): bool
    {
        return self::ceiling() !== null;
    }

    public static function key(): ?FeedbackAgentKey
    {
        $key = request()->attributes->get(AuthenticateAgentKey::ATTRIBUTE);

        return $key instanceof FeedbackAgentKey ? $key : null;
    }

    public static function level(?FeedbackAgentKey $key = null): AgentLevel
    {
        $key ??= self::key();
        $ceiling = self::ceiling();

        if ($key === null || $ceiling === null) {
            return AgentLevel::Notes;
        }

        return AgentLevel::lower($key->agentLevel(), $ceiling);
    }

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
        return self::secure(route('feedback-board.mcp'));
    }

    // Behind a TLS-terminating proxy without TrustProxies, route() yields http:// while APP_URL is https://.
    public static function secure(string $url): string
    {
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

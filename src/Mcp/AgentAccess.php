<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Mcp;

use Composer\InstalledVersions;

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
}

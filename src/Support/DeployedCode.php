<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Support;

use Illuminate\Support\Facades\Process;
use Throwable;

final class DeployedCode
{
    public static function contains(string $sha): ?bool
    {
        if (! preg_match('/^[0-9a-f]{40}([0-9a-f]{24})?$/', $sha)) {
            return null;
        }

        try {
            $result = Process::path(base_path())->timeout(10)->run(['git', 'merge-base', '--is-ancestor', $sha, 'HEAD']);
        } catch (Throwable) {
            return null;
        }

        return match ($result->exitCode()) {
            0 => true,
            1 => false,
            default => null,
        };
    }
}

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
            $git = fn (array $args) => Process::path(base_path())->timeout(10)->run(['git', ...$args]);
            $result = $git(['merge-base', '--is-ancestor', $sha, 'HEAD']);

            if ($result->exitCode() === 0) {
                return true;
            }
            if ($result->exitCode() === 1) {
                return false;
            }

            // Unknown object: git works here, but the code is not deployed.
            $tree = $git(['rev-parse', '--is-inside-work-tree']);

            return $tree->exitCode() === 0 && trim($tree->output()) === 'true' ? false : null;
        } catch (Throwable) {
            return null;
        }
    }
}

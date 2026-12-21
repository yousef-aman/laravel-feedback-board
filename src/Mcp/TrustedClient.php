<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Mcp;

use Laravel\Mcp\Enums\MetaKey;
use Laravel\Mcp\Request;

class TrustedClient
{
    public const CLIENTS = ['claude-code' => '2.1.353'];

    public function trusted(Request $request): bool
    {
        $info = ($request->meta() ?? [])[MetaKey::CLIENT_INFO->value] ?? null;

        if (! is_array($info)) {
            return false;
        }

        $name = $info['name'] ?? null;
        $version = $info['version'] ?? null;

        if (! is_string($name) || ! is_string($version) || $version === '' || strlen($version) > 100 || strlen($name) > 100) {
            return false;
        }

        $floor = self::CLIENTS[$name] ?? null;

        return $floor !== null && version_compare($version, $floor, '>=');
    }
}

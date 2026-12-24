<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use YousefAman\FeedbackBoard\Support\Ui;

class AssetController
{
    public function css(Request $request): Response
    {
        return $this->file($request, Ui::stylesheetPath(), Ui::stylesheetVersion(), 'text/css');
    }

    public function script(Request $request, string $script): Response
    {
        return $this->file($request, Ui::scriptPath($script), Ui::scriptVersion($script), 'text/javascript');
    }

    private function file(Request $request, string $path, string $version, string $type): Response
    {
        if (! is_file($path)) {
            return new Response('', 404, ['Cache-Control' => 'no-cache']);
        }

        $id = $request->query('id');
        $current = is_string($id) && hash_equals($version, $id);

        return new Response((string) file_get_contents($path), 200, [
            'Content-Type' => $type.'; charset=UTF-8',
            'X-Content-Type-Options' => 'nosniff',
            // An outdated or missing id must not pin a stale file in caches for a year.
            'Cache-Control' => $current ? 'public, max-age=31536000, immutable' : 'no-cache',
        ]);
    }
}

<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/** Whether one is the other with keys and list entries left out. */
function shortens(mixed $shown, mixed $recorded): bool
{
    if (! is_array($shown) || $shown === [] || ! is_array($recorded)) {
        return $shown === $recorded;
    }

    return collect($shown)->every(fn (mixed $value, int|string $key) => is_int($key)
        ? collect($recorded)->contains(fn (mixed $entry) => shortens($value, $entry))
        : array_key_exists($key, $recorded) && shortens($value, $recorded[$key]));
}

it('documents the report API contract', function () {
    $doc = file_get_contents(__DIR__.'/../../docs/report-api.md');

    $needles = [
        'Contract version: v1', 'api/v1/reports', '/attachments', 'feedbackBoard',
        '201', '401', '403', '404', '409', '413', '419', '422', '429',
        '30 minutes', 'max_files', 'open_until', 'page.inertia.component',
        '| `guard` |', '| `locale` |', '| `user` |', '| `signature` |',
        'Idempotency-Key', 'no-store', 'load_failed',
        '| `late` |', '| `reopened` |', '| `gone` |', '| `changed` |', '| `approver_gone` |', '| `busy` |', '| `limit` |', '| `expired` |',
    ];

    foreach ($needles as $needle) {
        expect($doc)->toContain($needle);
    }
});

it('names every route of the API', function () {
    $doc = file_get_contents(__DIR__.'/../../docs/report-api.md');
    $routes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route) => str_starts_with((string) $route->getName(), 'feedback-board.api.v1.'));

    expect($routes)->not->toBeEmpty();

    foreach ($routes as $route) {
        expect($doc)->toContain('| `'.$route->methods()[0].' '.Str::after($route->uri(), 'api/v1').'` | `'.Str::after($route->getName(), 'api.v1.').'` |');
    }
});

it('shows answers as the tests recorded them', function () {
    $root = __DIR__.'/../../';
    preg_match_all('/<!-- (tests\/contract\/[a-z-]+\.json) -->\n```json\n(.+?)\n```/s', file_get_contents($root.'docs/report-api.md'), $examples, PREG_SET_ORDER);

    expect($examples)->not->toBeEmpty();

    foreach ($examples as [, $file, $json]) {
        $shown = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        $recorded = json_decode(file_get_contents($root.$file), true, flags: JSON_THROW_ON_ERROR);

        // A config document is shown as its PHP method returns it, without `data`.
        if (! array_key_exists('data', $shown)) {
            $recorded = $recorded['data'] ?? $recorded;
        }

        expect(shortens($shown, $recorded))->toBeTrue($file);
    }
});

it('shows the three set-up steps in the README', function () {
    $readme = file_get_contents(__DIR__.'/../../README.md');

    foreach ([
        'npm install ./vendor/yousefaman/laravel-feedback-board/ui',
        'FeedbackBoard::reportConfig()',
        '@yousefaman/feedback-board-ui/inertia',
        'docs/report-api.md',
    ] as $needle) {
        expect($readme)->toContain($needle);
    }
});

it('gives the README snippets of the React button the imports they need', function () {
    $readme = file_get_contents(__DIR__.'/../../README.md');
    $start = strpos($readme, '#### Inertia + React apps');
    $section = substr($readme, $start, strpos($readme, '### 2. Tell the package', $start) - $start);

    expect($section)->toContain("use YousefAman\\FeedbackBoard\\Facades\\FeedbackBoard;\n\n'feedbackBoard' => fn () => FeedbackBoard::reportConfig(),")
        ->and($section)->toContain("import path from 'node:path';");
});

it('no longer promises the hub', function () {
    $readme = file_get_contents(__DIR__.'/../../README.md');

    expect($readme)->not->toContain('developer hub')
        ->and($readme)->toContain('Receiving signed reports from another system is planned — see the [Roadmap](#roadmap).')
        ->and($readme)->toContain('Shipped in 1.1: report context and the MCP server. Shipped in 1.2: the report API and the React button for Inertia apps.')
        ->and($readme)->toContain('Planned: receiving signed reports from another system, and a plugin for Filament\'s React panels.');
});

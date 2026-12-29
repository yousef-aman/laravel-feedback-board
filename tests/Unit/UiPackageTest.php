<?php

use YousefAman\FeedbackBoard\Support\Icons;

function uiRoot(): string
{
    return dirname(__DIR__, 2).'/ui';
}

it('ships the UI as a package with peer dependencies only', function () {
    $package = json_decode(file_get_contents(uiRoot().'/package.json'), true, flags: JSON_THROW_ON_ERROR);

    expect($package['name'])->toBe('@yousefaman/feedback-board-ui')
        ->and($package['type'])->toBe('module')
        ->and($package)->not->toHaveKeys(['dependencies', 'devDependencies'])
        ->and($package['peerDependencies'])->toBe(['@inertiajs/react' => '^2.0.0 || ^3.0.0', 'react' => '^18.2.0 || ^19.0.0', 'react-dom' => '^18.2.0 || ^19.0.0'])
        ->and($package['peerDependenciesMeta'])->toBe(['@inertiajs/react' => ['optional' => true]])
        ->and(array_keys($package['exports']))->toBe(['./core', './react', './inertia'])
        ->and(uiRoot().'/core/index.ts')->toBeFile();
});

it('points every export at an index file in its own folder', function () {
    $package = json_decode(file_get_contents(uiRoot().'/package.json'), true, flags: JSON_THROW_ON_ERROR);

    expect($package['exports'])->not->toBeEmpty();

    foreach ($package['exports'] as $key => $target) {
        expect($key)->toMatch('#^\./[a-z]+$#')
            ->and($target)->toBeIn(["{$key}/index.ts", "{$key}/index.tsx"])
            ->and(uiRoot().'/'.substr($target, 2))->toBeFile();
    }
});

it('copies its icons from the PHP icon set', function () {
    $source = file_get_contents(uiRoot().'/core/icons.ts');
    preg_match_all("/^export const ([A-Z_]+) = ('[^']+')$/m", $source, $shared);
    $source = strtr($source, array_combine(array_map(fn (string $name) => ": {$name},", $shared[1]), array_map(fn (string $path) => ": {$path},", $shared[2])));
    preg_match_all("/^\s*'([a-z0-9-]+)': '([^']+)',$/m", $source, $found, PREG_SET_ORDER);
    $icons = array_column($found, 2, 1);

    expect(array_keys($icons))->toBe([
        'chat-bubble-left-right', 'chat-bubble-oval-left-ellipsis', 'link', 'photo', 'x-mark', 'arrow-down-tray', 'arrow-up-tray', 'bars-2', 'bell', 'calendar', 'check-circle',
        'clock', 'code-bracket', 'document', 'ellipsis-horizontal-circle', 'exclamation-triangle', 'home', 'information-circle',
        'light-bulb', 'lock-closed', 'paper-airplane', 'paper-clip', 'pencil', 'plus', 'question-mark-circle', 'queue-list',
    ]);

    foreach ($icons as $name => $path) {
        expect($path)->toBe(Icons::path($name));
    }
});

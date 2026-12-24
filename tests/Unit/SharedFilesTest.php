<?php

use Illuminate\Support\Facades\Process;

it('keeps the copies in the Rust and Go packages up to date', function () {
    $result = Process::path(dirname(__DIR__, 2))->run([PHP_BINARY, 'scripts/share-files.php', '--check']);

    expect($result->errorOutput())->toBe('')
        ->and($result->exitCode())->toBe(0);
});

it('ships every file that the Filament components import', function () {
    $folder = dirname(__DIR__, 2).'/ui/filament';
    $manifest = json_decode(file_get_contents($folder.'/package.json'), true, flags: JSON_THROW_ON_ERROR);
    preg_match_all("/from '([^']+)'/", file_get_contents($folder.'/components.tsx'), $imports);

    expect($manifest['files'])->toBe(['components.tsx'])
        ->and(array_unique($imports[1]))->toBe(array_keys($manifest['peerDependencies']));
});

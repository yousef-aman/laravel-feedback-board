<?php

use Illuminate\Support\Facades\Process;

it('keeps the copies in the Rust and Go packages up to date', function () {
    $result = Process::path(dirname(__DIR__, 2))->run([PHP_BINARY, 'scripts/share-files.php', '--check']);

    expect($result->errorOutput())->toBe('')
        ->and($result->exitCode())->toBe(0);
});

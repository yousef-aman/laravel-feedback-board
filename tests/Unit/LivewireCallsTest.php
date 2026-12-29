<?php

/** The calls to the server in a view that leave a refusal to Alpine. */
function callsWithoutCatch(string $view): array
{
    $parens = '(\((?:[^()]++|(?1))*\))';
    preg_match_all('/\$wire\.(?:\$?\w+'.$parens.'|\{\{ \$close \}\})|\{\{ \$save \}\}/', $view, $calls, PREG_OFFSET_CAPTURE);
    $left = [];

    foreach ($calls[0] as [$call, $at]) {
        // An upload has callbacks of its own, $set is only used without a request, and plan-form adds the catch to its `save`.
        if (preg_match('/^\$wire\.(?:upload|cancelUpload|\$set)\(/', $call) === 1 || str_ends_with(substr($view, 0, $at), ' save="')) {
            continue;
        }

        if (preg_match('/^(?:\.then'.$parens.'|(?: : \$wire\.\w+\(\))?\))?\.catch\(\(\) => \{\}\)/', substr($view, $at + strlen($call))) !== 1) {
            $left[] = $call;
        }
    }

    return $left;
}

// Livewire 4 rejects the promise of a call that failed, for example after the session ended.
it('takes the refusal of every call from Alpine to the server', function () {
    $left = [];
    $views = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__.'/../../resources/views', FilesystemIterator::SKIP_DOTS));

    foreach ($views as $view) {
        foreach (callsWithoutCatch(file_get_contents($view->getPathname())) as $call) {
            $left[] = $view->getFilename().': '.$call;
        }
    }

    expect($left)->toBe([]);
});

it('finds a call that leaves its refusal to Alpine', function (string $view, int $found) {
    expect(callsWithoutCatch($view))->toHaveCount($found);
})->with([
    'a call' => ['x-on:click="$wire.close()"', 1],
    'a call in brackets' => ['x-on:click="true && ($wire.close())"', 1],
    'one of two' => ['x-on:click="a ? $wire.open(f(1)) : $wire.close().catch(() => {})"', 1],
    'an answer that is used' => ['x-on:click="$wire.add(1).then((done) => { done && f(); })"', 1],
    'a caught call' => ['x-on:click="$wire.open({{ f($id) }}).catch(() => {})"', 0],
    'two caught calls' => ['x-on:click="(a ? $wire.note() : $wire.reply()).catch(() => {})"', 0],
    'a caught answer' => ['x-on:click="$wire.add(1).then((done) => { f(done); }).catch(() => {})"', 0],
]);

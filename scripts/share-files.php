<?php

declare(strict_types=1);

// Copies what the Rust and Go packages take from resources/ into rust/ and go/: the built screens, the words for
// relative times, and the translations as JSON. Run it after any of them changes: php scripts/share-files.php
// With --check it writes nothing and fails when a copy is not what resources/ gives.

const PACKAGES = ['rust', 'go'];

$root = dirname(__DIR__);
$check = in_array('--check', $argv, true);
$files = [];

foreach (['dist', 'time'] as $folder) {
    foreach (glob("{$root}/resources/{$folder}/*") as $file) {
        $files[$folder.'/'.basename($file)] = file_get_contents($file);
    }
}

foreach (glob("{$root}/resources/lang/*/feedback-board.php") as $file) {
    $files['lang/'.basename(dirname($file)).'.json'] = json_encode(
        require $file,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
    )."\n";
}

$stale = [];

foreach (PACKAGES as $package) {
    $kept = [];

    foreach ($files as $name => $contents) {
        $path = "{$root}/{$package}/{$name}";
        $kept[] = $path;

        if (is_file($path) && file_get_contents($path) === $contents) {
            continue;
        }

        $stale[] = "{$package}/{$name}";

        if (! $check) {
            is_dir(dirname($path)) || mkdir(dirname($path), 0777, true);
            file_put_contents($path, $contents);
        }
    }

    foreach (array_diff(glob("{$root}/{$package}/{dist,lang,time}/*", GLOB_BRACE), $kept) as $path) {
        $stale[] = substr($path, strlen($root) + 1).' (no longer in resources/)';

        if (! $check) {
            unlink($path);
        }
    }
}

if ($check && $stale !== []) {
    fwrite(STDERR, "Run php scripts/share-files.php and commit the result. Not up to date:\n- ".implode("\n- ", $stale)."\n");
    exit(1);
}

echo $check
    ? count($files).' files are the same in '.implode('/ and ', PACKAGES)."/.\n"
    : count($stale)." copies written.\n";

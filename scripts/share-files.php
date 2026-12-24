<?php

declare(strict_types=1);

// Copies what the Rust and Go packages share into rust/ and go/: the built screens, the words for relative times, the
// translations as JSON, and the components for Filament. Run it after any of them changes: php scripts/share-files.php
// With --check it writes nothing and fails when a copy differs.

const PACKAGES = ['rust', 'go'];

$root = dirname(__DIR__);
$check = in_array('--check', $argv, true);
$files = [];

foreach (['dist' => 'resources/dist', 'time' => 'resources/time', 'ui' => 'ui/filament'] as $folder => $source) {
    foreach (glob("{$root}/{$source}/*") as $file) {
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

    foreach (array_diff(glob("{$root}/{$package}/{dist,lang,time,ui}/*", GLOB_BRACE), $kept) as $path) {
        $stale[] = substr($path, strlen($root) + 1).' (no longer shared)';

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

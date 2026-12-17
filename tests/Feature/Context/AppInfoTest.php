<?php

use YousefAman\FeedbackBoard\Context\AppInfo;

const FB_SHA = '3f2a9c1e5b7d4a6c8e0f1a2b3c4d5e6f70819293';

function fbTempRoot(): string
{
    $root = sys_get_temp_dir().'/fb-appinfo-'.bin2hex(random_bytes(6));
    mkdir($root);

    return $root;
}

function fbWrite(string $root, string $relative, string $contents): void
{
    $path = $root.'/'.$relative;
    is_dir(dirname($path)) || mkdir(dirname($path), 0777, true);
    file_put_contents($path, $contents);
}

function fbRemove(string $path): void
{
    if (is_dir($path) && ! is_link($path)) {
        foreach (array_diff(scandir($path), ['.', '..']) as $entry) {
            fbRemove($path.'/'.$entry);
        }
        rmdir($path);
    } elseif (file_exists($path) || is_link($path)) {
        unlink($path);
    }
}

beforeEach(function () {
    $this->root = fbTempRoot();
});

afterEach(function () {
    fbRemove($this->root);
});

it('reports the stack and the environment', function () {
    $info = (new AppInfo($this->root))->collect();

    expect($info['stack'])->toBe([
        'language' => 'php',
        'language_version' => PHP_VERSION,
        'framework' => 'laravel',
        'framework_version' => app()->version(),
    ])->and($info['environment'])->toBe('testing');
});

it('uses the configured version', function () {
    config()->set('feedback-board.context.app_version', '  2.4.1  ');

    expect((new AppInfo($this->root))->collect()['version'])->toBe('2.4.1');
});

it('cuts a configured version at 64 characters', function () {
    config()->set('feedback-board.context.app_version', str_repeat('a', 100));

    expect((new AppInfo($this->root))->collect()['version'])->toBe(str_repeat('a', 64));
});

it('reads the commit of a branch', function () {
    fbWrite($this->root, '.git/HEAD', "ref: refs/heads/main\n");
    fbWrite($this->root, '.git/refs/heads/main', FB_SHA."\n");

    expect((new AppInfo($this->root))->collect()['version'])->toBe('3f2a9c1');
});

it('reads the commit from packed-refs', function () {
    fbWrite($this->root, '.git/HEAD', "ref: refs/heads/main\n");
    fbWrite($this->root, '.git/packed-refs', "# pack-refs with: peeled\n".FB_SHA." refs/heads/main\n");

    expect((new AppInfo($this->root))->collect()['version'])->toBe('3f2a9c1');
});

it('reads a detached HEAD', function () {
    fbWrite($this->root, '.git/HEAD', FB_SHA."\n");

    expect((new AppInfo($this->root))->collect()['version'])->toBe('3f2a9c1');
});

it('leaves the version out without a repository', function () {
    expect(array_key_exists('version', (new AppInfo($this->root))->collect()))->toBeFalse();
});

it('leaves the version out with a dangling ref', function () {
    fbWrite($this->root, '.git/HEAD', "ref: refs/heads/gone\n");

    expect(array_key_exists('version', (new AppInfo($this->root))->collect()))->toBeFalse();
});

it('leaves the version out with a garbage HEAD', function () {
    fbWrite($this->root, '.git/HEAD', "not a commit\n");

    expect(array_key_exists('version', (new AppInfo($this->root))->collect()))->toBeFalse();
});

it('ignores a ref that climbs out of the git directory', function () {
    fbWrite($this->root, '.git/HEAD', "ref: refs/../../secret\n");
    fbWrite($this->root, 'secret', FB_SHA."\n");

    expect(array_key_exists('version', (new AppInfo($this->root))->collect()))->toBeFalse();
});

it('ships the context defaults in the config file', function () {
    $config = require __DIR__.'/../../../config/feedback-board.php';

    expect($config['context']['enabled'])->toBeTrue()
        ->and($config['context']['errors'])->toMatchArray(['enabled' => false, 'window' => 15, 'max' => 3]);
});

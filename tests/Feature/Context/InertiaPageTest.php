<?php

use YousefAman\FeedbackBoard\Context\InertiaPage;

beforeEach(function () {
    $this->root = realpath(__DIR__.'/../../Fixtures/Context/inertia-app');
    $this->pages = new InertiaPage($this->root);
});

it('finds a page in the fallback directories', function () {
    expect($this->pages->resolve('settings/profile'))->toBe(['component' => 'settings/profile', 'file' => 'resources/js/pages/settings/profile.tsx'])
        ->and($this->pages->resolve('Orders/Edit'))->toBe(['component' => 'Orders/Edit', 'file' => 'resources/js/Pages/Orders/Edit.vue']);
});

it('finds a page through inertia-laravel 3 config', function () {
    config()->set('inertia.pages.paths', [$this->root.'/custom/pages']);

    expect($this->pages->resolve('Dashboard'))->toBe(['component' => 'Dashboard', 'file' => 'custom/pages/Dashboard.jsx']);
});

it('finds a page through inertia-laravel 2 config', function (string $key) {
    config()->set($key, [$this->root.'/custom/pages']);

    expect($this->pages->resolve('Dashboard'))->toBe(['component' => 'Dashboard', 'file' => 'custom/pages/Dashboard.jsx']);
})->with(['inertia.page_paths', 'inertia.testing.page_paths']);

it('honours the configured extensions', function () {
    config()->set('inertia.pages.extensions', ['vue']);

    expect($this->pages->resolve('settings/profile'))->toBeNull()
        ->and($this->pages->resolve('Orders/Edit'))->not->toBeNull();
});

it('works with no Inertia config at all', function () {
    expect(config('inertia'))->toBeNull()
        ->and($this->pages->resolve('settings/profile'))->not->toBeNull();
});

it('skips config values that are not lists of strings', function () {
    config()->set('inertia.pages.paths', 'x');
    config()->set('inertia.page_paths', [null, 5]);
    config()->set('inertia.pages.extensions', 'tsx');

    expect($this->pages->resolve('settings/profile')['file'])->toBe('resources/js/pages/settings/profile.tsx');
});

it('leaves out a name with no file', function () {
    expect($this->pages->resolve('settings/missing'))->toBeNull();
});

it('refuses names outside the allowed shape', function (?string $name) {
    expect($this->pages->resolve($name))->toBeNull();
})->with([null, '', '/settings/profile', '../outside', 'settings/../../outside', 'settings//profile', './settings/profile', 'settings\\profile', 'settings/profile.tsx/..', 'a b', 'ملف', 'x<script>', str_repeat('a', 256)]);

it('refuses a page directory that leads outside the root', function () {
    config()->set('inertia.pages.paths', [dirname($this->root)]);

    expect($this->pages->resolve('outside'))->toBeNull();
});

it('does not treat a sibling directory with the same prefix as inside the root', function () {
    $other = $this->root.'-other';
    mkdir($other.'/pages', 0777, true);
    touch($other.'/pages/Leak.tsx');
    config()->set('inertia.pages.paths', [$other.'/pages']);

    try {
        expect($this->pages->resolve('Leak'))->toBeNull();
    } finally {
        unlink($other.'/pages/Leak.tsx');
        rmdir($other.'/pages');
        rmdir($other);
    }
});

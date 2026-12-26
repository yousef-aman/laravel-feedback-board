<?php

use Illuminate\Support\Facades\{Blade, Lang, Log, Route, URL, View, Vite};
use Illuminate\Support\Str;
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Models\FeedbackItem;
use YousefAman\FeedbackBoard\Support\Ui;
use YousefAman\FeedbackBoard\Tests\Fixtures\InertiaStandIn;
use YousefAman\FeedbackBoard\Tests\TestUser;

const PUBLISHED_VIEWS = __DIR__.'/../Fixtures/published-views';

/** Signs in a visitor: 'form' may report, 'reports' only follows an earlier report, 'nothing' has neither, null is a guest. */
function sharedScreensVisitor(?string $access): void
{
    if ($access === null) {
        return;
    }

    $user = TestUser::create(['name' => 'Lena', 'email' => 'lena@x.com']);
    test()->actingAs($user);

    if ($access !== 'form') {
        FeedbackBoard::resolveReportersUsing(fn () => false);
    }

    if ($access === 'reports') {
        FeedbackItem::factory()->for($user, 'reporter')->create();
    }
}

function sharedLauncher(): string
{
    return Blade::render('<x-feedback-board::launcher />');
}

/** The configuration as a browser reads it: up to the first closing script tag. */
function sharedConfiguration(string $html): ?array
{
    return preg_match('#<script type="application/json">(.*?)</script>#is', $html, $json) === 1
        ? json_decode($json[1], true, flags: JSON_THROW_ON_ERROR)
        : null;
}

function inInertiaApp(array $props = []): void
{
    InertiaStandIn::$shared = ['errors' => (object) [], ...$props];
}

function withSecondSessionGuard(): void
{
    config()->set('auth.guards.client', ['driver' => 'session', 'provider' => 'users']);
}

beforeAll(fn () => class_exists('Inertia\Inertia') || class_alias(InertiaStandIn::class, 'Inertia\Inertia'));

beforeEach(fn () => config()->set('feedback-board.screens', 'shared'));

afterEach(function () {
    InertiaStandIn::$shared = [];
    Str::createRandomStringsNormally();
});

describe('the setting', function () {
    it('is off unless it says shared', function (mixed $value, bool $shared) {
        config()->set('feedback-board.screens', $value);

        expect(Ui::sharedScreens())->toBe($shared);
    })->with([
        ['shared', true],
        [' Shared ', true],
        ['SHARED', true],
        ['livewire', false],
        ['react', false],
        ['', false],
        [null, false],
        [true, false],
        [['shared'], false],
    ]);

    it('ships as livewire, at the top level of the config', function () {
        expect((require __DIR__.'/../../config/feedback-board.php')['screens'])->toBe('livewire');
    });
});

describe('the launcher', function () {
    it('prints what it always printed while the setting is livewire', function (?string $access) {
        config()->set('feedback-board.screens', 'livewire');
        Str::createRandomStringsUsing(fn () => 'same');
        sharedScreensVisitor($access);

        $before = view()->file(PUBLISHED_VIEWS.'/components/launcher.blade.php')->render();
        app('livewire')->flushState();

        expect(view('feedback-board::components.launcher')->render())->toBe($before);
    })->with(['form', 'reports', 'nothing', null]);

    it('prints the element, its configuration and its script', function (string $access) {
        sharedScreensVisitor($access);

        $html = sharedLauncher();

        expect($html)->toContain(
            '<feedback-board-button class="fb-scope" data-form="'.e(Ui::scriptUrl('form')).'"'
            .' data-config="'.e(route('feedback-board.api.v1.config', ['lang' => 'en'])).'">'
        )
            ->toContain('</feedback-board-button>')
            ->toContain('<script type="module" src="'.e(Ui::scriptUrl('button')).'"></script>')
            ->not->toContain('wire:')
            ->not->toContain('x-data')
            ->and(sharedConfiguration($html))->toBe(FeedbackBoard::reportConfig())
            ->and(sharedConfiguration($html)['access'])->toBe($access);
    })->with(['form', 'reports']);

    it('prints nothing for a visitor who may not report and has no reports', function (?string $access) {
        sharedScreensVisitor($access);

        expect(trim(sharedLauncher()))->toBe('');
    })->with(['nothing', null]);

    it('loads its script once when a page has it twice', function () {
        sharedScreensVisitor('form');

        $html = Blade::render('<x-feedback-board::launcher /><main></main><x-feedback-board::launcher />');

        expect(substr_count($html, '<feedback-board-button '))->toBe(2)
            ->and(substr_count($html, '<script type="module"'))->toBe(1);
    });

    it('speaks the language of the page', function () {
        app()->setLocale('ar');
        sharedScreensVisitor('form');

        $html = sharedLauncher();

        expect($html)->toContain('data-config="'.e(route('feedback-board.api.v1.config', ['lang' => 'ar'])).'"')
            ->toContain(json_encode(__('feedback-board::feedback-board.launcher'), JSON_UNESCAPED_UNICODE))
            ->and(sharedConfiguration($html)['dir'])->toBe('rtl');
    });

    it('keeps a text that ends a script, or is not UTF-8, inside the configuration', function () {
        Lang::addLines([
            'feedback-board.launcher' => '</script><script>alert(1)</script><!--',
            'feedback-board.form.heading' => "Caf\xE9",
        ], 'en', 'feedback-board');
        sharedScreensVisitor('form');

        $html = sharedLauncher();

        expect(sharedConfiguration($html)['strings'])
            ->launcher->toBe('</script><script>alert(1)</script><!--')
            ->heading->toBe("Caf\u{FFFD}")
            ->and($html)->not->toContain('alert(1)</script>');
    });

    it('carries the Vite CSP nonce on its script', function () {
        Vite::useCspNonce('fb-nonce-123');
        sharedScreensVisitor('form');

        expect(sharedLauncher())->toContain('<script type="module" src="'.e(Ui::scriptUrl('button')).'" nonce="fb-nonce-123"></script>');
    });

    it('keeps the path of an app installed in a sub-directory', function () {
        URL::forceRootUrl('http://host.test/sub');
        sharedScreensVisitor('form');

        $html = sharedLauncher();

        expect($html)->toContain('data-form="http://host.test/sub/feedback-board/assets/form?id=')
            ->toContain('data-config="http://host.test/sub/feedback-board/api/v1/config?lang=en"')
            ->toContain('src="http://host.test/sub/feedback-board/assets/button?id=');
    });

    it('still prints on an install whose scripts were not built', function () {
        Ui::useScriptDirectory(__DIR__.'/missing');
        sharedScreensVisitor('form');

        expect(sharedLauncher())->toContain('assets/form?id=missing')->toContain('assets/button?id=missing');

        Ui::useScriptDirectory(null);
    });

    it('leaves a launcher the app published before as it is', function () {
        View::prependNamespace('feedback-board', PUBLISHED_VIEWS);
        sharedScreensVisitor('form');

        expect(sharedLauncher())->toContain('wire:submit="submit"')->not->toContain('feedback-board-button');
    });

    it('leaves out the address of its configuration where several session guards sign in', function () {
        withSecondSessionGuard();
        sharedScreensVisitor('form');

        expect(sharedLauncher())->toContain('<feedback-board-button ')->not->toContain('data-config=');
    });

    it('counts only session guards', function () {
        config()->set('auth.guards.api', ['driver' => 'token', 'provider' => 'users']);
        sharedScreensVisitor('form');

        expect(sharedLauncher())->toContain('data-config=');
    });
});

describe('the launcher in an Inertia app', function () {
    beforeEach(fn () => inInertiaApp());

    it('waits empty for a visitor without access', function (?string $access) {
        sharedScreensVisitor($access);

        $html = sharedLauncher();

        expect($html)->toContain('<feedback-board-button class="fb-scope"')
            ->toContain('data-config="'.e(route('feedback-board.api.v1.config', ['lang' => 'en'])).'"')
            ->toContain('<script type="module"')
            ->and(sharedConfiguration($html))->toBeNull();
    })->with(['nothing', null]);

    it('carries the configuration of a visitor with access', function () {
        sharedScreensVisitor('form');

        expect(sharedConfiguration(sharedLauncher()))->toBe(FeedbackBoard::reportConfig());
    });

    it('prints nothing with several session guards, and says once an hour which line is missing', function (?string $access) {
        Log::spy();
        withSecondSessionGuard();
        sharedScreensVisitor($access);

        foreach ([0, 59, 2] as $minutes) {
            $this->travel($minutes)->minutes();

            expect(trim(sharedLauncher()))->toBe('');
        }

        Log::shouldHaveReceived('warning')->twice()->withArgs(fn (string $message) => str_contains($message, "'feedbackBoard' => fn () => FeedbackBoard::reportConfig(),"));
    })->with(['form', null]);

    it('says it without a cache too', function () {
        Log::spy();
        withSecondSessionGuard();
        sharedScreensVisitor('form');
        config()->set('cache.default', 'nowhere');

        expect(trim(sharedLauncher()))->toBe('');

        Log::shouldHaveReceived('warning')->once();
    });

    it('prints with several session guards once the app shares the prop, whatever it holds', function (?string $access, mixed $prop) {
        Log::spy();
        withSecondSessionGuard();
        inInertiaApp(['feedbackBoard' => $prop]);
        sharedScreensVisitor($access);

        expect(sharedLauncher())->toContain('<feedback-board-button ')->not->toContain('data-config=');

        Log::shouldNotHaveReceived('warning');
    })->with([
        'a user' => ['form', fn () => fn () => FeedbackBoard::reportConfig()],
        'a guest' => [null, fn () => null],
    ]);
});

describe('the standalone pages', function () {
    beforeEach(function () {
        config()->set('feedback-board.authorization.developer_resolver', fn ($user) => $user->name === 'Dev');
        Route::get('login', fn () => 'login')->name('login');
    });

    it('is a small document with the element, its configuration and its script', function (string $route, string $element, string $title, string $config) {
        $this->actingAs(TestUser::create(['name' => 'Dev', 'email' => 'dev@x.com']));
        config()->set('app.name', '</script><script>alert(1)</script>');

        $html = $this->get(route($route))->assertOk()->assertHeader('Cache-Control', 'no-store, private')->getContent();

        expect($html)->toContain('<html lang="en" dir="ltr">')
            ->toContain('<meta name="viewport" content="width=device-width, initial-scale=1">')
            ->toContain('<meta name="color-scheme" content="light">')
            ->toContain('<title>'.e(__('feedback-board::feedback-board.'.$title)).'</title>')
            ->toContain('<body class="fb-scope fb-standalone" data-fb-theme="class">')
            ->toContain("<{$element} class=\"fb-scope\" standalone>")
            ->toContain("</{$element}>")
            ->toContain('<script type="module" src="'.e(Ui::scriptUrl('screens')).'"></script>')
            ->not->toContain('livewire')
            ->not->toContain('wire:')
            ->and(substr_count($html, '<link rel="stylesheet" href="'.e(Ui::stylesheetUrl()).'">'))->toBe(1)
            ->and(strpos($html, '<link rel="stylesheet"'))->toBeLessThan(strpos($html, '</head>'))
            ->and(sharedConfiguration($html))->toBe(json_decode(json_encode(FeedbackBoard::{$config}()), true));
    })->with([
        'my reports' => ['feedback-board.page', 'feedback-board-reports', 'board.my_reports', 'reportsConfig'],
        'board' => ['feedback-board.board.page', 'feedback-board-kanban', 'board.title', 'boardConfig'],
    ]);

    it('answers each visitor as the Livewire pages do', function (string $route, ?string $access, int $status) {
        sharedScreensVisitor($access);

        foreach (['livewire', 'shared'] as $screens) {
            config()->set('feedback-board.screens', $screens);

            $this->get(route($route))->assertStatus($status);
        }
    })->with([
        'my reports, may report' => ['feedback-board.page', 'form', 200],
        'my reports, only follows' => ['feedback-board.page', 'reports', 200],
        'my reports, no access' => ['feedback-board.page', 'nothing', 403],
        'my reports, guest' => ['feedback-board.page', null, 302],
        'board, not a developer' => ['feedback-board.board.page', 'form', 403],
        'board, guest' => ['feedback-board.board.page', null, 302],
    ]);

    it('speaks the language and wears the theme of the app', function () {
        app()->setLocale('ar');
        config()->set('feedback-board.ui.theme', 'system');
        sharedScreensVisitor('form');

        $html = $this->get(route('feedback-board.page'))->assertOk()->getContent();

        expect($html)->toContain('<html lang="ar" dir="rtl">')
            ->toContain('<meta name="color-scheme" content="light dark">')
            ->toContain('data-fb-theme="system"')
            ->and(sharedConfiguration($html))->dir->toBe('rtl')->locale->toBe('ar')->theme->toBe('system');
    });

    it('carries the Vite CSP nonce on its stylesheet and its script', function () {
        Vite::useCspNonce('fb-nonce-123');
        sharedScreensVisitor('form');

        expect($this->get(route('feedback-board.page'))->getContent())
            ->toContain('<link rel="stylesheet" href="'.e(Ui::stylesheetUrl()).'" nonce="fb-nonce-123">')
            ->toContain('<script type="module" src="'.e(Ui::scriptUrl('screens')).'" nonce="fb-nonce-123"></script>');
    });

    it('gives the screens the CSRF token of an app that sends no XSRF-TOKEN cookie', function () {
        sharedScreensVisitor('form');

        expect($this->withSession(['_token' => 'page-token'])->get(route('feedback-board.page'))->getContent())
            ->toContain('<meta name="csrf-token" content="page-token">');
    });
});

it('resets what a page hands down to a shadow root before it takes the font back', function () {
    expect(file_get_contents(Ui::stylesheetPath()))->toMatch('/\n\.fb-root \{\n    all: initial;[^}]*\n    font: inherit;/')
        ->toMatch('/\n\.fb-root\[hidden\] \{\n    display: none;/');
});

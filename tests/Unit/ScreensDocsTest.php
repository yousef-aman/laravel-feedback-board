<?php

declare(strict_types=1);

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\{Blade, File, Route};
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Support\Ui;
use YousefAman\FeedbackBoard\Tests\TestUser;

function packageFile(string $path): string
{
    return file_get_contents(__DIR__.'/../../'.$path);
}

/** The code blocks of docs/screens.md in a language that contain a text. */
function screensSnippets(string $language, string $with = ''): array
{
    preg_match_all("/^```{$language}\n(.+?)\n```$/ms", packageFile('docs/screens.md'), $blocks);
    $found = array_values(array_filter($blocks[1], fn (string $code) => str_contains($code, $with)));

    expect($found)->not->toBeEmpty();

    return $found;
}

it('names the setting as the config has it', function () {
    expect(packageFile('config/feedback-board.php'))->toContain("'screens' => env('FEEDBACK_BOARD_SCREENS', 'livewire')")
        ->and(screensSnippets('dotenv'))->toBe(['FEEDBACK_BOARD_SCREENS=shared'])
        ->and(packageFile('README.md'))->toContain('docs/screens.md')->toContain('FEEDBACK_BOARD_SCREENS');
});

it('names the elements, the events and the part of the scripts', function () {
    $doc = packageFile('docs/screens.md');
    $scripts = implode('', array_map(file_get_contents(...), glob(__DIR__.'/../../ui/elements/*.ts*')));
    preg_match_all("/define\('([a-z-]+)'/", $scripts, $defined);
    preg_match_all('/<(feedback-board-[a-z]+)/', $doc, $shown);

    // The button's own element is what the launcher prints; a page only styles it.
    expect([...array_unique($shown[1]), 'feedback-board-button'])->toEqualCanonicalizing($defined[1])
        ->and($doc)->toContain('feedback-board-button::part(launcher)')
        ->and($scripts)->toContain("part: 'launcher'")->toContain("hasAttribute('standalone')")->toContain("hasAttribute('no-heading')");

    preg_match_all('/feedback-board:[a-z]+/', $doc, $events);

    foreach (array_unique($events[0]) as $event) {
        expect($scripts)->toContain("'{$event}'");
    }

    expect(packageFile('ui/react/ReportButton.tsx'))->toContain('feedback-board:sent');
});

it('shows launchers that print the shared button', function () {
    config()->set('feedback-board.screens', 'shared');
    $this->actingAs(TestUser::create(['name' => 'Lena']));

    foreach (array_filter(screensSnippets('blade'), fn (string $code) => ! str_contains($code, '<feedback-board-')) as $snippet) {
        app('livewire')->flushState();

        expect(Blade::render($snippet))->toContain('<feedback-board-button ')->toContain('</feedback-board-button>');
    }
});

it('embeds a screen, for the users who may open it', function (string $element, string $method) {
    config()->set('feedback-board.authorization.developer_resolver', fn ($user) => $user->name === 'Dev');
    $snippet = strtr(screensSnippets('blade', '<feedback-board-reports')[0], ['feedback-board-reports' => $element, 'reportsConfig' => $method]);

    expect(trim(Blade::render($snippet)))->toBe('');

    $this->actingAs(TestUser::create(['name' => 'Dev']));
    $html = Blade::render($snippet);

    expect(preg_match('#<script type="application/json">(.+?)</script>#s', $html, $json))->toBe(1)
        ->and(json_decode($json[1], true))->toBe(json_decode(json_encode(FeedbackBoard::{$method}()), true))
        ->and($html)->toContain("<{$element} class=\"fb-scope\">")->toContain('src="'.e(Ui::scriptUrl('screens')).'"');
})->with([
    'My reports' => ['feedback-board-reports', 'reportsConfig'],
    'the board' => ['feedback-board-kanban', 'boardConfig'],
]);

it('shows PHP that runs', function () {
    $this->actingAs(TestUser::create(['name' => 'Lena']));

    [$share] = screensSnippets('php', "'feedbackBoard' =>");
    $props = eval(str_replace("'feedbackBoard' =>", "return ['feedbackBoard' =>", $share).'];');

    expect($props['feedbackBoard']())->toBe(FeedbackBoard::reportConfig());

    $route = "use Illuminate\\Support\\Facades\\Route;\n";
    eval($route.screensSnippets('php', 'Inertia::render(')[0]);
    eval($route.str_replace('// your pages', "Route::get('orders', fn () => 'Orders');", screensSnippets('php', 'cache.headers')[0]));

    expect(collect(Route::getRoutes()->getRoutes())->first(fn ($route) => $route->uri() === 'support')?->middleware())->toBe(['auth']);
    $this->get('orders')->assertOk()->assertHeader('Cache-Control', 'no-store, private');
});

it('imports what the React package exports', function () {
    expect(preg_match("#import \{ (.+) \} from '@yousefaman/feedback-board-ui/react'#", screensSnippets('tsx')[0], $import))->toBe(1);

    foreach ([...explode(', ', str_replace('type ', '', $import[1])), 'Board'] as $name) {
        expect(packageFile('ui/react/index.ts'))->toMatch("/\{ {$name} \}/");
    }
});

it('shows the pages of a React panel with the components that the package has', function () {
    preg_match_all("/new FeedbackScreen\('([a-z-]+)', FeedbackBoard::(\w+)\(\.\.\.\)\)/", screensSnippets('php', 'new FeedbackScreen(')[0], $screens);
    preg_match_all('#vendor/yousefaman/laravel-feedback-board/([\w/]+)#', packageFile('docs/screens.md'), $folders);
    preg_match_all('/--fb-[a-z-]+/', packageFile('docs/screens.md'), $properties);

    expect(array_combine($screens[1], $screens[2]))->toBe(['feedback-board-reports' => 'reportsConfig', 'feedback-board-kanban' => 'boardConfig'])
        ->and(array_values(array_unique($folders[1])))->toBe(['ui/filament'])
        ->and(packageFile('README.md'))->toContain('docs/screens.md#filaments-react-panels');

    foreach ($screens[1] as $type) {
        expect(packageFile('ui/filament/components.tsx'))->toContain("'{$type}': screen('{$type}')");
    }

    foreach (array_unique($properties[0]) as $property) {
        expect(packageFile('ui/elements/element.ts'))->toContain("'{$property}'");
    }
});

it('lists every published view that keeps the setting from working', function () {
    preg_match_all('#`resources/views/vendor/feedback-board/([a-z/-]+\.blade\.php)`#', packageFile('docs/screens.md'), $listed);
    $switching = collect(File::allFiles(__DIR__.'/../../resources/views'))
        ->filter(fn ($file) => str_contains($file->getContents(), 'Ui::shared'))
        ->map(fn ($file) => $file->getRelativePathname())
        ->values();

    expect($listed[1])->toEqualCanonicalizing($switching->all());
});

it('still tells the truth about what the shared board lacks', function () {
    $board = implode('', array_map(file_get_contents(...), [...glob(__DIR__.'/../../ui/react/board/*.tsx'), ...glob(__DIR__.'/../../ui/react/parts/*.tsx')]));

    expect($board)->not->toMatch('/detail\.(send_github|github_queued)|destinations\.(github_issue|failed)|triage\.|runner\.|context_errors/');
});

it('quotes the texts, the browsers and the size as they are', function () {
    $doc = packageFile('docs/screens.md');
    $texts = Arr::flatten(require __DIR__.'/../../resources/lang/en/feedback-board.php');
    $build = packageFile('scripts/build-screens.mjs');

    foreach (['My reports', 'New report', 'Send to GitHub', 'Send to agent', 'Back to the app', 'This could not be loaded.'] as $text) {
        expect($doc)->toContain("\"{$text}\"")->and($texts)->toContain($text);
    }

    expect($doc)->toContain('Feedback Board shows no report button on Inertia pages')
        ->and(packageFile('src/Support/Ui.php'))->toContain('Feedback Board shows no report button on Inertia pages')
        ->and($doc)->toContain('Chrome and Edge 111, Firefox 114 and Safari 16.4')
        ->and($build)->toContain("['chrome111', 'edge111', 'firefox114', 'safari16.4']")
        ->and($doc)->toContain('less than 5 KB')
        ->and($build)->toContain("{ name: 'button', entry: 'ui/elements/button.ts', limit: 5 }")
        ->and(packageFile('package.json'))->toContain('"build": "node scripts/build-screens.mjs"');
});

<?php

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\{Gate, Lang, Schema, URL};
use Laravel\Mcp\Server;
use YousefAman\FeedbackBoard\Api\ReportPin;
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Models\FeedbackItem;
use YousefAman\FeedbackBoard\Services\AttachmentStorage;
use YousefAman\FeedbackBoard\Support\{Time, Ui};
use YousefAman\FeedbackBoard\Tests\Support\ContractScenario;
use YousefAman\FeedbackBoard\Tests\TestUser;

const SCREEN_CONFIG_KEYS = ['v', 'theme', 'dir', 'locale', 'app', 'api', 'urls', 'images', 'editor', 'time', 'strings'];

/** Every text with its dotted name. */
function screenTexts(array $config): array
{
    return Arr::dot($config['strings']);
}

function signInForScreens(string $name): TestUser
{
    $user = TestUser::create(['name' => $name]);
    test()->actingAs($user);

    return $user;
}

beforeEach(fn () => FeedbackBoard::resolveDevelopersUsing(fn ($user) => $user->name === 'Dana'));

describe('who gets one', function () {
    it('is null for a guest', function () {
        expect(FeedbackBoard::reportsConfig())->toBeNull()
            ->and(FeedbackBoard::boardConfig())->toBeNull();
    });

    it('gives no reports to a user who may not report and has none', function () {
        FeedbackBoard::resolveReportersUsing(fn () => false);
        signInForScreens('Lena');

        expect(FeedbackBoard::reportsConfig())->toBeNull();
    });

    it('gives no form to a user who only follows earlier reports', function () {
        FeedbackBoard::resolveReportersUsing(fn () => false);
        FeedbackItem::factory()->for(signInForScreens('Lena'), 'reporter')->create();

        expect(FeedbackBoard::reportsConfig())->toHaveKeys(SCREEN_CONFIG_KEYS)->toHaveKey('form', null);
    });

    it('gives the button\'s own document as the form of a user who may report', function () {
        signInForScreens('Lena');

        expect(FeedbackBoard::reportsConfig()['form'])->toBe(FeedbackBoard::reportConfig())->toHaveKey('access', 'form');
    });

    it('gives the board to developers only', function () {
        signInForScreens('Lena');
        expect(FeedbackBoard::boardConfig())->toBeNull();

        signInForScreens('Dana');

        expect(FeedbackBoard::boardConfig())->toHaveKeys(SCREEN_CONFIG_KEYS);
    });

    it('asks the gate for what the board\'s page and its endpoints ask', function (string $ability) {
        Gate::before(fn ($user, string $asked) => $asked === $ability ? false : null);
        signInForScreens('Dana');

        expect(FeedbackBoard::boardConfig())->toBeNull();
    })->with(['viewAny', 'feedback-board.manage']);
});

describe('the document', function () {
    it('has exactly the fields of its shape', function () {
        config()->set('app.name', 'Acme');
        signInForScreens('Dana');

        expect(array_keys(FeedbackBoard::reportsConfig()))->toBe([...SCREEN_CONFIG_KEYS, 'form'])
            ->and(array_keys(FeedbackBoard::boardConfig()))->toBe([...SCREEN_CONFIG_KEYS, 'agents', 'planning']);

        foreach ([FeedbackBoard::reportsConfig(), FeedbackBoard::boardConfig()] as $config) {
            expect($config)
                ->v->toBe(1)
                ->theme->toBe(Ui::theme())
                ->dir->toBe('ltr')
                ->locale->toBe('en')
                ->app->toBe(['name' => 'Acme', 'url' => 'http://localhost'])
                ->urls->toBe(['stylesheet' => Ui::stylesheetUrl()])
                ->time->toBe(Time::table('en'));
        }
    });

    it('names the editor and its texts, the same ones for the button\'s form', function () {
        app()->setLocale('ar');
        signInForScreens('Dana');

        $editor = FeedbackBoard::boardConfig()['editor'];

        expect($editor['url'])->toBe(Ui::scriptUrl('editor'))
            ->and($editor['strings'])->toHaveKey('bold', 'عريض')->each->not->toContain('feedback-board::')
            ->and(FeedbackBoard::reportsConfig()['editor'])->toBe($editor)
            ->and(FeedbackBoard::reportConfig()['editor'])->toBe($editor);
    });

    it('has no editor in an app that has not run the migration', function () {
        Schema::table('feedback_items', fn ($t) => $t->dropColumn(['description_format', 'edited_at']));
        signInForScreens('Dana');

        expect(FeedbackBoard::boardConfig()['editor'])->toBeNull()
            ->and(FeedbackBoard::reportConfig()['editor'])->toBeNull();
    });

    it('names the API and the signed page it belongs to', function () {
        signInForScreens('Dana');

        foreach ([FeedbackBoard::reportsConfig(), FeedbackBoard::boardConfig()] as $config) {
            parse_str($config['api']['query'], $query);

            expect($config['api']['url'])->toBe('http://localhost/feedback-board/api/v1')
                ->and($query)->toBe(ReportPin::query('web', 'en'))->toHaveKey('user');
        }
    });

    it('keeps a sub-directory base path in every address', function () {
        URL::forceRootUrl('https://host.test/app');
        URL::forceScheme('https');
        signInForScreens('Lena');
        $config = FeedbackBoard::reportsConfig();

        expect($config['api']['url'])->toBe('https://host.test/app/feedback-board/api/v1')
            ->and($config['app']['url'])->toBe('https://host.test/app')
            ->and($config['urls']['stylesheet'])->toStartWith('https://host.test/app/');
    });

    it('is Arabic and right-to-left under the Arabic locale', function () {
        app()->setLocale('ar');
        signInForScreens('Lena');
        $config = FeedbackBoard::reportsConfig();
        parse_str($config['api']['query'], $query);

        expect($config)->dir->toBe('rtl')->locale->toBe('ar')->time->toBe(Time::table('ar'))
            ->and($config['strings']['board']['my_reports'])->toBe(__('feedback-board::feedback-board.board.my_reports', locale: 'ar'))
            ->and($query)->toHaveKey('locale', 'ar');
    });

    it('names the language as a browser knows it', function (string $locale, string $tag, ?string $table) {
        app()->setLocale($locale);
        signInForScreens('Lena');

        expect(FeedbackBoard::reportsConfig())
            ->locale->toBe($tag)
            ->time->toBe($table === null ? null : Time::table($table));
    })->with([
        ['pt_BR', 'pt-BR', 'pt_BR'],
        ['zh_Hant_TW', 'zh-Hant-TW', 'zh_TW'],
        ['sr@latin', 'sr-Latn', 'sr_Latn'],
        ['sr_RS@cyrillic', 'sr-Cyrl-RS', 'sr_Cyrl'],
        ['ca_ES@euro', 'ca-ES', 'ca'],
        ['eo', 'eo', null],
    ]);

    it('gives the composers\' image limits', function () {
        config()->set('feedback-board.attachments', ['max_files' => 3, 'max_kb' => 512, 'allowed_mimes' => ['PDF', 'PNG', 'webp', 'txt']] + config('feedback-board.attachments'));
        signInForScreens('Lena');

        expect(FeedbackBoard::reportsConfig()['images'])->toBe(['max_files' => 3, 'max_kb' => 512, 'extensions' => ['png', 'webp']])
            ->and(app(AttachmentStorage::class)->imageMimes())->toBe(['png', 'webp']);
    });

    it('gives no image limits where no image is allowed', function () {
        config()->set('feedback-board.attachments.allowed_mimes', ['pdf', 'txt']);
        signInForScreens('Lena');

        expect(FeedbackBoard::reportsConfig()['images'])->toBeNull();
    });
});

describe('the agents', function () {
    it('are null while agents cannot connect', function () {
        signInForScreens('Dana');

        expect(FeedbackBoard::boardConfig()['agents'])->toBeNull();
    });

    it('list what a new key may do', function (string|bool|null $outcomes, array $levels) {
        if (! class_exists(Server::class)) {
            $this->markTestSkipped('laravel/mcp is not installed.');
        }

        config()->set(['feedback-board.mcp.enabled' => true, 'feedback-board.mcp.outcomes' => $outcomes, 'auth.providers.users.model' => TestUser::class]);
        signInForScreens('Dana');

        expect(FeedbackBoard::boardConfig()['agents'])->toBe(['levels' => $levels]);
    })->with([
        'notes only' => [false, ['notes']],
        'up to drafts' => ['drafts', ['notes', 'drafts']],
        'up to sending' => ['send', ['notes', 'drafts', 'send']],
    ]);
});

describe('the texts', function () {
    it('hold what the screens print, nested as in the language file', function () {
        signInForScreens('Dana');
        $english = require __DIR__.'/../../../resources/lang/en/feedback-board.php';
        $form = ['title', 'uploading', 'max_files_reached', 'file_too_large', 'file_type_not_allowed', 'error_session'];
        $whole = ['close', 'files', 'type', 'images', 'status', 'role', 'answer', 'composer', 'edit', 'standalone', 'screens'];

        expect(FeedbackBoard::reportsConfig()['strings'])->toEqual([
            ...Arr::only($english, [...$whole, 'reports', 'item']),
            'form' => Arr::only($english['form'], [...$form, 'cancel']),
            'board' => Arr::only($english['board'], ['my_reports', 'new_report', 'empty_reports']),
            'outcomes' => Arr::only($english['outcomes'], ['edit', 'save', 'cancel']),
        ])->and(FeedbackBoard::boardConfig()['strings'])->toEqual([
            ...Arr::only($english, [...$whole, 'priority', 'kanban', 'numbers', 'agents']),
            'activity' => Arr::only($english['activity'], ['someone', 'sentence']),
            'detail' => Arr::except($english['detail'], ['send_github', 'send_github_confirm', 'github_queued']),
            'outcomes' => Arr::except($english['outcomes'], ['image_type_unknown', 'gone']),
            'board' => Arr::except($english['board'], ['context_errors']),
            'form' => Arr::only($english['form'], $form),
            'item' => Arr::only($english['item'], ['description', 'no_description']),
            'plan' => Arr::except($english['plan'], ['gone']),
            'destinations' => Arr::only($english['destinations'], ['pull_request']),
        ]);
    });

    it('leave the placeholders to the browser', function () {
        signInForScreens('Dana');

        expect(screenTexts(FeedbackBoard::reportsConfig()))
            ->toHaveKey('form.max_files_reached', 'You can attach up to :count files.')
            ->toHaveKey('files.mb', ':size MB');
    });

    it('are the host\'s own where it changed them, and the fallback language\'s where a language lacks them', function () {
        Lang::addLines(['feedback-board.reports.subheading' => 'Skribu al ni'], 'eo', 'feedback-board');
        app()->setLocale('eo');
        signInForScreens('Lena');

        expect(screenTexts(FeedbackBoard::reportsConfig()))
            ->toHaveKey('reports.subheading', 'Skribu al ni')
            ->toHaveKey('reports.filter_label', __('feedback-board::feedback-board.reports.filter_label', locale: 'en'));
    });

    it('are complete in every language', function (string $locale) {
        app()->setLocale($locale);
        signInForScreens('Dana');
        $texts = [...screenTexts(FeedbackBoard::reportsConfig()), ...screenTexts(FeedbackBoard::boardConfig())];

        expect($texts)->toHaveKeys(['reports.new_reply', 'kanban.unread'])
            ->and(array_filter($texts, fn (mixed $text) => ! is_string($text) || $text === '' || str_starts_with($text, 'feedback-board::')))->toBe([]);
    })->with(['en', 'ar', 'sr_Latn', 'zh_CN', 'ckb']);
});

describe('two session guards', function () {
    it('belong to the user the page resolves', function () {
        $scenario = ContractScenario::seed();
        $this->actingAs($scenario->person('omar'), 'web')->actingAs($scenario->person('lena'), 'client');
        parse_str(FeedbackBoard::reportsConfig()['api']['query'], $query);

        expect($query)->toBe(ReportPin::query('client', 'en'))
            ->and(FeedbackBoard::boardConfig())->toBeNull();
    });
});

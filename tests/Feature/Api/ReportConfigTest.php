<?php

use Illuminate\Support\Facades\URL;
use YousefAman\FeedbackBoard\Api\ReportPin;
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Models\FeedbackItem;
use YousefAman\FeedbackBoard\Services\AttachmentStorage;
use YousefAman\FeedbackBoard\Support\Ui;
use YousefAman\FeedbackBoard\Tests\TestUser;

const REPORT_CONFIG_STRING_KEYS = [
    'launcher', 'close', 'heading', 'intro', 'type', 'title', 'title_placeholder', 'description',
    'description_placeholder', 'attachments', 'drop', 'browse', 'submit', 'cancel', 'view_reports',
    'sent_title', 'sent_ref', 'sent_body', 'follow', 'send_another', 'attachments_hint',
    'max_files_reached', 'remove_file', 'context_note', 'sending', 'error_session',
    'error_rate_limited', 'error_generic', 'uploading_files', 'attachments_failed_named',
    'file_too_large', 'file_type_not_allowed', 'size_kb', 'size_mb', 'load_failed',
];

function reportConfigQuery(array $config): array
{
    parse_str((string) parse_url($config['urls']['reports'], PHP_URL_QUERY), $query);

    return $query;
}

beforeEach(function () {
    $this->user = TestUser::create(['name' => 'Lena Hart', 'email' => 'lena@x.com']);
});

it('is null for a guest', function () {
    expect(FeedbackBoard::reportConfig())->toBeNull();
});

it('is null for a user who may not report and has no reports', function () {
    FeedbackBoard::resolveReportersUsing(fn () => false);

    expect($this->actingAs($this->user)->app->make(\YousefAman\FeedbackBoard\FeedbackBoard::class)->reportConfig())->toBeNull();
});

it('describes the form for a user who may report', function () {
    $config = $this->actingAs($this->user)->app->make(\YousefAman\FeedbackBoard\FeedbackBoard::class)->reportConfig();

    expect(array_keys($config))->toBe(['v', 'access', 'theme', 'dir', 'urls', 'attachments', 'types', 'editor', 'strings'])
        ->and($config['v'])->toBe(1)
        ->and($config['access'])->toBe('form')
        ->and($config['theme'])->toBe(Ui::theme())
        ->and($config['dir'])->toBe('ltr')
        ->and(array_keys($config['urls']))->toBe(['reports', 'my_reports', 'stylesheet'])
        ->and($config['urls']['my_reports'])->toBe(Ui::reportsUrl())
        ->and($config['urls']['stylesheet'])->toBe(Ui::stylesheetUrl())
        ->and($config['attachments'])->toBe([
            'max_files' => 10,
            'max_kb' => (new AttachmentStorage)->directLimitKb(),
            'extensions' => ['jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf', 'txt', 'log'],
        ])
        ->and($config['types'])->toHaveCount(4)
        ->and($config['types'][0])->toBe([
            'value' => 'bug',
            'label' => 'Bug',
            'hint' => "Something doesn't work as it should",
            'icon' => 'exclamation-triangle',
        ]);
});

it('lists exactly the form strings', function () {
    $strings = $this->actingAs($this->user)->app->make(\YousefAman\FeedbackBoard\FeedbackBoard::class)->reportConfig()['strings'];

    expect(array_keys($strings))->toEqualCanonicalizing(REPORT_CONFIG_STRING_KEYS)->toHaveCount(35);

    foreach ($strings as $key => $text) {
        expect($text)->toBeString()->not->toBe('')->not->toStartWith('feedback-board::');
    }
});

it('fills the server\'s placeholders and leaves the browser\'s', function () {
    $strings = $this->actingAs($this->user)->app->make(\YousefAman\FeedbackBoard\FeedbackBoard::class)->reportConfig()['strings'];

    expect($strings['attachments_hint'])->toContain('JPG, JPEG')->toContain('Up to 10 files')
        ->not->toMatch('/:(types|size|count)/')
        ->and($strings['max_files_reached'])->toBe('You can attach up to 10 files.')
        ->and($strings['remove_file'])->toBe('Remove :name')
        ->and($strings['file_too_large'])->toContain(':name')->not->toContain(':size')
        ->and($strings['file_type_not_allowed'])->toContain(':name')
        ->and($strings['attachments_failed_named'])->toContain(':names')
        ->and($strings['uploading_files'])->toContain(':current')->toContain(':total')->toContain(':percent')
        ->and($strings['size_kb'])->toBe(':size KB')
        ->and($strings['size_mb'])->toBe(':size MB');
});

it('pins the user\'s guard and the current locale in the reports URL', function () {
    $config = $this->actingAs($this->user)->app->make(\YousefAman\FeedbackBoard\FeedbackBoard::class)->reportConfig();

    expect(reportConfigQuery($config))->toBe(ReportPin::query('web', 'en'));

    $this->postJson($config['urls']['reports'], ['type' => 'bug', 'title' => 'Save fails'])->assertCreated();

    expect(FeedbackItem::sole()->isReportedBy($this->user))->toBeTrue();
});

it('gives only the reports link to a user who may not report but has reports', function () {
    FeedbackBoard::resolveReportersUsing(fn () => false);
    FeedbackItem::factory()->for($this->user, 'reporter')->create();

    $config = $this->actingAs($this->user)->app->make(\YousefAman\FeedbackBoard\FeedbackBoard::class)->reportConfig();

    expect(array_keys($config))->toBe(['v', 'access', 'theme', 'dir', 'urls', 'strings'])
        ->and($config['access'])->toBe('reports')
        ->and(array_keys($config['urls']))->toBe(['my_reports', 'stylesheet'])
        ->and($config['strings'])->toBe(['my_reports' => 'My reports']);
});

it('is Arabic and right-to-left under the Arabic locale', function () {
    app()->setLocale('ar');

    $config = $this->actingAs($this->user)->app->make(\YousefAman\FeedbackBoard\FeedbackBoard::class)->reportConfig();

    expect($config['dir'])->toBe('rtl')
        ->and($config['strings']['submit'])->toBe('إرسال البلاغ')
        ->and(reportConfigQuery($config)['locale'])->toBe('ar');
});

it('picks the context note the form would show', function () {
    $board = fn () => $this->actingAs($this->user)->app->make(\YousefAman\FeedbackBoard\FeedbackBoard::class);

    expect($board()->reportConfig()['strings']['context_note'])->toBe(__('feedback-board::feedback-board.form.context'));

    config()->set('feedback-board.context.errors.enabled', true);

    expect($board()->reportConfig()['strings']['context_note'])->toBe(__('feedback-board::feedback-board.form.context_with_errors'));

    config()->set('feedback-board.context.enabled', false);

    expect($board()->reportConfig()['strings']['context_note'])->toBe(__('feedback-board::feedback-board.form.context'));
});

it('keeps a sub-directory base path in every URL', function () {
    URL::forceRootUrl('https://host.test/app');
    URL::forceScheme('https');

    $urls = $this->actingAs($this->user)->app->make(\YousefAman\FeedbackBoard\FeedbackBoard::class)->reportConfig()['urls'];

    expect($urls)->toHaveCount(3);
    foreach ($urls as $url) {
        expect($url)->toStartWith('https://host.test/app/');
    }
});

it('is reachable through the facade', function () {
    $this->actingAs($this->user);

    expect(FeedbackBoard::reportConfig())->toBeArray()->toHaveKey('access', 'form');
});

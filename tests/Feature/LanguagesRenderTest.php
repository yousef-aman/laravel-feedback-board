<?php

use Illuminate\Support\{Arr, Str};
use YousefAman\FeedbackBoard\Enums\{FeedbackPriority, FeedbackStatus};
use YousefAman\FeedbackBoard\Models\FeedbackItem;
use YousefAman\FeedbackBoard\Notifications\FeedbackResolvedNotification;
use YousefAman\FeedbackBoard\Tests\TestUser;

beforeEach(function () {
    config()->set('feedback-board.authorization.developer_resolver', fn ($u) => $u->name === 'Dev');
    config()->set('feedback-board.notifications.channels', ['mail']);
    config()->set('mail.default', 'array');
    config()->set('mail.mailers.array', ['transport' => 'array']);
});

dataset('languages to render', [
    'German' => ['de', 'ltr'],
    'Persian' => ['fa', 'rtl'],
]);

/** A text from the language's own file. It must differ from English, which Laravel shows for a missing text. */
function languageText(string $code, string $key): string
{
    $text = fn (string $code) => Arr::get(require __DIR__."/../../resources/lang/{$code}/feedback-board.php", $key);

    expect($text($code))->toBeString($key)->and($text($code) === $text('en'))->toBeFalse($key.' reads as in English');

    return $text($code);
}

/** @param  list<string>  $keys */
function expectLanguageTexts(string $html, string $code, array $keys): void
{
    foreach ($keys as $key) {
        expect(str_contains($html, e(languageText($code, $key))))->toBeTrue($key.' is not on the page');
    }

    expect($html)->not->toContain('feedback-board::feedback-board.');
}

it('shows the reports page and an open resolved report in the language', function (string $code, string $dir) {
    [$item, $reporter] = resolvedReport();
    app()->setLocale($code);

    $html = $this->actingAs($reporter)->get(route('feedback-board.page', ['report' => $item->id]))->assertOk()->getContent();

    expect($html)->toContain('<html lang="'.$code.'" dir="'.$dir.'">')
        ->toMatch('/class="fb-scope fb-reports"[^>]* dir="'.$dir.'"/')
        ->toMatch('/class="fb-scope fb-item fb-sheet"[^>]* dir="'.$dir.'"/')
        ->toContain('<h1 class="fb-head__title">'.e(languageText($code, 'board.my_reports')).'</h1>');

    expectLanguageTexts($html, $code, [
        'reports.subheading', 'reports.columns.updated', 'form.intro', 'status.resolved',
        'item.steps_label', 'item.waiting', 'answer.question', 'answer.yes', 'answer.not_yet', 'composer.placeholder_reporter',
    ]);
})->with('languages to render');

it('shows the board in the language', function (string $code, string $dir) {
    $dev = TestUser::create(['name' => 'Dev', 'email' => 'd@x.com']);
    FeedbackItem::factory()->create(['status' => FeedbackStatus::InReview, 'priority' => FeedbackPriority::High]);
    app()->setLocale($code);

    $html = $this->actingAs($dev)->get(route('feedback-board.board.page'))->assertOk()->getContent();

    expect($html)->toContain('<html lang="'.$code.'" dir="'.$dir.'">')
        ->toMatch('/class="fb-scope fb-kanban"[^>]* dir="'.$dir.'"/')
        ->toContain('<h1 class="fb-head__title">'.e(languageText($code, 'board.title')).'</h1>');

    expectLanguageTexts($html, $code, [
        'kanban.subheading', 'kanban.filter_label', 'status.in_review', 'status.in_progress',
        'priority.high', 'board.empty_column', 'numbers.period', 'numbers.resolved_hint',
    ]);
})->with('languages to render');

it('sends the resolved e-mail in the language', function (string $code, string $dir) {
    [$item, $reporter] = resolvedReport(attributes: ['title' => 'Orders 15']);
    app()->setLocale($code);

    $reporter->notify(new FeedbackResolvedNotification($item));

    $email = app('mail.manager')->mailer('array')->getSymfonyTransport()->messages()->last()->getOriginalMessage();
    $html = (string) $email->getHtmlBody();
    $read = Str::squish(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5));
    preg_match_all('/<div[^>]*\sdir="([a-z]+)"/', $html, $dirs);

    expect($email->getSubject())->toBe(strtr(languageText($code, 'mail.resolved_subject'), [':title' => 'Orders 15']))
        ->and($dirs[1])->toBe([$dir, $dir])
        ->and((string) $email->getTextBody())->toContain(languageText($code, 'mail.resolved_line'))
        ->and($email->getSubject().$html.$email->getTextBody())->not->toContain('feedback-board::feedback-board.');

    foreach (['greeting', 'resolved_line', 'resolved_ask', 'view_report', 'link_help', 'salutation'] as $key) {
        $text = strtr(languageText($code, 'mail.'.$key), [':action' => languageText($code, 'mail.view_report')]);

        expect($read)->toContain(Str::squish($text));
    }
})->with('languages to render');

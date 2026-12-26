<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\{Gate, Notification, Schema};
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use YousefAman\FeedbackBoard\Actions\TransitionStatus;
use YousefAman\FeedbackBoard\Enums\{AuthorRole, FeedbackStatus, ReporterAnswer};
use YousefAman\FeedbackBoard\Livewire\FeedbackItemModal;
use YousefAman\FeedbackBoard\Models\FeedbackItem;
use YousefAman\FeedbackBoard\Tests\TestUser;

beforeEach(function () {
    Notification::fake();
    config()->set('feedback-board.authorization.developer_resolver', fn ($user) => $user->name === 'Dev');
});

function reportWindow(FeedbackItem $item, TestUser $user): Testable
{
    return Livewire::actingAs($user)->test(FeedbackItemModal::class, ['item' => $item]);
}

function reportWindowDom(Testable $window): DOMXPath
{
    $dom = new DOMDocument;
    libxml_use_internal_errors(true);
    $dom->loadHTML('<?xml encoding="utf-8"?>'.$window->html());
    libxml_clear_errors();

    return new DOMXPath($dom);
}

it('asks the reporter of a resolved report and thanks them for a yes', function () {
    [$item, $reporter] = resolvedReport();

    reportWindow($item, $reporter)->assertSee('Did this fix the problem?')
        ->call('confirmFixed')->assertHasNoErrors()
        ->assertDontSee('Did this fix the problem?')->assertSee('Thank you for telling us.');

    expect($item->fresh()->reporterAnswer())->toBe(ReporterAnswer::Fixed);
    reportWindow($item->fresh(), $reporter)->assertSee('Thank you for telling us.');
});

it('reopens the report on a not yet and says so for this visit only', function () {
    [$item, $reporter] = resolvedReport();

    reportWindow($item, $reporter)->set('note', 'Still broken')->call('notYet')
        ->assertHasNoErrors()
        ->assertSee('The report is open again, and the team has been told.')
        ->assertSee('Still broken')->assertSet('note', '')
        ->assertDontSee('Did this fix the problem?');

    expect($item->fresh()->status)->toBe(FeedbackStatus::InReview);
    reportWindow($item->fresh(), $reporter)->assertDontSee('The report is open again');
});

it('stops saying the report is open again once a developer has closed it', function () {
    [$item, $reporter] = resolvedReport();
    $window = reportWindow($item, $reporter)->call('notYet')->assertSee('The report is open again');
    app(TransitionStatus::class)->handle($item->fresh(), FeedbackStatus::Closed, null);

    $window->set('body', 'One more thing')->call('reply')->assertHasNoErrors()
        ->assertSee('One more thing')->assertSee('This report was closed')
        ->assertDontSee('The report is open again');
});

it('takes a not yet without a note', function () {
    [$item, $reporter] = resolvedReport();

    reportWindow($item, $reporter)->call('notYet')->assertHasNoErrors()
        ->assertSee('The report is open again, and the team has been told.');

    expect($item->fresh()->reporterAnswer())->toBe(ReporterAnswer::NotFixed)
        ->and($item->comments()->count())->toBe(0);
});

it('tells a late reporter that the report changed, and changes nothing', function (string $press) {
    [$item, $reporter] = resolvedReport();
    $window = reportWindow($item, $reporter)->set('note', 'Still broken');
    app(TransitionStatus::class)->handle($item->fresh(), FeedbackStatus::InProgress, null);

    $window->call($press)->assertSee('This report has changed since you opened it.')
        ->assertDontSee('Thank you for telling us.')
        ->assertDontSee('The report is open again')
        ->assertSeeHtml('fb-step fb-step--current" aria-current="step">')
        ->assertSee('In progress')
        ->assertSet('note', '');

    expect($item->fresh()->reporterAnswer())->toBeNull()
        ->and($item->fresh()->status)->toBe(FeedbackStatus::InProgress)
        ->and($item->comments()->count())->toBe(0);
})->with(['confirmFixed', 'notYet']);

it('moves what a late reporter typed into the reply box, unsent', function (string $press, string $body, string $note, string $kept) {
    [$item, $reporter] = resolvedReport();
    $window = reportWindow($item, $reporter)->set('body', $body)->set('note', $note);
    app(TransitionStatus::class)->handle($item->fresh(), FeedbackStatus::InProgress, null);

    $window->call($press)->assertSee('This report has changed since you opened it.')
        ->assertSet('body', $kept)->assertSet('note', '');

    expect($item->comments()->count())->toBe(0);
})->with([
    'an empty reply box' => ['notYet', '', 'Still broken', 'Still broken'],
    'a blank reply box' => ['notYet', " \n", 'Still broken', 'Still broken'],
    'a started reply' => ['notYet', 'Half a reply', 'Still broken', "Half a reply\n\nStill broken"],
    'a blank note' => ['notYet', 'Half a reply', " \n\u{00A0}", 'Half a reply'],
    'a late yes' => ['confirmFixed', 'Half a reply', '', 'Half a reply'],
]);

it('gives each late answer a line of its own, so focus moves to it again', function () {
    [$item, $reporter] = resolvedReport(now()->subHour());
    $window = reportWindow($item, $reporter);
    $move = fn (FeedbackStatus $to) => app(TransitionStatus::class)->handle($item->fresh(), $to, null);
    $key = fn () => reportWindowDom($window)->query('//*[@role="status"]')->item(0)->getAttribute('wire:key');

    $move(FeedbackStatus::InProgress);
    $move(FeedbackStatus::Resolved);
    $window->call('confirmFixed')->assertSeeInOrder(['This report has changed since you opened it.', 'Did this fix the problem?']);
    $first = $key();

    $move(FeedbackStatus::InProgress);
    $window->call('confirmFixed')->assertSee('This report has changed since you opened it.');
    $second = $key();

    $window->set('body', 'One more thing')->call('reply')->assertHasNoErrors();

    expect($second)->not->toBe($first)
        ->and($key())->toBe($second);
});

it('keeps the first of two answers', function () {
    [$item, $reporter] = resolvedReport();

    reportWindow($item, $reporter)->call('confirmFixed')->call('notYet')
        ->assertSeeInOrder(['This report has changed since you opened it.', 'Thank you for telling us.']);

    expect($item->fresh()->reporterAnswer())->toBe(ReporterAnswer::Fixed)
        ->and($item->fresh()->status)->toBe(FeedbackStatus::Resolved);
});

it('asks about the later resolution when the answer was to an earlier one', function () {
    [$item, $reporter] = resolvedReport(now()->subHour());
    $window = reportWindow($item, $reporter);
    app(TransitionStatus::class)->handle($item->fresh(), FeedbackStatus::InProgress, null);
    app(TransitionStatus::class)->handle($item->fresh(), FeedbackStatus::Resolved, null);

    $window->call('confirmFixed')
        ->assertSeeInOrder(['This report has changed since you opened it.', 'Did this fix the problem?']);
    expect($item->fresh()->reporterAnswer())->toBeNull();

    $window->call('confirmFixed')->assertSee('Thank you for telling us.')->assertDontSee('This report has changed');
    expect($item->fresh()->reporterAnswer())->toBe(ReporterAnswer::Fixed);
});

it('does not ask when the question is not open', function (Closure $report) {
    [$item, $reporter] = $report();

    reportWindow($item, $reporter)->assertOk()
        ->assertDontSee('Did this fix the problem?')->assertDontSeeHtml('confirmFixed')->assertSet('askedAt', null);
})->with([
    'resolved fourteen days ago' => [fn () => resolvedReport(now()->subDays(14))],
    'new' => [fn () => resolvedReport(attributes: ['status' => FeedbackStatus::New])],
    'in review' => [fn () => resolvedReport(attributes: ['status' => FeedbackStatus::InReview])],
    'in progress' => [fn () => resolvedReport(attributes: ['status' => FeedbackStatus::InProgress])],
    'closed' => [fn () => resolvedReport(attributes: ['status' => FeedbackStatus::Closed])],
    'declined' => [fn () => resolvedReport(attributes: ['status' => FeedbackStatus::Declined])],
    'a developer who did not send it' => [fn () => [resolvedReport()[0], TestUser::create(['name' => 'Dev', 'email' => 'dev@x.com'])]],
    'an admin the app lets do everything' => [function () {
        Gate::before(fn () => true);

        return [resolvedReport()[0], TestUser::create(['name' => 'Admin', 'email' => 'admin@x.com'])];
    }],
    "a guest's report" => [fn () => [
        resolvedReport(attributes: ['reporter_type' => null, 'reporter_id' => null])[0],
        TestUser::create(['name' => 'Dev', 'email' => 'dev@x.com']),
    ]],
    'the app forbids answering' => [function () {
        Gate::before(fn ($user, string $ability) => $ability === 'answer' ? false : null);

        return resolvedReport();
    }],
]);

it('opens and takes a reply before the migration has run, in strict mode too', function () {
    [$item, $reporter] = resolvedReport();
    Schema::table('feedback_items', fn ($t) => $t->dropColumn(['reporter_answer', 'reporter_answered_at']));
    Model::preventAccessingMissingAttributes();

    try {
        reportWindow($item->fresh(), $reporter)->assertOk()->assertDontSee('Did this fix the problem?')
            ->set('body', 'Any update?')->call('reply')->assertHasNoErrors()->assertSee('Any update?');
    } finally {
        Model::preventAccessingMissingAttributes(false);
    }

    expect($item->comments()->count())->toBe(1);
});

it('asks a developer who sent the report', function () {
    $dev = TestUser::create(['name' => 'Dev', 'email' => 'dev@x.com']);
    [$item] = resolvedReport(attributes: ['reporter_type' => $dev->getMorphClass(), 'reporter_id' => $dev->id]);

    reportWindow($item, $dev)->assertSee('Did this fix the problem?')->call('confirmFixed')->assertSee('Thank you for telling us.');
});

it('asks again after a second resolution', function () {
    [$item, $reporter] = resolvedReport();
    reportWindow($item, $reporter)->call('confirmFixed');
    app(TransitionStatus::class)->handle($item->fresh(), FeedbackStatus::InProgress, null);
    app(TransitionStatus::class)->handle($item->fresh(), FeedbackStatus::Resolved, null);

    reportWindow($item->fresh(), $reporter)->assertSee('Did this fix the problem?')->assertDontSee('Thank you for telling us.');
});

it('keeps thanking the reporter after a confirmed report is closed', function () {
    [$item, $reporter] = resolvedReport();
    reportWindow($item, $reporter)->call('confirmFixed');
    app(TransitionStatus::class)->handle($item->fresh(), FeedbackStatus::Closed, null);

    reportWindow($item->fresh(), $reporter)->assertSee('This report was closed')->assertSee('Thank you for telling us.');
});

it('thanks nobody but the reporter', function () {
    [$item] = resolvedReport(attributes: ['reporter_answer' => 'fixed']);

    reportWindow($item, TestUser::create(['name' => 'Dev', 'email' => 'dev@x.com']))->assertOk()->assertDontSee('Thank you for telling us.');
});

it('takes an answer from nobody else', function (string $press) {
    [$item, $reporter] = resolvedReport();
    $window = reportWindow($item, $reporter);

    $this->actingAs($dev = TestUser::create(['name' => 'Dev', 'email' => 'dev@x.com']));
    $window->call($press)->assertUnauthorized();
    reportWindow($item, $dev)->call($press)->assertForbidden();

    expect($item->fresh()->getAttributes())->toBe($item->getAttributes());
})->with(['confirmFixed', 'notYet']);

it('changes nothing for an admin the app lets do everything', function (string $press) {
    [$item, $reporter] = resolvedReport();
    $window = reportWindow($item, $reporter)->set('note', 'Still broken');

    Gate::before(fn () => true);
    $this->actingAs($admin = TestUser::create(['name' => 'Admin', 'email' => 'admin@x.com']));
    $window->call($press)->assertUnauthorized();
    reportWindow($item, $admin)->set('note', 'Still broken')->call($press)
        ->assertOk()->assertDontSee('Thank you for telling us.')->assertDontSee('The report is open again');

    expect($item->fresh()->getAttributes())->toBe($item->getAttributes())
        ->and($item->comments()->count())->toBe(0);
})->with(['confirmFixed', 'notYet']);

it('keeps the browser out of what was asked and answered', function (string $property, mixed $value) {
    [$item, $reporter] = resolvedReport();
    $window = reportWindow($item, $reporter)->assertSet('askedAt', $item->resolved_at->toIso8601String());

    expect(fn () => $window->set($property, $value))->toThrow(CannotUpdateLockedPropertyException::class);
})->with([['askedAt', '2026-01-01T00:00:00+00:00'], ['answerResult', 'fixed'], ['lateAnswers', 5]]);

it('leaves the question open after an ordinary reply', function () {
    [$item, $reporter] = resolvedReport();

    reportWindow($item, $reporter)->set('body', 'One more thing')->call('reply')
        ->assertHasNoErrors()->assertSee('One more thing')->assertSee('Did this fix the problem?');

    expect($item->fresh()->reporterAnswer())->toBeNull()
        ->and($item->fresh()->status)->toBe(FeedbackStatus::Resolved);
});

it('leaves an unsent reply alone when the answer is recorded', function (string $press) {
    [$item, $reporter] = resolvedReport();

    reportWindow($item, $reporter)->set('body', 'Half a reply')->set('note', 'Still broken')->call($press)
        ->assertDontSee('This report has changed')->assertSet('body', 'Half a reply')->assertSet('note', '');
})->with(['confirmFixed', 'notYet']);

it('marks the report read on an answer', function (string $press) {
    [$item, $reporter] = resolvedReport();
    $this->travel(1)->minutes();
    $item->comments()->create(['author_role' => AuthorRole::Developer, 'body' => 'Fixed.']);
    $this->travel(1)->minutes();
    expect(FeedbackItem::hasUnread()->count())->toBe(1);

    reportWindow($item, $reporter)->call($press);

    expect(FeedbackItem::hasUnread()->count())->toBe(0);
})->with(['confirmFixed', 'notYet']);

it('disables the buttons while a request runs and names the note field', function () {
    [$item, $reporter] = resolvedReport();
    $page = reportWindowDom(reportWindow($item, $reporter));
    $question = $page->query('//section[.//button[@*[name()="wire:click"]="confirmFixed"]]')->item(0);

    expect(trim($page->query('//*[@id="'.$question->getAttribute('aria-labelledby').'"]')->item(0)->textContent))->toBe('Did this fix the problem?')
        ->and($page->query('.//form[@*[name()="wire:submit"]="notYet"]//button[@type="submit"]', $question))->toHaveCount(1);

    $buttons = [];
    foreach ($page->query('.//button', $question) as $button) {
        $buttons[] = trim($button->textContent);
        expect($button->getAttribute('wire:loading.attr'))->toBe('disabled')
            ->and($button->getAttribute('wire:target'))->toBe('confirmFixed,notYet');
    }

    $label = $page->query('.//label', $question)->item(0);
    $field = $page->query('//*[@id="'.$label->getAttribute('for').'"]')->item(0);
    expect($buttons)->toBe(["Yes, it's fixed", 'Not yet', 'Send', 'Cancel'])
        ->and(trim($label->textContent))->toBe('What is still wrong? (optional)')
        ->and($field->nodeName)->toBe('textarea')
        ->and($field->getAttribute('wire:model'))->toBe('note');
});

it('announces the result and moves focus to it only after an answer', function (Closure $answered, string $text, bool $focus) {
    $page = reportWindowDom($answered());
    $lines = $page->query('//*[@role="status"]');

    expect($lines)->toHaveCount(1)
        ->and(trim($lines->item(0)->textContent))->toBe($text)
        ->and($lines->item(0)->getAttribute('tabindex'))->toBe('-1')
        ->and($lines->item(0)->getAttribute('x-init'))->toBe($focus ? '$nextTick(() => $el.focus())' : '');
})->with([
    'yes' => [fn () => reportWindow(...resolvedReport())->call('confirmFixed'), 'Thank you for telling us.', true],
    'not yet' => [fn () => reportWindow(...resolvedReport())->call('notYet'), 'The report is open again, and the team has been told.', true],
    'late' => [function () {
        [$item, $reporter] = resolvedReport();
        $window = reportWindow($item, $reporter);
        app(TransitionStatus::class)->handle($item->fresh(), FeedbackStatus::InProgress, null);

        return $window->call('confirmFixed');
    }, 'This report has changed since you opened it. This is how it stands now.', true],
    'a yes on a later visit' => [fn () => reportWindow(...resolvedReport(attributes: ['reporter_answer' => 'fixed'])), 'Thank you for telling us.', false],
]);

it('moves focus to one line when a late answer finds the report confirmed', function () {
    [$item, $reporter] = resolvedReport();
    $window = reportWindow($item, $reporter);
    $item->fresh()->forceFill(['reporter_answer' => 'fixed', 'reporter_answered_at' => now()])->save();

    $focused = reportWindowDom($window->call('confirmFixed'))->query('//*[@role="status" and @x-init]');

    expect($focused)->toHaveCount(1)
        ->and(trim($focused->item(0)->textContent))->toStartWith('This report has changed');
});

it('asks in Arabic', function () {
    app()->setLocale('ar');
    [$item, $reporter] = resolvedReport();

    reportWindow($item, $reporter)
        ->assertSee('هل انحلّت المشكلة؟')->assertSee('نعم، انحلّت')->assertSee('ليس بعد')->assertSee('ما الذي لم ينحلّ؟ (اختياري)')
        ->assertDontSee('Did this fix the problem?')->assertDontSee('Not yet');
});

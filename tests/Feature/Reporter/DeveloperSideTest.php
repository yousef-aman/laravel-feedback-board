<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\{DB, Notification, Schema};
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use YousefAman\FeedbackBoard\Actions\{AnswerResolvedReport, TransitionStatus};
use YousefAman\FeedbackBoard\Enums\{FeedbackStatus, ReporterAnswer};
use YousefAman\FeedbackBoard\Livewire\{FeedbackDetail, FeedbackKanban};
use YousefAman\FeedbackBoard\Models\FeedbackItem;

beforeEach(function () {
    config()->set('feedback-board.authorization.developer_resolver', fn ($user) => $user->email !== 'reporter@x.com');
});

/** A report whose reporter said "Not yet": in review, with the answer stored. */
function reopenedReport(): FeedbackItem
{
    return resolvedReport(attributes: ['status' => FeedbackStatus::InReview, 'resolved_at' => null, 'reporter_answer' => 'not_fixed', 'reporter_answered_at' => now()])[0];
}

it('refuses to close a card the reporter has just reopened, on the board', function () {
    [$item, $reporter] = resolvedReport();
    $board = Livewire::actingAs(outcomeDeveloper())->test(FeedbackKanban::class);
    app(AnswerResolvedReport::class)->handle($item, ReporterAnswer::NotFixed, $reporter, $item->resolved_at);
    Notification::fake();

    $board->call('moveTo', $item->id, 'closed', 'resolved')->assertSee("The reporter reopened report #{$item->id}")
        ->assertSeeHtml('<p class="fb-notice fb-notice--warning" role="alert">');

    expect($item->fresh()->status)->toBe(FeedbackStatus::InReview)
        ->and($board->viewData('columns')['in_review']->pluck('id')->all())->toBe([$item->id]);
    Notification::assertNothingSent();
});

it('drops the refusal from the board with the next move', function () {
    $item = reopenedReport();

    Livewire::actingAs(outcomeDeveloper())->test(FeedbackKanban::class)
        ->call('moveTo', $item->id, 'closed', 'resolved')->assertHasErrors('move')
        ->call('moveTo', $item->id, 'closed', 'in_review')->assertHasNoErrors()
        ->assertDontSee('The reporter reopened report');

    expect($item->fresh()->status)->toBe(FeedbackStatus::Closed);
});

it('moves the card as before when the board does not say what it showed', function (array $shown) {
    $item = reopenedReport();

    Livewire::actingAs(outcomeDeveloper())->test(FeedbackKanban::class)
        ->call('moveTo', $item->id, 'closed', ...$shown)->assertOk()->assertHasNoErrors();

    expect($item->fresh()->status)->toBe(FeedbackStatus::Closed);
})->with([
    'a view published earlier' => [[]],
    'null' => [[null]],
    'not a status' => [['nonsense']],
]);

it('lets a late move through when it was not the reporter who reopened the report', function () {
    [$item] = resolvedReport();
    $dev = outcomeDeveloper();
    $board = Livewire::actingAs($dev)->test(FeedbackKanban::class);
    $card = Livewire::actingAs($dev)->test(FeedbackDetail::class, ['item' => $item]);

    app(TransitionStatus::class)->handle($item->fresh(), FeedbackStatus::InProgress, null);
    $board->call('moveTo', $item->id, 'closed', 'resolved')->assertHasNoErrors();
    expect($item->fresh()->status)->toBe(FeedbackStatus::Closed);

    app(TransitionStatus::class)->handle($item->fresh(), FeedbackStatus::InProgress, null);
    $card->call('changeStatus', 'closed')->assertHasNoErrors();
    expect($item->fresh()->status)->toBe(FeedbackStatus::Closed);
});

it('refuses it in the card, and puts the status list back', function () {
    [$item, $reporter] = resolvedReport();
    $card = Livewire::actingAs(outcomeDeveloper())->test(FeedbackDetail::class, ['item' => $item])->assertSeeHtml('wire:key="status-0"');
    app(AnswerResolvedReport::class)->handle($item, ReporterAnswer::NotFixed, $reporter, $item->resolved_at);
    Notification::fake();

    $card->call('changeStatus', 'closed')->assertSee("The reporter reopened report #{$item->id}")
        ->assertSeeHtml('wire:key="status-1"')
        ->assertSeeHtml('<option value="in_review" selected>')
        ->assertDispatched('feedback-updated');
    expect($item->fresh()->status)->toBe(FeedbackStatus::InReview);
    Notification::assertNothingSent();

    $card->call('changeStatus', 'closed')->assertHasNoErrors()
        ->assertDontSee('The reporter reopened report')
        ->assertSeeHtml('wire:key="status-1"');
    expect($item->fresh()->status)->toBe(FeedbackStatus::Closed);
});

it('keeps the refusal in the card through a poll and a reply, until the next status change', function (string $next) {
    [$item, $reporter] = resolvedReport();
    $card = Livewire::actingAs(outcomeDeveloper())->test(FeedbackDetail::class, ['item' => $item]);
    app(AnswerResolvedReport::class)->handle($item, ReporterAnswer::NotFixed, $reporter, $item->resolved_at);
    $refusal = '<p class="fb-notice fb-notice--warning fb-cover__error" role="alert">The reporter reopened report #'.$item->id;

    $card->assertDontSeeHtml($refusal)
        ->call('changeStatus', 'closed')->assertSeeHtml($refusal)
        ->call('$refresh')->assertSeeHtml($refusal)
        ->set('body', 'Looking again')->call('reply')->assertHasNoErrors()->assertSee('Looking again')->assertSeeHtml($refusal)
        ->call('changeStatus', $next)->assertDontSeeHtml($refusal);

    expect($item->fresh()->status->value)->toBe($next);
})->with(['another status' => 'closed', 'the status it has' => 'in_review']);

it('returns the focus to the status list after a refusal only', function () {
    [$item, $reporter] = resolvedReport();
    $card = Livewire::actingAs(outcomeDeveloper())->test(FeedbackDetail::class, ['item' => $item]);
    app(AnswerResolvedReport::class)->handle($item, ReporterAnswer::NotFixed, $reporter, $item->resolved_at);

    $card->assertDontSeeHtml('$el.focus()')->call('changeStatus', 'closed');
    expect($card->html())->toMatch('/<select [^>]*wire:key="status-1"\s+x-init="\$nextTick\(\(\) => \$el\.focus\(\)\)"/');

    // The same key after a poll keeps the element, so the focus does not move again.
    $card->call('$refresh')->assertSeeHtml('wire:key="status-1"');
});

it('lets a card that has redrawn since the answer change the status', function () {
    [$item, $reporter] = resolvedReport();
    $card = Livewire::actingAs(outcomeDeveloper())->test(FeedbackDetail::class, ['item' => $item]);
    app(AnswerResolvedReport::class)->handle($item, ReporterAnswer::NotFixed, $reporter, $item->resolved_at);

    $card->call('assignToMe')->assertSee('Not fixed yet')
        ->call('changeStatus', 'closed')->assertHasNoErrors()
        ->assertSeeHtml('wire:key="status-0"');

    expect($item->fresh()->status)->toBe(FeedbackStatus::Closed);
});

it('does not let the browser say which status the card showed', function (string $property, mixed $value) {
    [$item] = resolvedReport();
    $card = Livewire::actingAs(outcomeDeveloper())->test(FeedbackDetail::class, ['item' => $item]);

    expect(fn () => $card->set($property, $value))->toThrow(CannotUpdateLockedPropertyException::class);
})->with([['shownStatus', 'in_review'], ['refusedMoves', 5], ['moveRefused', true]]);

it('shows the answer on the card and next to the status in the dialog', function (string $answer, string $label, string $color) {
    [$item] = resolvedReport(attributes: ['reporter_answer' => $answer, 'reporter_answered_at' => now()]);
    $dev = outcomeDeveloper();

    Livewire::actingAs($dev)->test(FeedbackKanban::class)
        ->assertSeeHtml('<span class="fb-badge fb-badge--'.$color.' fb-card__prio">'.$label.'</span>');
    Livewire::actingAs($dev)->test(FeedbackDetail::class, ['item' => $item])
        ->assertSeeHtml('<span class="fb-cover__answer"><span class="fb-badge fb-badge--'.$color.'">'.$label.'</span></span>');
})->with([
    'yes' => ['fixed', 'Confirmed by the reporter', 'success'],
    'not yet' => ['not_fixed', 'Not fixed yet', 'warning'],
]);

it('shows no badge without an answer', function () {
    [$item] = resolvedReport();
    $dev = outcomeDeveloper();

    foreach ([[FeedbackKanban::class, []], [FeedbackDetail::class, ['item' => $item]]] as [$component, $parameters]) {
        Livewire::actingAs($dev)->test($component, $parameters)
            ->assertSee($item->title)
            ->assertDontSee('Confirmed by the reporter')->assertDontSee('Not fixed yet')
            ->assertDontSeeHtml('fb-cover__answer');
    }
});

it('says in the card\'s activity who answered', function (ReporterAnswer $answer, string $sentence) {
    [$item, $reporter] = resolvedReport();
    app(AnswerResolvedReport::class)->handle($item, $answer, $reporter, $item->resolved_at);

    // The name is wrapped in Unicode isolates.
    Livewire::actingAs(outcomeDeveloper())->test(FeedbackDetail::class, ['item' => $item->fresh()])
        ->assertSee("\u{2068}Reporter\u{2069} ".$sentence);
})->with([
    'yes' => [ReporterAnswer::Fixed, 'confirmed the fix'],
    'not yet' => [ReporterAnswer::NotFixed, 'said the problem is not fixed yet'],
]);

it('loads the board with the same number of queries for 2 answered reports and for 10', function () {
    $dev = outcomeDeveloper();
    $seed = fn (int $reports) => FeedbackItem::factory()->count($reports)
        ->create(['status' => FeedbackStatus::Resolved, 'resolved_at' => now(), 'reporter_answer' => 'fixed', 'reporter_answered_at' => now()]);

    $queries = function (int $badges) use ($dev): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $board = Livewire::actingAs($dev)->test(FeedbackKanban::class);
        DB::disableQueryLog();
        expect(substr_count($board->html(), 'Confirmed by the reporter'))->toBe($badges);

        return count(DB::getQueryLog());
    };

    Livewire::actingAs($dev)->test(FeedbackKanban::class); // the first visit writes the developer's baseline
    $seed(2);
    $two = $queries(2);
    $seed(8);

    expect($queries(10))->toBe($two);
});

it('shows and moves a card from both places before the migration has run, in strict mode too', function () {
    [$item] = resolvedReport();
    $dev = outcomeDeveloper();
    Schema::table('feedback_items', fn ($t) => $t->dropColumn(['reporter_answer', 'reporter_answered_at']));
    Model::preventAccessingMissingAttributes();

    try {
        Livewire::actingAs($dev)->test(FeedbackKanban::class)->assertSee($item->title)
            ->call('moveTo', $item->id, 'in_progress', 'resolved')->assertOk()->assertHasNoErrors();
        expect($item->fresh()->status)->toBe(FeedbackStatus::InProgress);

        Livewire::actingAs($dev)->test(FeedbackDetail::class, ['item' => $item->fresh()])->assertSee($item->title)
            ->call('changeStatus', 'closed')->assertOk()->assertHasNoErrors();
        expect($item->fresh()->status)->toBe(FeedbackStatus::Closed);
    } finally {
        Model::preventAccessingMissingAttributes(false);
    }
});

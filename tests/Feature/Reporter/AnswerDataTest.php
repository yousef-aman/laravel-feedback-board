<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\{Event, Schema};
use YousefAman\FeedbackBoard\Actions\TransitionStatus;
use YousefAman\FeedbackBoard\Enums\{AuthorRole, FeedbackStatus};
use YousefAman\FeedbackBoard\Events\FeedbackStatusChanged;
use YousefAman\FeedbackBoard\Models\FeedbackItem;
use YousefAman\FeedbackBoard\Support\ReopenedByReporter;
use YousefAman\FeedbackBoard\Tests\TestUser;

it('keeps an answer only as long as its resolution', function (FeedbackStatus $from, FeedbackStatus $to, ?string $left) {
    [$item] = resolvedReport(attributes: ['status' => $from, 'reporter_answer' => 'fixed', 'reporter_answered_at' => now()]);

    app(TransitionStatus::class)->handle($item, $to, null);

    expect($item->fresh()->reporterAnswer()?->value)->toBe($left)
        ->and($item->fresh()->reporter_answered_at === null)->toBe($left === null);
})->with([
    'resolved again' => [FeedbackStatus::InProgress, FeedbackStatus::Resolved, null],
    'closed, then resolved' => [FeedbackStatus::Closed, FeedbackStatus::Resolved, null],
    'reopened' => [FeedbackStatus::Resolved, FeedbackStatus::InProgress, null],
    'closed, then reopened' => [FeedbackStatus::Closed, FeedbackStatus::New, null],
    'filed as closed' => [FeedbackStatus::Resolved, FeedbackStatus::Closed, 'fixed'],
    'moved between open columns' => [FeedbackStatus::InReview, FeedbackStatus::InProgress, 'fixed'],
]);

it('decides from the stored report when the caller holds an older copy', function () {
    [$old] = resolvedReport();
    $old->fresh()->forceFill(['reporter_answer' => 'fixed', 'reporter_answered_at' => now()])->save();

    app(TransitionStatus::class)->handle($old, FeedbackStatus::InProgress, null);

    expect($old->fresh()->reporterAnswer())->toBeNull()
        ->and($old->status)->toBe(FeedbackStatus::InProgress)
        ->and($old->activities()->first()->from_status)->toBe(FeedbackStatus::Resolved);
});

it('gives the caller the stored status and writes nothing when the report is already there', function () {
    Event::fake([FeedbackStatusChanged::class]);
    [$old] = resolvedReport();
    $old->fresh()->update(['status' => FeedbackStatus::InProgress]);

    app(TransitionStatus::class)->handle($old, FeedbackStatus::InProgress, null);

    expect($old->status)->toBe(FeedbackStatus::InProgress)
        ->and($old->activities()->count())->toBe(0);
    Event::assertNotDispatched(FeedbackStatusChanged::class);
});

it('keeps the counts loaded on the caller\'s copy', function () {
    [$item] = resolvedReport();
    $item->comments()->create(['author_role' => AuthorRole::Developer, 'body' => 'Fixed.']);
    $counted = FeedbackItem::withCount('comments')->findOrFail($item->id);

    app(TransitionStatus::class)->handle($counted, FeedbackStatus::InProgress, null);

    expect($counted->status)->toBe(FeedbackStatus::InProgress)
        ->and($counted->comments_count)->toBe(1);
});

it('moves a card before the migration has run, in strict mode too', function () {
    [$item, $reporter] = resolvedReport();
    Schema::table('feedback_items', fn ($t) => $t->dropColumn(['reporter_answer', 'reporter_answered_at']));
    Model::preventAccessingMissingAttributes();

    try {
        expect($item->fresh()->asksReporter($reporter))->toBeFalse()
            ->and($item->fresh()->reporterAnswer())->toBeNull();
        app(TransitionStatus::class)->handle($item->fresh(), FeedbackStatus::InProgress, null);
    } finally {
        Model::preventAccessingMissingAttributes(false);
    }

    expect($item->fresh()->status)->toBe(FeedbackStatus::InProgress);
});

it('rolls back on a table that never got the columns', function () {
    Schema::table('feedback_items', fn ($t) => $t->dropColumn(['reporter_answer', 'reporter_answered_at']));
    $columns = Schema::getColumnListing('feedback_items');

    (require __DIR__.'/../../../database/migrations/update_feedback_items_add_reporter_answer.php')->down();

    expect(Schema::getColumnListing('feedback_items'))->toBe($columns);
});

it('refuses a move from a card the reporter has just reopened', function () {
    [$item] = resolvedReport(attributes: ['status' => FeedbackStatus::InReview, 'resolved_at' => null, 'reporter_answer' => 'not_fixed']);
    $move = fn (?FeedbackStatus $shown) => app(TransitionStatus::class)->handle($item->fresh(), FeedbackStatus::Closed, null, shown: $shown);

    expect(fn () => $move(FeedbackStatus::Resolved))->toThrow(ReopenedByReporter::class)
        ->and($item->fresh()->status)->toBe(FeedbackStatus::InReview)
        ->and($move(FeedbackStatus::InReview)->status)->toBe(FeedbackStatus::Closed);
});

it('refuses that move to the column the report is already in, and hands over the stored report', function () {
    [$old] = resolvedReport();
    $old->fresh()->forceFill(['status' => FeedbackStatus::InReview, 'resolved_at' => null, 'reporter_answer' => 'not_fixed'])->save();

    expect(fn () => app(TransitionStatus::class)->handle($old, FeedbackStatus::InReview, null, shown: FeedbackStatus::Resolved))
        ->toThrow(fn (ReopenedByReporter $e) => expect($e->item)->toBe($old)
            ->and($e->item->status)->toBe(FeedbackStatus::InReview));
});

it('lets the move through without a shown status or without an answer', function (?string $answer, ?FeedbackStatus $shown) {
    [$item] = resolvedReport(attributes: ['status' => FeedbackStatus::InReview, 'resolved_at' => null, 'reporter_answer' => $answer]);

    app(TransitionStatus::class)->handle($item, FeedbackStatus::Closed, null, shown: $shown);

    expect($item->fresh()->status)->toBe(FeedbackStatus::Closed);
})->with([
    'no shown status' => ['not_fixed', null],
    'no answer' => [null, FeedbackStatus::Resolved],
]);

it('asks the reporter until the resolution is fourteen days old', function () {
    $this->freezeSecond();
    $resolved = now();
    [$item, $reporter] = resolvedReport($resolved);

    $this->travelTo($resolved->copy()->addDays(14)->subSecond());
    expect($item->asksReporter($reporter))->toBeTrue();

    $this->travelTo($resolved->copy()->addDays(14));
    expect($item->asksReporter($reporter))->toBeFalse();
});

it('asks only about a resolved report without an answer', function (array $attributes) {
    [$item, $reporter] = resolvedReport(attributes: $attributes);

    expect($item->asksReporter($reporter))->toBeFalse();
})->with([
    'new' => [['status' => FeedbackStatus::New]],
    'in review' => [['status' => FeedbackStatus::InReview]],
    'in progress' => [['status' => FeedbackStatus::InProgress]],
    'closed' => [['status' => FeedbackStatus::Closed]],
    'declined' => [['status' => FeedbackStatus::Declined]],
    'no resolution time' => [['resolved_at' => null]],
    'confirmed' => [['reporter_answer' => 'fixed']],
    'not fixed' => [['reporter_answer' => 'not_fixed']],
]);

it('asks nobody but the reporter', function () {
    [$item, $reporter] = resolvedReport();
    [$unowned] = resolvedReport(attributes: ['reporter_type' => null, 'reporter_id' => null]);
    $other = TestUser::create(['name' => 'Other', 'email' => 'other@x.com']);

    expect($item->asksReporter($reporter))->toBeTrue()
        ->and($item->asksReporter($other))->toBeFalse()
        ->and($item->asksReporter(null))->toBeFalse()
        ->and($unowned->asksReporter($reporter))->toBeFalse()
        ->and($unowned->asksReporter(null))->toBeFalse();
});

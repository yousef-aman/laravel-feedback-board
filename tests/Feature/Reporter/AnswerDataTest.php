<?php

use Illuminate\Database\Eloquent\{Model, ModelNotFoundException};
use Illuminate\Support\Facades\{DB, Event, File, Schema};
use Symfony\Component\Process\Process;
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

it('starts a move with a write to the report, then reads it', function () {
    [$item] = resolvedReport();
    DB::enableQueryLog();

    app(TransitionStatus::class)->handle($item, FeedbackStatus::InProgress, null);

    $statements = collect(DB::getQueryLog())->pluck('query')->filter(fn (string $sql) => str_contains($sql, 'feedback_items'))->values();
    expect($statements[0])->toStartWith('update')
        ->and($statements[1])->toStartWith('select');
});

it('changes nothing stored when the move is refused or already made', function (FeedbackStatus $to, ?FeedbackStatus $shown) {
    [$item] = resolvedReport(attributes: ['status' => FeedbackStatus::InReview, 'resolved_at' => null, 'reporter_answer' => 'not_fixed', 'reporter_answered_at' => now()]);
    $before = (array) DB::table('feedback_items')->find($item->id);
    $this->travel(1)->hours();

    try {
        app(TransitionStatus::class)->handle($item, $to, null, shown: $shown);
        $refused = false;
    } catch (ReopenedByReporter) {
        $refused = true;
    }

    expect($refused)->toBe($shown !== null)
        ->and((array) DB::table('feedback_items')->find($item->id))->toBe($before);
})->with([
    'refused' => [FeedbackStatus::Closed, FeedbackStatus::Resolved],
    'already there' => [FeedbackStatus::InReview, null],
]);

it('reports a move of a deleted report as not found', function () {
    [$item] = resolvedReport();
    $item->fresh()->delete();

    expect(fn () => app(TransitionStatus::class)->handle($item, FeedbackStatus::InProgress, null))->toThrow(ModelNotFoundException::class);
});

it('waits for another connection that is writing to the same SQLite file', function (string $journal) {
    $file = tempnam(sys_get_temp_dir(), 'feedback-board-lock-');
    $default = config('database.default');
    config()->set('database.connections.file', ['driver' => 'sqlite', 'database' => $file, 'prefix' => '', 'busy_timeout' => 10000, 'journal_mode' => $journal, 'synchronous' => 'off']);
    $writer = new Process([PHP_BINARY, '-r', '$db = new PDO("sqlite:".$argv[1]); $db->exec("BEGIN IMMEDIATE"); echo "writing"; usleep(100000); $db->exec("COMMIT");', $file]);

    try {
        config()->set('database.default', 'file');
        $this->artisan('migrate', ['--path' => __DIR__.'/../../../database/migrations', '--realpath' => true])->assertSuccessful();
        $item = FeedbackItem::factory()->create();

        $writer->start();
        $writer->waitUntil(fn (string $type, string $output) => str_contains($output, 'writing'));
        app(TransitionStatus::class)->handle($item, FeedbackStatus::InProgress, null);

        expect($item->fresh()->status)->toBe(FeedbackStatus::InProgress)
            ->and($writer->wait())->toBe(0);
    } finally {
        $writer->stop();
        config()->set('database.default', $default);
        DB::purge('file');
        File::delete([$file, $file.'-wal', $file.'-shm', $file.'-journal']);
    }
})->with(['delete', 'wal']);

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

<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\{DB, Event, Gate, Notification, Queue, Schema};
use YousefAman\FeedbackBoard\Actions\{AnswerResolvedReport, ReplyToFeedback, TransitionStatus};
use YousefAman\FeedbackBoard\Destinations\Support\DestinationEvent;
use YousefAman\FeedbackBoard\Enums\{ActivityAction, AuthorRole, FeedbackStatus, ReporterAnswer};
use YousefAman\FeedbackBoard\Events\{FeedbackReopened, FeedbackReplied, FeedbackStatusChanged};
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Jobs\DeliverToDestination;
use YousefAman\FeedbackBoard\Models\{FeedbackActivity, FeedbackComment, FeedbackItem};
use YousefAman\FeedbackBoard\Notifications\{ReporterReopenedNotification, ReporterRepliedNotification};
use YousefAman\FeedbackBoard\Tests\TestUser;

beforeEach(function () {
    Notification::fake();
    config()->set('feedback-board.notifications.channels', ['mail', 'database']);
    config()->set('feedback-board.authorization.developer_resolver', fn ($user) => $user->name === 'Dev');
    $this->dev = TestUser::create(['name' => 'Dev', 'email' => 'dev@x.com']);
    FeedbackBoard::notifyDevelopersUsing(fn () => [$this->dev, Notification::route('mail', 'dev@team.com')]);
});

function answer(FeedbackItem $item, ReporterAnswer $answer, Model $reporter, ?string $note = null): bool
{
    return app(AnswerResolvedReport::class)->handle($item, $answer, $reporter, $item->resolved_at, $note);
}

/** @return list<string> the events queued for a destination, in order */
function answerDeliveries(string $driver): array
{
    return Queue::pushed(DeliverToDestination::class, fn (DeliverToDestination $job) => $job->driver === $driver)
        ->map(fn (DeliverToDestination $job) => DestinationEvent::name($job->event))->values()->all();
}

it('records a yes and tells nobody', function () {
    [$item, $reporter] = resolvedReport();
    Event::fake([FeedbackStatusChanged::class, FeedbackReplied::class, FeedbackReopened::class]);

    expect(answer($item, ReporterAnswer::Fixed, $reporter))->toBeTrue();

    $item->refresh();
    expect($item->reporterAnswer())->toBe(ReporterAnswer::Fixed)
        ->and($item->reporter_answered_at)->not->toBeNull()
        ->and($item->status)->toBe(FeedbackStatus::Resolved)
        ->and($item->activities()->pluck('action')->all())->toBe([ActivityAction::ReporterConfirmed])
        ->and($item->activities()->sole()->actor_id)->toEqual($reporter->id);
    Event::assertNothingDispatched();
    Notification::assertNothingSent();
});

it("leaves the reporter's last update alone on a yes", function () {
    [$item, $reporter] = resolvedReport();
    $before = $item->reporter_activity_at;
    $this->travel(1)->hours();

    answer($item, ReporterAnswer::Fixed, $reporter);

    expect($item->fresh()->reporter_activity_at)->toEqual($before);
});

it('reopens the report on a not yet, with one notification', function (?string $note, int $comments) {
    [$item, $reporter] = resolvedReport(attributes: ['assignee_type' => TestUser::class, 'assignee_id' => 7]);

    expect(answer($item, ReporterAnswer::NotFixed, $reporter, $note))->toBeTrue();

    $item->refresh();
    $reopened = $item->activities()->where('action', ActivityAction::ReporterReopened)->sole();
    expect($item->status)->toBe(FeedbackStatus::InReview)
        ->and($item->resolved_at)->toBeNull()
        ->and($item->assignee_id)->toEqual(7)
        ->and($item->reporterAnswer())->toBe(ReporterAnswer::NotFixed)
        ->and($item->reporter_answered_at)->not->toBeNull()
        ->and($item->comments()->count())->toBe($comments)
        ->and($reopened->properties['comment_id'] ?? null)->toBe($item->comments()->value('id'))
        ->and($reopened->actor_id)->toEqual($reporter->id)
        ->and($item->activities()->where('action', ActivityAction::StatusChanged)->sole()->actor_id)->toEqual($reporter->id);
    Notification::assertSentOnDemandTimes(ReporterReopenedNotification::class, 1);
    Notification::assertSentToTimes($this->dev, ReporterReopenedNotification::class, 1);
    Notification::assertSentOnDemandTimes(ReporterRepliedNotification::class, 0);
    Notification::assertNotSentTo($this->dev, ReporterRepliedNotification::class);
    Notification::assertNothingSentTo($reporter);
})->with([['Still broken on Safari', 1], [null, 0], ["  \n\u{00A0} ", 0]]);

it('stores the note as a public comment by the reporter and hands it to the notification', function () {
    [$item, $reporter] = resolvedReport();

    answer($item, ReporterAnswer::NotFixed, $reporter, 'Still broken on Safari');

    $comment = $item->comments()->sole();
    expect($comment->body)->toBe('Still broken on Safari')
        ->and($comment->author_role)->toBe(AuthorRole::Reporter)
        ->and($comment->author_id)->toEqual($reporter->id)
        ->and($comment->is_internal)->toBeFalse();
    Notification::assertSentTo($this->dev, ReporterReopenedNotification::class, fn (ReporterReopenedNotification $notification) => $notification->item->is($item)
        && $notification->note->is($comment));
});

it('changes nothing when the question is closed', function (Closure $before, ReporterAnswer $answer) {
    [$item, $reporter] = resolvedReport(now()->subDay());
    $shown = $item->resolved_at;
    $by = $before($item->fresh(), $reporter) ?? $reporter;
    $stored = $item->fresh()->getAttributes();
    $activities = $item->activities()->count();

    expect(app(AnswerResolvedReport::class)->handle($item, $answer, $by, $shown, 'x'))->toBeFalse()
        ->and($item->fresh()->getAttributes())->toBe($stored)
        ->and($item->comments()->count())->toBe(0)
        ->and($item->activities()->count())->toBe($activities);
})->with([
    'another user' => [fn () => TestUser::create(['name' => 'Other', 'email' => 'other@x.com'])],
    'a developer' => [fn () => test()->dev],
    'an earlier yes' => [function (FeedbackItem $item, TestUser $reporter): void {
        answer($item, ReporterAnswer::Fixed, $reporter);
    }],
    'an earlier not yet' => [function (FeedbackItem $item, TestUser $reporter): void {
        answer($item, ReporterAnswer::NotFixed, $reporter);
    }],
    "a developer's move" => [function (FeedbackItem $item): void {
        app(TransitionStatus::class)->handle($item, FeedbackStatus::InProgress, test()->dev);
    }],
    'an answer to the earlier resolution' => [function (FeedbackItem $item): void {
        app(TransitionStatus::class)->handle($item, FeedbackStatus::InProgress, test()->dev);
        test()->travel(1)->hours();
        app(TransitionStatus::class)->handle($item, FeedbackStatus::Resolved, test()->dev);
    }],
    'fourteen days passed' => [function (): void {
        test()->travel(14)->days();
    }],
    'the columns are missing' => [function (): void {
        Schema::table('feedback_items', fn ($t) => $t->dropColumn(['reporter_answer', 'reporter_answered_at']));
    }],
])->with([ReporterAnswer::Fixed, ReporterAnswer::NotFixed]);

it('leaves the model it is given as it was', function (ReporterAnswer $answer) {
    [$item, $reporter] = resolvedReport();
    $before = $item->getAttributes();

    expect(answer($item, $answer, $reporter, 'x'))->toBeTrue()
        ->and($item->getAttributes())->toBe($before);
})->with([ReporterAnswer::Fixed, ReporterAnswer::NotFixed]);

it('starts with a write to the report, before any other statement', function (ReporterAnswer $answer) {
    [$item, $reporter] = resolvedReport();
    DB::enableQueryLog();

    answer($item, $answer, $reporter, 'x');

    expect(DB::getQueryLog()[0]['query'])->toStartWith('update '.DB::getQueryGrammar()->wrapTable('feedback_items').' set ');
})->with([ReporterAnswer::Fixed, ReporterAnswer::NotFixed]);

it('undoes every step when one of them fails', function () {
    [$item, $reporter] = resolvedReport();
    $stored = $item->getAttributes();
    // The last write of a "Not yet".
    FeedbackActivity::creating(fn (FeedbackActivity $activity) => $activity->action === ActivityAction::ReporterReopened
        ? throw new RuntimeException('The last write failed.')
        : null);

    expect(fn () => answer($item, ReporterAnswer::NotFixed, $reporter, 'Still broken'))->toThrow(RuntimeException::class, 'The last write failed.')
        ->and($item->fresh()->getAttributes())->toBe($stored)
        ->and($item->comments()->count())->toBe(0)
        ->and($item->activities()->count())->toBe(0);
    Notification::assertNothingSent();
});

it("keeps a not yet, and tells the developers once, when the app's own listener fails", function () {
    [$item, $reporter] = resolvedReport();
    Event::listen(FeedbackReopened::class, fn () => throw new RuntimeException('A listener failed.'));

    expect(fn () => answer($item, ReporterAnswer::NotFixed, $reporter, 'Still broken'))->toThrow(RuntimeException::class, 'A listener failed.');

    $item->refresh();
    expect($item->reporterAnswer())->toBe(ReporterAnswer::NotFixed)
        ->and($item->status)->toBe(FeedbackStatus::InReview)
        ->and($item->comments()->sole()->body)->toBe('Still broken')
        ->and($item->activities()->where('action', ActivityAction::ReporterReopened)->count())->toBe(1);
    Notification::assertSentToTimes($this->dev, ReporterReopenedNotification::class, 1);
    Notification::assertSentOnDemandTimes(ReporterReopenedNotification::class, 1);
});

it("dispatches the event after the caller's own transaction, and never when it rolls back", function (bool $commits, array $levels) {
    [$item, $reporter] = resolvedReport();
    $seen = [];
    Event::listen(FeedbackReopened::class, function () use (&$seen): void {
        $seen[] = DB::transactionLevel();
    });

    DB::beginTransaction();
    expect(answer($item, ReporterAnswer::NotFixed, $reporter, 'Still broken'))->toBeTrue()
        ->and($seen)->toBe([]);
    $commits ? DB::commit() : DB::rollBack();

    expect($seen)->toBe($levels)
        ->and($item->fresh()->status)->toBe($commits ? FeedbackStatus::InReview : FeedbackStatus::Resolved);
    Notification::assertSentToTimes($this->dev, ReporterReopenedNotification::class, count($levels));
})->with(['commits' => [true, [0]], 'rolls back' => [false, []]]);

it('sends the destinations the ordinary events', function (ReporterAnswer $answer, ?string $note, array $events) {
    config()->set('feedback-board.destinations.enabled', ['webhook']);
    config()->set('feedback-board.destinations.webhook.events', ['feedback.replied', 'feedback.status_changed']);
    Queue::fake();
    [$item, $reporter] = resolvedReport();

    answer($item, $answer, $reporter, $note);

    expect(answerDeliveries('webhook'))->toBe($events);
})->with([
    'not yet, with a note' => [ReporterAnswer::NotFixed, 'Still broken', ['feedback.replied', 'feedback.status_changed']],
    'not yet, without a note' => [ReporterAnswer::NotFixed, null, ['feedback.status_changed']],
    'yes' => [ReporterAnswer::Fixed, null, []],
]);

it('holds the note back from GitHub when reporter replies are off there', function (bool $replies, array $events) {
    config()->set('feedback-board.destinations.github.token', 'ghp');
    config()->set('feedback-board.destinations.github.repo', 'a/b');
    config()->set('feedback-board.destinations.github.reporter_replies', $replies);
    Queue::fake();
    [$item, $reporter] = resolvedReport(attributes: ['external_refs' => ['github' => ['issue_number' => 1]]]);

    answer($item, ReporterAnswer::NotFixed, $reporter, 'Still broken');

    expect(answerDeliveries('github'))->toBe($events);
})->with([
    'off' => [false, ['feedback.status_changed']],
    'on' => [true, ['feedback.replied', 'feedback.status_changed']],
]);

it('still tells the developers about an ordinary reply', function () {
    [$item, $reporter] = resolvedReport();

    app(ReplyToFeedback::class)->handle($item, 'One more thing', $reporter, AuthorRole::Reporter);

    Notification::assertSentToTimes($this->dev, ReporterRepliedNotification::class, 1);
    Notification::assertSentOnDemandTimes(ReporterRepliedNotification::class, 1);
});

it('lets only the reporter answer, so a developer only for a report they sent', function () {
    [$item, $reporter] = resolvedReport();
    [$sentByDeveloper] = resolvedReport(attributes: ['reporter_type' => $this->dev->getMorphClass(), 'reporter_id' => $this->dev->id]);

    expect(Gate::forUser($reporter)->allows('answer', $item))->toBeTrue()
        ->and(Gate::forUser($this->dev)->allows('answer', $item))->toBeFalse()
        ->and(Gate::forUser(null)->allows('answer', $item))->toBeFalse()
        ->and(Gate::forUser($this->dev)->allows('answer', $sentByDeveloper))->toBeTrue()
        ->and(answer($sentByDeveloper, ReporterAnswer::Fixed, $this->dev))->toBeTrue();
});

it('refuses an admin the app lets do everything', function (ReporterAnswer $answer) {
    Gate::before(fn () => true);
    [$item] = resolvedReport();
    $admin = TestUser::create(['name' => 'Admin', 'email' => 'admin@x.com']);

    expect(Gate::forUser($admin)->allows('answer', $item))->toBeTrue()
        ->and(answer($item, $answer, $admin))->toBeFalse()
        ->and($item->fresh()->reporterAnswer())->toBeNull();
})->with([ReporterAnswer::Fixed, ReporterAnswer::NotFixed]);

it('mails the developers the title, the note and a button to the board', function () {
    $item = FeedbackItem::factory()->create(['title' => 'Checkout button broken']);
    $note = FeedbackComment::factory()->for($item, 'item')->create(['author_role' => AuthorRole::Reporter, 'body' => 'Still *broken*']);
    $line = 'The reporter says the problem in report #'.$item->id.' is still there. The report is back in review.';

    $with = (new ReporterReopenedNotification($item, $note))->toMail(new AnonymousNotifiable);
    $without = (new ReporterReopenedNotification($item))->toMail(new AnonymousNotifiable);

    expect($with->subject)->toBe('Not fixed yet: Checkout button broken')
        ->and($with->introLines)->toBe([$line, "\u{2068}Still \\*broken\\*\u{2069}"])
        ->and($with->actionUrl)->toBe('http://localhost/feedback-board/feedback/board?report='.$item->id)
        ->and($without->introLines)->toBe([$line]);
});

it('gives the bell the note only when there is one', function () {
    $item = FeedbackItem::factory()->create();
    $note = FeedbackComment::factory()->for($item, 'item')->create(['author_role' => AuthorRole::Reporter, 'body' => 'Still broken']);

    expect((new ReporterReopenedNotification($item, $note))->toArray($this->dev))
        ->toMatchArray(['kind' => 'reporter_reopened', 'feedback_item_id' => $item->id, 'feedback_comment_id' => $note->id, 'reply' => 'Still broken'])
        ->and((new ReporterReopenedNotification($item))->toArray($this->dev))
        ->toMatchArray(['kind' => 'reporter_reopened', 'feedback_item_id' => $item->id])
        ->not->toHaveKeys(['feedback_comment_id'])
        ->not->toHaveKeys(['reply']);
});

it('says in Arabic that a report is not fixed yet', function () {
    app()->setLocale('ar');
    $item = FeedbackItem::factory()->create(['title' => 'Checkout button broken']);

    $mail = (new ReporterReopenedNotification($item))->toMail(new AnonymousNotifiable);

    expect($mail->subject)->toBe('لم تُحلّ بعد: Checkout button broken')
        ->and($mail->introLines)->toBe(['يقول المُبلِّغ إن المشكلة في البلاغ رقم '.$item->id.' ما زالت موجودة. عاد البلاغ إلى المراجعة.']);
});

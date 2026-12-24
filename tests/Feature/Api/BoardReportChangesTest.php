<?php

use Illuminate\Support\Facades\{Cache, Notification};
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use YousefAman\FeedbackBoard\Enums\{ActivityAction, FeedbackPriority, FeedbackStatus, ReporterAnswer};
use YousefAman\FeedbackBoard\Models\{FeedbackActivity, FeedbackItem, FeedbackRead};
use YousefAman\FeedbackBoard\Notifications\FeedbackResolvedNotification;
use YousefAman\FeedbackBoard\Tests\TestUser;

function changeOnBoard(FeedbackItem $item, string $what, array $body): TestResponse
{
    return test()->postJson(route('feedback-board.api.v1.board.reports.'.$what, $item), $body);
}

beforeEach(function () {
    config()->set('feedback-board.authorization.developer_resolver', fn ($user) => $user->email !== 'reporter@x.com');
    $this->dev = TestUser::create(['name' => 'Dana', 'email' => 'dana@x.com']);
    $this->actingAs($this->dev);
});

it('changes the status and answers with the report as it is then', function () {
    Notification::fake();
    $item = openReport();

    changeOnBoard($item, 'status', ['status' => 'resolved', 'shown' => 'new'])
        ->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonPath('data.status', 'resolved')
        ->assertJsonPath('data.feed.0', fn (array $entry) => $entry['action'] === 'status_changed' && $entry['actor'] === 'Dana' && $entry['to'] === 'resolved');

    expect($item->fresh()->status)->toBe(FeedbackStatus::Resolved)
        ->and(FeedbackRead::sole())->feedback_item_id->toBe($item->id)->reader_id->toBe($this->dev->id);
    Notification::assertSentTo($item->reporter, FeedbackResolvedNotification::class);
});

it('refuses a status chosen before the reporter reopened the report, and shows the answer', function () {
    [$item, $reporter] = resolvedReport();
    reporterAnswers($item, ReporterAnswer::NotFixed, $reporter, 'Still broken.');
    Notification::fake();

    $refusal = changeOnBoard($item, 'status', ['status' => 'closed', 'shown' => 'resolved'])
        ->assertConflict()
        ->assertJsonPath('code', 'reopened')
        ->assertJsonPath('message', __('feedback-board::feedback-board.answer.move_refused', ['id' => $item->id]));

    expect($refusal->json('data'))->toMatchArray(['id' => $item->id, 'status' => 'in_review', 'answer' => 'not_fixed'])
        ->and(array_column($refusal->json('data.feed'), 'body'))->toBe(['Still broken.'])
        ->and($item->fresh()->status)->toBe(FeedbackStatus::InReview)
        ->and(FeedbackRead::sole()->feedback_item_id)->toBe($item->id);
    Notification::assertNothingSent();
});

it('refuses a status with busy while the prepared reply is being changed', function () {
    onCeiling('drafts');
    prepare($item = openReport(), 'Fixed.');
    Sleep::fake(syncWithCarbon: true);
    $lock = Cache::store(config('feedback-board.destinations.lock_store'))->lock('feedback-board:prepared:'.$item->id, 10);
    expect($lock->get())->toBeTrue();

    changeOnBoard($item, 'status', ['status' => 'closed', 'shown' => 'new'])
        ->assertConflict()
        ->assertJsonPath('code', 'busy')
        ->assertJsonPath('message', __('feedback-board::feedback-board.outcomes.busy'))
        ->assertJsonPath('data.status', 'new')
        ->assertJsonPath('data.prepared.body', 'Fixed.');

    expect($item->fresh()->status)->toBe(FeedbackStatus::New);
});

it('takes a move another developer made in between, and logs both', function () {
    $item = openReport();
    changeOnBoard($item, 'status', ['status' => 'in_review', 'shown' => 'new'])->assertOk();

    $this->actingAs(TestUser::create(['name' => 'Sara', 'email' => 'sara@x.com']));
    $feed = changeOnBoard($item, 'status', ['status' => 'in_progress', 'shown' => 'new'])->assertOk()->json('data.feed');

    expect(array_map(fn (array $entry) => [$entry['actor'], $entry['from'], $entry['to']], $feed))
        ->toBe([['Sara', 'in_review', 'in_progress'], ['Dana', 'new', 'in_review']]);
});

it('sets and clears the priority', function () {
    $item = openReport();

    changeOnBoard($item, 'priority', ['priority' => 'high'])->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertJsonPath('data.priority', 'high');
    expect($item->fresh()->priority)->toBe(FeedbackPriority::High);

    changeOnBoard($item, 'priority', ['priority' => null])->assertOk()->assertJsonPath('data.priority', null);
    expect($item->fresh()->priority)->toBeNull()
        ->and(FeedbackActivity::pluck('action')->all())->toBe([ActivityAction::PriorityChanged, ActivityAction::PriorityChanged])
        ->and(FeedbackRead::sole()->feedback_item_id)->toBe($item->id);
});

it('assigns the report to the developer who asks, and to nobody', function () {
    $item = openReport();

    changeOnBoard($item, 'assignee', ['assignee' => 'me'])->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertJsonPath('data.assignee', 'Dana');
    expect($item->fresh()->assignee->is($this->dev))->toBeTrue();

    // Sara takes it over, then lets it go.
    $this->actingAs(TestUser::create(['name' => 'Sara', 'email' => 'sara@x.com']));
    changeOnBoard($item, 'assignee', ['assignee' => 'me'])->assertOk()->assertJsonPath('data.assignee', 'Sara');
    $feed = changeOnBoard($item, 'assignee', ['assignee' => null])->assertOk()->assertJsonPath('data.assignee', null)->json('data.feed');

    expect($item->fresh()->assignee_id)->toBeNull()
        ->and(array_map(fn (array $entry) => [$entry['action'], $entry['actor'], $entry['assignee']], $feed))
        ->toBe([['unassigned', 'Sara', null], ['assigned', 'Sara', 'Sara'], ['assigned', 'Dana', 'Dana']]);
});

it('checks the fields', function (string $what, array $body, array $errors) {
    $item = openReport();

    changeOnBoard($item, $what, $body)->assertUnprocessable()->assertOnlyJsonValidationErrors($errors);

    expect(FeedbackActivity::count())->toBe(0)->and(FeedbackRead::count())->toBe(0);
})->with([
    'no status' => ['status', [], ['status', 'shown']],
    'an unknown status' => ['status', ['status' => 'done', 'shown' => 'open'], ['status', 'shown']],
    'no priority' => ['priority', [], ['priority']],
    'an unknown priority' => ['priority', ['priority' => 'huge'], ['priority']],
    'no assignee' => ['assignee', [], ['assignee']],
    'someone else' => ['assignee', ['assignee' => 7], ['assignee']],
]);

<?php

use Illuminate\Support\Facades\{Cache, Notification};
use Illuminate\Support\Sleep;
use YousefAman\FeedbackBoard\Enums\{ActivityAction, FeedbackStatus, PreparedReplyState, ReporterAnswer};
use YousefAman\FeedbackBoard\Models\{FeedbackActivity, FeedbackItem, FeedbackRead};
use YousefAman\FeedbackBoard\Notifications\FeedbackResolvedNotification;
use YousefAman\FeedbackBoard\Tests\TestUser;

function moveOnBoard(array $body): Illuminate\Testing\TestResponse
{
    return test()->postJson(route('feedback-board.api.v1.board.moves.store'), $body);
}

beforeEach(function () {
    config()->set('feedback-board.authorization.developer_resolver', fn ($user) => $user->email !== 'reporter@x.com');
    $this->dev = TestUser::create(['name' => 'Dana', 'email' => 'dana@x.com']);
    $this->actingAs($this->dev);
});

it('moves a report and answers with the board as it is then', function () {
    Notification::fake();
    $item = openReport();
    $other = FeedbackItem::factory()->create();

    $board = moveOnBoard(['report' => $item->id, 'status' => 'resolved', 'shown' => 'new'])->assertOk()->json('data');

    expect(array_column($board['reports'], 'status', 'id'))->toBe([$other->id => 'new', $item->id => 'resolved'])
        ->and($board['numbers']['resolved'])->toBe(1)
        ->and($item->fresh()->status)->toBe(FeedbackStatus::Resolved)
        ->and(FeedbackActivity::sole())->action->toBe(ActivityAction::StatusChanged)->actor_id->toBe($this->dev->id)
        ->and(FeedbackRead::whereNotNull('feedback_item_id')->count())->toBe(0);
    Notification::assertSentTo($item->reporter, FeedbackResolvedNotification::class);
});

it('takes a move to the column the report is in already', function () {
    $item = openReport();

    moveOnBoard(['report' => $item->id, 'status' => 'new', 'shown' => 'new'])->assertOk();

    expect(FeedbackActivity::count())->toBe(0);
});

it('checks the fields', function (array $body, array $errors) {
    $item = openReport();
    $body = array_map(fn ($value) => $value === 'the report' ? $item->id : $value, $body);

    moveOnBoard($body)->assertUnprocessable()->assertOnlyJsonValidationErrors($errors);

    expect($item->fresh()->status)->toBe(FeedbackStatus::New);
})->with([
    'nothing' => [[], ['report', 'status', 'shown']],
    'no status shown' => [['report' => 'the report', 'status' => 'closed'], ['shown']],
    'an unknown status' => [['report' => 'the report', 'status' => 'done', 'shown' => 'new'], ['status']],
    'lists' => [['report' => [1], 'status' => ['new'], 'shown' => ['new']], ['report', 'status', 'shown']],
]);

it('refuses to end a report that its reporter has just reopened, and says how the board stands', function () {
    [$item, $reporter] = resolvedReport();
    reporterAnswers($item, ReporterAnswer::NotFixed, $reporter, 'Still broken.');
    Notification::fake();

    $refusal = moveOnBoard(['report' => $item->id, 'status' => 'closed', 'shown' => 'resolved'])
        ->assertConflict()
        ->assertJsonPath('code', 'reopened')
        ->assertJsonPath('message', __('feedback-board::feedback-board.answer.move_refused', ['id' => $item->id]));

    expect($refusal->json('data.reports.0'))->toMatchArray(['id' => $item->id, 'status' => 'in_review', 'answer' => 'not_fixed'])
        ->and($refusal->json('data.numbers.not_yet'))->toBe(1)
        ->and($item->fresh()->status)->toBe(FeedbackStatus::InReview);
    Notification::assertNothingSent();

    moveOnBoard(['report' => $item->id, 'status' => 'closed', 'shown' => 'in_review'])->assertOk();
});

it('refuses with busy while the report\'s prepared reply is being changed, and moves nothing', function () {
    onCeiling('drafts');
    $reply = prepare($item = openReport(), 'Fixed.');
    Notification::fake();
    Sleep::fake(syncWithCarbon: true);
    $lock = Cache::store(config('feedback-board.destinations.lock_store'))->lock('feedback-board:prepared:'.$item->id, 10);
    expect($lock->get())->toBeTrue();

    moveOnBoard(['report' => $item->id, 'status' => 'closed', 'shown' => 'new'])
        ->assertConflict()
        ->assertJsonPath('code', 'busy')
        ->assertJsonPath('message', __('feedback-board::feedback-board.agents.busy'))
        ->assertJsonPath('data.reports.0.status', 'new')
        ->assertJsonPath('data.reports.0.prepared', true);

    expect($item->fresh()->status)->toBe(FeedbackStatus::New)
        ->and($reply->fresh()->state)->toBe(PreparedReplyState::Draft);
    Notification::assertNothingSent();
});

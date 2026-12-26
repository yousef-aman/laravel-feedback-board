<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\{Notification, Schema};
use YousefAman\FeedbackBoard\Enums\FeedbackStatus;
use YousefAman\FeedbackBoard\Models\{FeedbackActivity, FeedbackItem};
use YousefAman\FeedbackBoard\Tests\TestUser;

/** Puts a card in a column, between the cards the developer sees there. */
function putCard(int $report, string $status, ?int $above, ?int $below, ?string $shown = null): Illuminate\Testing\TestResponse
{
    $shown ??= FeedbackItem::findOrFail($report)->status->value;

    return test()->postJson(route('feedback-board.api.v1.board.moves.store'), compact('report', 'status', 'shown', 'above', 'below'));
}

/** @return list<int> */
function boardColumn(string $status = 'new'): array
{
    $reports = test()->getJson(route('feedback-board.api.v1.board.show'))->assertOk()->json('data.reports');

    return array_column(array_filter($reports, fn (array $report) => $report['status'] === $status), 'id');
}

beforeEach(function () {
    config()->set('feedback-board.authorization.developer_resolver', fn ($user) => $user->email !== 'reporter@x.com');
    $this->freezeSecond();
    $this->actingAs(TestUser::create(['name' => 'Dana', 'email' => 'dana@x.com']));
    // 1 is the oldest, so the column reads 5 4 3 2 1.
    foreach (range(5, 1) as $days) {
        FeedbackItem::factory()->create(['created_at' => now()->subDays($days)]);
    }
});

it('keeps a card where it was put in its own column', function (int $card, ?int $above, ?int $below, array $order) {
    putCard($card, 'new', $above, $below)->assertOk();

    expect(boardColumn())->toBe($order);
})->with([
    'between two' => [1, 5, 4, [5, 1, 4, 3, 2]],
    'at the top' => [2, null, 5, [2, 5, 4, 3, 1]],
    'at the bottom' => [5, 1, null, [4, 3, 2, 1, 5]],
    'one step up' => [3, 5, 4, [5, 3, 4, 2, 1]],
    'one step down' => [3, 2, 1, [5, 4, 2, 3, 1]],
    'where it stands' => [3, 4, 2, [5, 4, 3, 2, 1]],
]);

it('answers with the new order', function () {
    expect(putCard(1, 'new', 5, 4)->json('data.reports.*.id'))->toBe([5, 1, 4, 3, 2]);
});

it('takes a card to its place in another column', function () {
    Notification::fake();
    foreach ([4, 2] as $id) {
        FeedbackItem::find($id)->update(['status' => 'in_review']);
    }

    putCard(5, 'in_review', 4, 2)->assertOk();

    expect(boardColumn('in_review'))->toBe([4, 5, 2])
        ->and(boardColumn())->toBe([3, 1])
        ->and(FeedbackActivity::sole()->to_status)->toBe(FeedbackStatus::InReview);
});

it('is no news for anybody', function () {
    Notification::fake();
    $before = FeedbackItem::find(1)->only(['updated_at', 'reporter_activity_at']);
    $this->travel(5)->minutes();

    putCard(1, 'new', 5, 4)->assertOk();

    expect(FeedbackItem::find(1)->only(['updated_at', 'reporter_activity_at']))->toEqual($before)
        ->and(FeedbackActivity::count())->toBe(0);
    Notification::assertNothingSent();
});

it('puts a new report above all, also above a card that was put at the top', function () {
    putCard(2, 'new', null, 5)->assertOk();
    $this->travel(1)->minutes();
    $new = FeedbackItem::factory()->create();

    expect(boardColumn())->toBe([$new->id, 2, 5, 4, 3, 1]);
});

it('goes by the card above when the filter hides those in between', function () {
    // The developer sees 5 and 2, and drops 1 between them.
    putCard(1, 'new', 5, 2)->assertOk();

    expect(boardColumn())->toBe([5, 1, 4, 3, 2]);
});

it('goes by the card that is still in the column', function (array $gone, array $order) {
    foreach ($gone as $id) {
        FeedbackItem::find($id)->update(['status' => 'closed']);
    }

    putCard(1, 'new', 4, 3)->assertOk();

    expect(boardColumn())->toBe($order);
})->with([
    'the lower one' => [[4], [5, 1, 3, 2]],
    'the upper one' => [[3], [5, 4, 1, 2]],
    'neither: it stays' => [[3, 4], [5, 2, 1]],
]);

it('finds room between reports of the same second, however often', function () {
    FeedbackItem::query()->toBase()->update(['created_at' => now()->subDay()]);
    $order = [5, 4, 3, 2, 1];
    expect(boardColumn())->toBe($order);

    // The last card goes to the second place each time.
    foreach (range(1, 30) as $_) {
        $card = array_pop($order);
        putCard($card, 'new', $order[0], $order[1])->assertOk();
        array_splice($order, 1, 0, [$card]);
        expect(boardColumn())->toBe($order);
    }
});

it('writes only the card while there is room', function () {
    putCard(1, 'new', 5, 4)->assertOk();

    expect(FeedbackItem::whereNotNull('board_position')->pluck('id')->all())->toBe([1]);
});

it('leaves a report that has been moved on meanwhile where it is', function () {
    Notification::fake();
    FeedbackItem::find(3)->update(['status' => 'in_progress']);

    putCard(3, 'new', 5, 4, shown: 'new')->assertOk();

    expect(FeedbackItem::find(3))->status->toBe(FeedbackStatus::InProgress)->board_position->toBeNull();
    Notification::assertNothingSent();
});

it('sends a report to its date, or to its last place, when no place is given', function () {
    FeedbackItem::find(4)->update(['status' => 'in_review']);
    putCard(1, 'new', null, 5)->assertOk();
    foreach ([2, 1] as $id) {
        test()->postJson(route('feedback-board.api.v1.board.moves.store'), ['report' => $id, 'status' => 'in_review', 'shown' => 'new'])->assertOk();
    }

    expect(boardColumn('in_review'))->toBe([1, 4, 2]);
});

it('takes only numbers for the two cards', function () {
    $this->postJson(route('feedback-board.api.v1.board.moves.store'), ['report' => 1, 'status' => 'new', 'shown' => 'new', 'above' => 'x', 'below' => [2]])
        ->assertUnprocessable()->assertOnlyJsonValidationErrors(['above', 'below']);
});

it('works as before until the app has run the migration', function () {
    Schema::table('feedback_items', fn ($t) => $t->dropColumn('board_position'));
    Model::preventAccessingMissingAttributes();
    try {
        putCard(1, 'in_review', null, null)->assertOk();
        putCard(2, 'new', 5, 4)->assertOk();
        putCard(3, 'in_review', null, 1)->assertOk();
    } finally {
        Model::preventAccessingMissingAttributes(false);
    }

    expect(boardColumn())->toBe([5, 4, 2])->and(boardColumn('in_review'))->toBe([3, 1]);
});

it('rolls back on a table that never got the column', function () {
    $migration = require __DIR__.'/../../../database/migrations/update_feedback_items_add_board_position.php';
    $migration->down();
    expect(Schema::hasColumn('feedback_items', 'board_position'))->toBeFalse();
    $migration->down();
    $migration->up();
    expect(Schema::hasColumn('feedback_items', 'board_position'))->toBeTrue();
});

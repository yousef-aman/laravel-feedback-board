<?php

use Illuminate\Support\Facades\{DB, Schema};
use YousefAman\FeedbackBoard\Enums\{AuthorRole, FeedbackPriority, FeedbackStatus, FeedbackType};
use YousefAman\FeedbackBoard\Models\{FeedbackComment, FeedbackItem, FeedbackLabel, FeedbackRead};
use YousefAman\FeedbackBoard\Tests\TestUser;

/** @return list<array<string, mixed>> */
function boardCards(): array
{
    return test()->getJson(route('feedback-board.api.v1.board.show'))->assertOk()->json('data.reports');
}

function boardFile(FeedbackItem $item, string $name, string $mime, ?FeedbackComment $comment = null): int
{
    return $item->attachments()->create([
        'feedback_comment_id' => $comment?->id, 'disk' => 'local', 'path' => 'f/'.$name, 'original_name' => $name, 'mime' => $mime, 'size' => 2048,
    ])->id;
}

beforeEach(function () {
    $this->travelTo('2026-10-31 12:00:00');
    config()->set('feedback-board.authorization.developer_resolver', fn ($user) => $user->email !== 'reporter@x.com');
    $this->dev = TestUser::create(['name' => 'Dana', 'email' => 'dana@x.com']);
    $this->actingAs($this->dev);
});

it('gives every card as values, newest first', function () {
    $older = FeedbackItem::factory()->create([
        'type' => FeedbackType::Question, 'title' => 'Where is the export?', 'reporter_name' => null, 'reporter_email' => null, 'created_at' => now()->subDay(),
    ]);
    $item = FeedbackItem::factory()->create([
        'title' => 'Save does nothing', 'status' => FeedbackStatus::InProgress, 'priority' => FeedbackPriority::High, 'reporter_name' => 'Rania',
        'assignee_type' => $this->dev->getMorphClass(), 'assignee_id' => $this->dev->id,
    ]);
    boardFile($item, 'log.txt', 'text/plain');
    $cover = boardFile($item, 'screen.png', 'image/png');
    $note = FeedbackComment::factory()->for($item, 'item')->create(['author_role' => AuthorRole::Ai, 'is_internal' => true]);
    boardFile($item, 'diff.png', 'image/png', $note);
    FeedbackComment::factory()->for($item, 'item')->count(2)->create();

    expect(boardCards())->toBe([
        [
            'id' => $item->id, 'type' => 'bug', 'title' => 'Save does nothing', 'status' => 'in_progress', 'priority' => 'high',
            'created_at' => '2026-10-31T12:00:00+00:00', 'reporter' => 'Rania', 'assignee' => 'Dana',
            'cover' => [
                'id' => $cover, 'name' => 'screen.png', 'url' => route('feedback-board.attachments.show', $cover), 'image' => true,
                'size' => 2048, 'key' => null, 'created_at' => '2026-10-31T12:00:00+00:00',
            ],
            'replies' => 2, 'internal' => 1, 'attachments' => 3,
            'news' => ['new' => false, 'unread' => 0], 'answer' => null, 'prepared' => false,
            'labels' => [], 'due_on' => null, 'members' => [], 'tasks' => null,
        ],
        [
            'id' => $older->id, 'type' => 'question', 'title' => 'Where is the export?', 'status' => 'new', 'priority' => null,
            'created_at' => '2026-10-30T12:00:00+00:00', 'reporter' => null, 'assignee' => null, 'cover' => null,
            'replies' => 0, 'internal' => 0, 'attachments' => 0,
            'news' => ['new' => false, 'unread' => 0], 'answer' => null, 'prepared' => false,
            'labels' => [], 'due_on' => null, 'members' => [], 'tasks' => null,
        ],
    ]);
});

it('draws no cover of a file whose name is not an image\'s', function () {
    boardFile(FeedbackItem::factory()->create(), 'page.html', 'image/png');

    expect(boardCards()[0])->cover->toBeNull()->attachments->toBe(1);
});

it('puts the later of two reports of the same second first', function () {
    [$first, $second] = FeedbackItem::factory()->count(2)->create()->all();

    expect(array_column(boardCards(), 'id'))->toBe([$second->id, $first->id]);
});

it('marks the cards the reporter answered and those with a prepared reply', function () {
    onCeiling('drafts');
    [$answered] = resolvedReport(attributes: ['reporter_answer' => 'fixed', 'reporter_answered_at' => now()]);
    prepare($waiting = FeedbackItem::factory()->create(), 'Fixed.');

    $cards = array_column(boardCards(), null, 'id');

    expect([$cards[$answered->id]['answer'], $cards[$answered->id]['prepared']])->toBe(['fixed', false])
        ->and([$cards[$waiting->id]['answer'], $cards[$waiting->id]['prepared']])->toBe([null, true]);
});

it('no longer marks a prepared reply once the report was finished by hand', function () {
    onCeiling('drafts');
    prepare($item = FeedbackItem::factory()->create(), 'Fixed.');
    $item->update(['status' => 'closed']);

    expect(boardCards()[0]['prepared'])->toBeFalse()
        ->and($this->getJson(route('feedback-board.api.v1.board.reports.show', $item))->json('data.prepared'))->toBeNull();
});

it('gives an empty board as an empty list', function () {
    $this->getJson(route('feedback-board.api.v1.board.show'))->assertOk()->assertExactJson(['data' => [
        'reports' => [],
        'labels' => [],
        'numbers' => ['median' => null, 'resolved' => 0, 'by_agent' => null, 'confirmed' => 0, 'not_yet' => 0],
    ]]);
});

it('counts the last thirty days, and the agents\' share only where agents may end a report', function () {
    [$item] = resolvedReport(attributes: ['created_at' => now()->subHours(2), 'reporter_answer' => 'fixed', 'reporter_answered_at' => now()]);
    $numbers = fn () => $this->getJson(route('feedback-board.api.v1.board.show'))->assertOk()->json('data.numbers');

    expect($numbers())->toBe(['median' => 7200, 'resolved' => 1, 'by_agent' => null, 'confirmed' => 1, 'not_yet' => 0]);

    onCeiling('drafts');
    expect($numbers()['by_agent'])->toBe(0);
});

it('starts a developer\'s news at their first visit, and opening the board reads nothing', function () {
    $before = FeedbackItem::factory()->create();
    FeedbackComment::factory()->for($before, 'item')->create();

    expect(boardCards()[0]['news'])->toBe(['new' => false, 'unread' => 0])
        ->and(FeedbackRead::sole())->feedback_item_id->toBeNull()->reader_id->toBe($this->dev->id);

    $this->travel(1)->minutes();
    $after = FeedbackItem::factory()->create();
    FeedbackComment::factory()->for($before, 'item')->count(2)->create();

    foreach ([1, 2] as $visit) {
        expect(array_column(boardCards(), 'news', 'id'))
            ->toBe([$after->id => ['new' => true, 'unread' => 0], $before->id => ['new' => false, 'unread' => 2]]);
    }
    expect(FeedbackRead::count())->toBe(1);
});

it('leaves the news out where the reads cannot be stored', function () {
    FeedbackItem::factory()->create();
    Schema::drop((new FeedbackRead)->getTable());

    expect(boardCards()[0]['news'])->toBeNull();
});

it('runs the same number of queries for 3 reports and for 12', function () {
    onCeiling('drafts');
    $key = draftsKey();
    $add = function (int $count) use ($key): void {
        foreach (FeedbackItem::factory()->count($count)->create(['assignee_type' => $this->dev->getMorphClass(), 'assignee_id' => $this->dev->id]) as $item) {
            boardFile($item, 'screen.png', 'image/png', null);
            FeedbackComment::factory()->for($item, 'item')->count(2)->create();
            prepare($item, 'Fixed.', $key);
            $item->labels()->attach(FeedbackLabel::create(['name' => 'Phones', 'color' => 'red']));
            $item->members()->create(['member_type' => $this->dev->getMorphClass(), 'member_id' => $this->dev->id]);
            $item->checklists()->create(['title' => 'Now'])->tasks()->create(['text' => 'Ask', 'position' => 1]);
        }
        [$answered] = resolvedReport(attributes: ['reporter_answer' => 'fixed', 'reporter_answered_at' => now()]);
    };
    $queries = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        boardCards();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    $add(2);
    $queries(); // the first visit writes the baseline
    $three = $queries();
    $add(8);

    expect(FeedbackItem::count())->toBe(12)->and($queries())->toBe($three);
});

<?php

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\{DB, Gate};
use Illuminate\Testing\TestResponse;
use YousefAman\FeedbackBoard\Models\{FeedbackAttachment, FeedbackComment, FeedbackItem};
use YousefAman\FeedbackBoard\Tests\TestUser;

function myReports(): TestResponse
{
    return test()->getJson(route('feedback-board.api.v1.reports.index'))->assertOk();
}

function openMine(FeedbackItem $item): TestResponse
{
    return test()->getJson(route('feedback-board.api.v1.reports.show', $item));
}

function myReport(array $attributes = []): FeedbackItem
{
    return FeedbackItem::factory()->for(test()->lena, 'reporter')->create($attributes);
}

function teamReply(FeedbackItem $item, array $attributes = []): FeedbackComment
{
    return FeedbackComment::factory()->for($item, 'item')->for(test()->dana, 'author')->create(['author_role' => 'developer', 'is_internal' => false, ...$attributes]);
}

function fileOn(FeedbackItem $item, ?FeedbackComment $comment = null): FeedbackAttachment
{
    return $item->attachments()->create(['feedback_comment_id' => $comment?->id, 'disk' => 'local', 'path' => 'a.png', 'original_name' => 'a.png', 'mime' => 'image/png', 'size' => 9]);
}

function queriesOf(Closure $work): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $work();
    DB::disableQueryLog();

    return count(DB::getQueryLog());
}

beforeEach(function () {
    config()->set('feedback-board.authorization.developer_resolver', fn ($user) => $user->name === 'Dana');
    $this->travelTo('2026-10-31 12:00:00');
    $this->lena = TestUser::create(['name' => 'Lena']);
    $this->dana = TestUser::create(['name' => 'Dana']);
    $this->actingAs($this->lena);
});

describe('the list', function () {
    it('has the reader\'s own reports, latest activity first', function () {
        $old = myReport(['created_at' => now()->subDays(3), 'reporter_activity_at' => now()->subDays(3)]);
        $new = myReport(['created_at' => now()->subDay(), 'reporter_activity_at' => now()->subDay()]);
        $answered = myReport(['created_at' => now()->subDays(9), 'reporter_activity_at' => now()->subHour()]);
        FeedbackItem::factory()->for($this->dana, 'reporter')->create();
        FeedbackItem::factory()->create();

        expect(myReports()->json('data.*.id'))->toBe([$answered->id, $new->id, $old->id]);
    });

    it('counts the replies a reporter can read, and the unread ones', function () {
        $item = myReport(['created_at' => now()->subDay(), 'reporter_read_at' => now()->subHour()]);
        teamReply($item, ['created_at' => now()->subHours(2)]);
        teamReply($item, ['created_at' => now()->subMinute()]);
        teamReply($item, ['created_at' => now()->subMinute(), 'is_internal' => true]);

        expect(myReports()->json('data.0'))->toMatchArray(['replies' => 2, 'unread' => 1])
            ->and($item->fresh()->reporter_read_at->equalTo(now()->subHour()))->toBeTrue();
    });

    it('is an empty list for a user who has not reported yet', function () {
        myReports()->assertExactJson(['data' => []]);
    });

    it('takes as many queries for twelve reports as for three', function () {
        $fill = fn (int $count) => FeedbackItem::factory()->count($count)->for($this->lena, 'reporter')->create()->each(function (FeedbackItem $item) {
            fileOn($item, teamReply($item));
        });

        $fill(3);
        $three = queriesOf(fn () => myReports()->assertJsonCount(3, 'data'));
        $fill(9);

        expect(queriesOf(fn () => myReports()->assertJsonCount(12, 'data')))->toBe($three);
    });
});

describe('a report', function () {
    it('is read by whoever is given it, and says what was read before', function () {
        $item = myReport(['created_at' => '2026-10-30 09:00:00']);
        $other = myReport();

        openMine($item)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertJsonPath('data.read_before', '2026-10-30T09:00:00+00:00');
        $this->travel(5)->minutes();
        openMine($item)->assertJsonPath('data.read_before', '2026-10-31T12:00:00+00:00');

        expect($item->fresh()->reporter_read_at->toDateTimeString())->toBe('2026-10-31 12:05:00')
            ->and($other->fresh()->reporter_read_at)->toBeNull();
    });

    it('leaves a reply unread that lands while the report is being read', function () {
        $item = myReport();
        $landed = false;
        DB::listen(function (QueryExecuted $query) use ($item, &$landed) {
            if (! $landed && preg_match('/ from .feedback_comments/', $query->sql) === 1) {
                $landed = true;
                $this->travel(2)->seconds();
                teamReply($item);
            }
        });

        openMine($item)->assertOk()->assertJsonPath('data.comments', []);

        expect(myReports()->json('data.0'))->toMatchArray(['replies' => 1, 'unread' => 1]);
    });

    it('has the conversation, oldest first, with whose words they are', function () {
        $item = myReport();
        $mine = FeedbackComment::factory()->for($item, 'item')->for($this->lena, 'author')->create(['author_role' => 'reporter', 'created_at' => now()->subMinutes(5)]);
        $theirs = teamReply($item, ['created_at' => now()->subMinutes(9)]);
        $agent = FeedbackComment::factory()->for($item, 'item')->create(['author_role' => 'ai', 'author_type' => null, 'author_id' => null, 'is_internal' => false, 'created_at' => now()->subMinute()]);

        expect(collect(openMine($item)->json('data.comments'))->map(fn (array $comment) => [$comment['id'], $comment['role'], $comment['mine']])->all())->toBe([
            [$theirs->id, 'developer', false],
            [$mine->id, 'reporter', true],
            [$agent->id, 'ai', false],
        ]);
    });

    it('keeps the files of a comment on that comment, and out of an internal note', function () {
        $item = myReport();
        $own = fileOn($item);
        $sent = fileOn($item, teamReply($item));
        fileOn($item, teamReply($item, ['is_internal' => true]));

        openMine($item)
            ->assertJsonPath('data.attachments.*.id', [$own->id])
            ->assertJsonPath('data.comments.*.attachments.*.id', [$sent->id]);
    });

    it('has no internal note for a developer who reported it either', function () {
        $item = FeedbackItem::factory()->for($this->dana, 'reporter')->create();
        teamReply($item, ['is_internal' => true]);
        $this->actingAs($this->dana);

        openMine($item)->assertOk()->assertJsonPath('data.comments', []);
    });

    it('asks whether the problem is fixed only where the gate lets the reporter answer', function () {
        $item = myReport(['status' => 'resolved', 'resolved_at' => now()->subDay()]);

        openMine($item)->assertJsonPath('data.asked_at', '2026-10-30T12:00:00+00:00');

        Gate::before(fn ($user, string $ability) => $ability === 'answer' ? false : null);

        openMine($item)->assertOk()->assertJsonPath('data.asked_at', null);
    });

    it('takes as many queries for twelve comments as for three', function () {
        $item = myReport();
        $fill = fn (int $count) => collect(range(1, $count))->each(fn () => fileOn($item, teamReply($item)));

        $fill(3);
        $three = queriesOf(fn () => openMine($item)->assertJsonCount(3, 'data.comments'));
        $fill(9);

        expect(queriesOf(fn () => openMine($item)->assertJsonCount(12, 'data.comments')))->toBe($three);
    });
});

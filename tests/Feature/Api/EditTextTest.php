<?php

use Illuminate\Database\Events\{QueryExecuted, TransactionBeginning};
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{Event, Notification, Schema, Storage};
use Illuminate\Testing\TestResponse;
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Models\{FeedbackActivity, FeedbackAttachment, FeedbackComment, FeedbackItem};
use YousefAman\FeedbackBoard\Tests\TestUser;

function editReport(FeedbackItem $item, array $body = []): TestResponse
{
    return test()->postJson(route('feedback-board.api.v1.reports.edit', $item), [
        'title' => 'Save fails', 'description' => 'In **both** tabs.', 'format' => 'markdown', 'edited_at' => null, ...$body,
    ]);
}

function editComment(FeedbackComment $comment, array $body = []): TestResponse
{
    return test()->postJson(route('feedback-board.api.v1.comments.edit', $comment), ['body' => 'Now **fixed**.', 'format' => 'markdown', 'edited_at' => null, ...$body]);
}

function writtenBy(TestUser $author, string $role = 'reporter', array $attributes = []): FeedbackComment
{
    return FeedbackComment::factory()->for(test()->item, 'item')->for($author, 'author')->create(['author_role' => $role, 'body' => 'Before', ...$attributes]);
}

function fileOf(FeedbackItem $item, ?FeedbackComment $comment, ?string $key, string $name = 'a.png'): FeedbackAttachment
{
    Storage::disk('local')->put($path = 'feedback-board/'.uniqid(), 'x');

    return $item->attachments()->create([
        'feedback_comment_id' => $comment?->id, 'disk' => 'local', 'path' => $path, 'original_name' => $name, 'mime' => 'image/png', 'size' => 1, 'inline_key' => $key,
    ]);
}

beforeEach(function () {
    Storage::fake('local');
    Notification::fake();
    $this->travelTo('2026-10-31 12:00:00');
    FeedbackBoard::resolveDevelopersUsing(fn ($user) => str_starts_with($user->name, 'Dev'));
    $this->lena = TestUser::create(['name' => 'Lena']);
    $this->dev = TestUser::create(['name' => 'Dev']);
    $this->item = FeedbackItem::factory()->for($this->lena, 'reporter')->create(['title' => 'Save', 'description' => 'It fails.']);
});

it('lets a reporter change their report, and says when', function () {
    $this->actingAs($this->lena);

    editReport($this->item)->assertOk()->assertExactJson(['data' => [
        'id' => $this->item->id, 'title' => 'Save fails', 'description' => 'In **both** tabs.', 'format' => 'markdown', 'edited_at' => '2026-10-31T12:00:00+00:00', 'attachments' => [],
    ]]);

    $this->getJson(route('feedback-board.api.v1.reports.show', $this->item))->assertJsonPath('data.edited_at', '2026-10-31T12:00:00+00:00')->assertJsonPath('data.format', 'markdown');
    expect(FeedbackActivity::count())->toBe(0);
    Notification::assertNothingSent();
});

it('goes back to plain text, and takes the description away', function () {
    $this->actingAs($this->lena);
    editReport($this->item)->assertOk();

    editReport($this->item, ['description' => null, 'format' => 'plain', 'edited_at' => '2026-10-31T12:00:00+00:00'])->assertOk();

    expect($this->item->fresh())->description->toBeNull()->description_format->toBeNull();
});

it('does not call a text edited that stayed the same', function () {
    $this->actingAs($this->lena);

    editReport($this->item, ['title' => 'Save', 'description' => 'It fails.', 'format' => 'plain'])->assertJsonPath('data.edited_at', null);
});

it('lets people change the comments they wrote', function (string $person, string $role, bool $internal) {
    $comment = writtenBy($this->{$person}, $role, ['is_internal' => $internal]);
    $this->actingAs($this->{$person});

    editComment($comment)->assertOk()->assertJsonPath('data.body', 'Now **fixed**.')->assertJsonPath('data.edited_at', '2026-10-31T12:00:00+00:00');

    expect($comment->fresh()->is_internal)->toBe($internal);
    Notification::assertNothingSent();
})->with([
    'a reporter\'s reply' => ['lena', 'reporter', false],
    'a developer\'s reply' => ['dev', 'developer', false],
    'an internal note' => ['dev', 'developer', true],
]);

it('refuses to change what somebody else wrote', function () {
    $theirs = writtenBy($this->dev, 'developer');
    $ai = writtenBy($this->dev, 'ai');
    $lenas = writtenBy($this->lena);

    $this->actingAs($this->lena);
    editComment($theirs)->assertForbidden();

    $this->actingAs($this->dev);
    editReport($this->item)->assertForbidden();
    editComment($ai)->assertForbidden();
    editComment($lenas)->assertForbidden();

    FeedbackBoard::resolveDevelopersUsing(fn () => false);
    editComment($theirs)->assertForbidden();

    expect(FeedbackComment::where('body', 'Before')->count())->toBe(3);
});

it('refuses edits of a report that is closed or declined', function (string $status, bool $refused) {
    $comment = writtenBy($this->lena);
    $this->item->update(['status' => $status]);
    $this->actingAs($this->lena);

    foreach ([editReport($this->item), editComment($comment)] as $answer) {
        $refused ? $answer->assertConflict()->assertJsonPath('code', 'closed') : $answer->assertOk();
    }

    $this->getJson(route('feedback-board.api.v1.reports.show', $this->item))->assertJsonPath('data.editable', ! $refused)->assertJsonPath('data.comments.0.editable', ! $refused);
})->with([['closed', true], ['declined', true], ['resolved', false]]);

it('does not write over an edit from another window', function () {
    $comment = writtenBy($this->lena);
    $this->actingAs($this->lena);
    editComment($comment)->assertOk();
    editReport($this->item)->assertOk();

    editComment($comment, ['body' => 'Old window'])->assertConflict()->assertJsonPath('code', 'changed')->assertJsonPath('data.body', 'Now **fixed**.');
    editReport($this->item, ['title' => 'Old window'])->assertConflict()->assertJsonPath('data.title', 'Save fails');

    expect($comment->fresh()->body)->toBe('Now **fixed**.')->and($this->item->fresh()->title)->toBe('Save fails');
});

it('tells two edits in the same second apart', function () {
    $comment = writtenBy($this->lena);
    $this->actingAs($this->lena);
    $seen = editComment($comment)->json('data.edited_at');
    editComment($comment, ['body' => 'Second', 'edited_at' => $seen])->assertOk();

    editComment($comment, ['body' => 'Old window', 'edited_at' => $seen])->assertConflict()->assertJsonPath('data.body', 'Second');
});

it('takes the lock before it reads anything', function () {
    $comment = writtenBy($this->dev, 'developer', ['is_internal' => true]);
    $first = null;
    Event::listen(TransactionBeginning::class, function () use (&$first) { $first = ''; });
    Event::listen(QueryExecuted::class, function (QueryExecuted $query) use (&$first) { $first = $first === '' ? $query->sql : $first; });

    $this->actingAs($this->dev);
    editComment($comment)->assertOk();
    expect($first)->toMatch('/^update .feedback_items./');

    $this->actingAs($this->lena);
    editReport($this->item)->assertOk();
    expect($first)->toMatch('/^update .feedback_items./');
});

it('does not take a text that was left out for an empty one', function () {
    $comment = writtenBy($this->lena);
    fileOf($this->item, $comment, null);
    $this->actingAs($this->lena);

    $this->postJson(route('feedback-board.api.v1.reports.edit', $this->item), ['title' => 'New', 'format' => 'plain', 'edited_at' => null])->assertUnprocessable()->assertJsonValidationErrorFor('description');
    $this->postJson(route('feedback-board.api.v1.comments.edit', $comment), ['format' => 'plain', 'edited_at' => null])->assertUnprocessable()->assertJsonValidationErrorFor('body');

    expect($this->item->fresh()->description)->toBe('It fails.')->and($comment->fresh()->body)->toBe('Before');
});

it('lets a long text from before stay as long as it is', function () {
    $this->item->update(['description' => $long = str_repeat('a', 20000)]);
    $this->actingAs($this->lena);

    $seen = editReport($this->item, ['title' => 'New', 'description' => $long, 'format' => 'plain'])->assertOk()->json('data.edited_at');
    editReport($this->item, ['description' => $long.'a', 'edited_at' => $seen])->assertUnprocessable()->assertJsonValidationErrorFor('description');
});

it('deletes the images that were taken out of the text, and only those', function () {
    $comment = writtenBy($this->lena);
    $kept = fileOf($this->item, $comment, 'kept12345');
    $gone = fileOf($this->item, $comment, 'gone12345');
    $beside = fileOf($this->item, $comment, null);
    $reports = fileOf($this->item, null, 'gone12345');
    $this->actingAs($this->lena);

    editComment($comment, ['body' => 'Look: ![a.png](image:kept12345)'])->assertOk()->assertJsonCount(2, 'data.attachments');

    expect(FeedbackAttachment::orderBy('id')->pluck('id')->all())->toBe([$kept->id, $beside->id, $reports->id]);
    Storage::disk('local')->assertMissing($gone->path);
    Storage::disk('local')->assertExists([$kept->path, $beside->path, $reports->path]);

    editReport($this->item)->assertOk();
    expect(FeedbackAttachment::whereKey($reports->id)->exists())->toBeFalse();
});

it('takes images for a while after an edit', function () {
    $comment = writtenBy($this->lena);
    $this->travel(2)->days();
    $this->actingAs($this->lena);
    $image = fn () => ['file' => UploadedFile::fake()->image('a.png'), 'key' => 'late12345'];
    $forComment = route('feedback-board.api.v1.comments.attachments.store', $comment);
    $forReport = route('feedback-board.api.v1.reports.attachments.store', $this->item);
    $this->post($forComment, $image())->assertConflict();
    $this->post($forReport, $image())->assertConflict();

    editComment($comment, ['body' => '![a.png](image:late12345)'])->assertOk();
    editReport($this->item, ['description' => '![a.png](image:late12345)'])->assertOk();

    $this->post($forComment, $image())->assertCreated()->assertJsonPath('data.key', 'late12345');
    $this->post($forReport, $image())->assertCreated()->assertJsonPath('data.key', 'late12345');
    $this->travel(31)->minutes();
    $this->post($forComment, $image())->assertConflict();
});

it('asks for a text, unless an image stands beside it', function () {
    $comment = writtenBy($this->lena);
    $this->actingAs($this->lena);
    editComment($comment, ['body' => ' '])->assertUnprocessable()->assertJsonValidationErrorFor('body');
    editReport($this->item, ['title' => ''])->assertUnprocessable()->assertJsonValidationErrorFor('title');
    editReport($this->item, ['format' => 'html'])->assertUnprocessable()->assertJsonValidationErrorFor('format');
    editReport($this->item, ['description' => str_repeat('a', 16001)])->assertUnprocessable();
    $this->postJson(route('feedback-board.api.v1.reports.edit', $this->item), ['title' => 'A', 'format' => 'plain'])->assertUnprocessable()->assertJsonValidationErrorFor('edited_at');

    fileOf($this->item, $comment, null);
    editComment($comment, ['body' => null])->assertOk()->assertJsonPath('data.body', '');
});

it('offers no edits in an app that has not run the migration', function () {
    $comment = writtenBy($this->lena);
    Schema::table('feedback_items', fn ($t) => $t->dropColumn(['description_format', 'edited_at']));
    Schema::table('feedback_comments', fn ($t) => $t->dropColumn(['body_format', 'edited_at']));
    Schema::table('feedback_attachments', fn ($t) => $t->dropColumn('inline_key'));
    $this->actingAs($this->lena);

    $this->getJson(route('feedback-board.api.v1.reports.show', $this->item))->assertOk()
        ->assertJsonPath('data.editable', false)->assertJsonPath('data.comments.0.editable', false)->assertJsonPath('data.format', 'plain');
    editReport($this->item)->assertConflict()->assertJsonPath('code', 'closed');
    editComment($comment)->assertConflict()->assertJsonPath('code', 'closed');
    $id = $this->postJson(route('feedback-board.api.v1.reports.store'), ['type' => 'bug', 'title' => 'A', 'description' => "1. Press **Save**\n\n![a.png](image:abcd12345)", 'format' => 'markdown'])->assertCreated()->json('data.id');
    $this->post(route('feedback-board.api.v1.reports.attachments.store', $id), ['file' => UploadedFile::fake()->image('a.png'), 'key' => 'abcd12345'])->assertCreated()->assertJsonPath('data.key', null);
    $this->postJson(route('feedback-board.api.v1.reports.replies.store', $id), ['body' => '**Again**', 'format' => 'markdown'])->assertCreated();

    expect(FeedbackItem::find($id)->description)->toBe("1. Press Save\n\na.png")->and(FeedbackComment::latest('id')->first()->body)->toBe('Again');
});

it('comes and goes with its migration', function () {
    $migration = require __DIR__.'/../../../database/migrations/update_feedback_tables_add_text_columns.php';

    $migration->down();
    $migration->down();
    expect(Schema::hasColumn('feedback_items', 'edited_at'))->toBeFalse()->and(Schema::hasColumn('feedback_attachments', 'inline_key'))->toBeFalse();

    $migration->up();
    expect(Schema::hasColumns('feedback_items', ['description_format', 'edited_at']))->toBeTrue()->and(Schema::hasColumns('feedback_comments', ['body_format', 'edited_at']))->toBeTrue();
});

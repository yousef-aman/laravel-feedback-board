<?php

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{Gate, Storage};
use Illuminate\Testing\TestResponse;
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Models\{FeedbackAttachment, FeedbackComment, FeedbackItem};
use YousefAman\FeedbackBoard\Tests\TestUser;

function imageFor(FeedbackComment $comment, UploadedFile|string|null $file = null): TestResponse
{
    return test()->post(route('feedback-board.api.v1.comments.attachments.store', $comment), ['file' => $file ?? UploadedFile::fake()->image('after.png')]);
}

function commentBy(TestUser $author, array $attributes = []): FeedbackComment
{
    return FeedbackComment::factory()->for(test()->item, 'item')->for($author, 'author')->create($attributes);
}

beforeEach(function () {
    Storage::fake('local');
    $this->travelTo('2026-10-31 12:00:00');
    FeedbackBoard::resolveDevelopersUsing(fn ($user) => str_starts_with($user->name, 'Dev'));
    $this->lena = TestUser::create(['name' => 'Lena']);
    $this->dev = TestUser::create(['name' => 'Dev']);
    $this->item = FeedbackItem::factory()->for($this->lena, 'reporter')->create();
});

it('adds an image to the reader\'s own comment', function () {
    $comment = commentBy($this->lena);
    $this->actingAs($this->lena);

    imageFor($comment)->assertCreated();

    $file = FeedbackAttachment::sole();
    expect($file)->feedback_comment_id->toBe($comment->id)->feedback_item_id->toBe($this->item->id);
    Storage::disk('local')->assertExists($file->path);
});

it('answers with the attachment as the report shows it', function () {
    $this->actingAs($this->lena);

    $data = imageFor(commentBy($this->lena))->assertCreated()->json('data');
    $shown = $this->getJson(route('feedback-board.api.v1.reports.show', $this->item))->json('data.comments.0.attachments.0');

    expect($data)->toBe($shown)->toMatchArray(['name' => 'after.png', 'image' => true, 'created_at' => '2026-10-31T12:00:00+00:00']);
});

it('serves a developer\'s reply and internal note too', function (bool $internal) {
    $comment = commentBy($this->dev, ['author_role' => 'developer', 'is_internal' => $internal]);
    $this->actingAs($this->dev);

    imageFor($comment)->assertCreated();

    expect($comment->attachments()->count())->toBe(1);
})->with(['a reply' => false, 'a note' => true]);

it('refuses everyone but the author', function (string $author, string $sender) {
    $people = ['reporter' => $this->lena, 'developer' => $this->dev, 'another developer' => TestUser::create(['name' => 'Dev Two'])];
    $comment = commentBy($people[$author], ['author_role' => $author === 'reporter' ? 'reporter' : 'developer']);
    $this->actingAs($people[$sender]);

    imageFor($comment)->assertForbidden();

    expect(FeedbackAttachment::count())->toBe(0);
})->with([
    'a developer, for the reporter\'s comment' => ['reporter', 'developer'],
    'the reporter, for a developer\'s comment' => ['developer', 'reporter'],
    'a developer, for a colleague\'s comment' => ['developer', 'another developer'],
]);

it('refuses an author who may no longer reply', function () {
    $comment = commentBy($this->dev, ['author_role' => 'developer', 'is_internal' => true]);
    FeedbackBoard::resolveDevelopersUsing(fn () => false);
    $this->actingAs($this->dev);

    imageFor($comment)->assertForbidden();
});

it('asks a developer for the abilities the comment itself asked for', function (array $abilities, bool $taken) {
    $comment = commentBy($this->dev, ['author_role' => 'developer']);
    Gate::before(fn ($user, string $ability) => $abilities[$ability] ?? null);
    $this->actingAs($this->dev);

    imageFor($comment)->assertStatus($taken ? 201 : 403);

    expect(FeedbackAttachment::count())->toBe($taken ? 1 : 0);
})->with([
    // As in a host's own policy, where "reply" is for the reporter.
    'not the reporter\'s' => [['reply' => false], true],
    'the board\'s page' => [['viewAny' => false], false],
    'what is on it' => [['feedback-board.manage' => false], false],
]);

it('asks a reporter for the ability to reply', function () {
    $comment = commentBy($this->lena);
    Gate::before(fn ($user, string $ability) => $ability === 'reply' ? false : null);
    $this->actingAs($this->lena);

    imageFor($comment)->assertForbidden();
});

it('refuses everyone for a comment without an author', function () {
    $comment = FeedbackComment::factory()->for($this->item, 'item')->create(['author_role' => 'ai', 'author_type' => null, 'author_id' => null]);
    $this->actingAs($this->lena);

    imageFor($comment)->assertForbidden();
});

it('closes after half an hour', function () {
    $comment = commentBy($this->lena);
    $this->actingAs($this->lena);

    $this->travel(30)->minutes();
    imageFor($comment)->assertCreated();

    $this->travel(1)->seconds();
    imageFor($comment)->assertConflict()->assertJsonPath('code', 'expired')->assertJsonMissingPath('data');

    expect(FeedbackAttachment::count())->toBe(1);
});

it('takes as many images as a report takes files, on each comment', function () {
    config()->set('feedback-board.attachments.max_files', 2);
    [$first, $second] = [commentBy($this->lena), commentBy($this->lena)];
    $this->actingAs($this->lena);

    imageFor($first)->assertCreated();
    imageFor($first)->assertCreated();
    imageFor($first)->assertUnprocessable()
        ->assertJsonPath('errors.file.0', __('feedback-board::feedback-board.form.max_files_reached', ['count' => 2]));
    imageFor($second)->assertCreated();

    expect([$first->attachments()->count(), $second->attachments()->count()])->toBe([2, 1]);
});

it('takes images only', function (Closure $file) {
    config()->set('feedback-board.attachments.max_kb', 100);
    $this->actingAs($this->lena);

    imageFor(commentBy($this->lena), $file())->assertUnprocessable()->assertJsonValidationErrors(['file']);

    expect(FeedbackAttachment::count())->toBe(0);
})->with([
    'a pdf' => [fn () => UploadedFile::fake()->create('a.pdf', 10, 'application/pdf')],
    'too large' => [fn () => UploadedFile::fake()->image('a.png')->size(101)],
    'no file' => [fn () => 'after.png'],
]);

it('shares the limit of the files of reports', function () {
    config()->set('feedback-board.attachments.max_files', 100);
    $comment = commentBy($this->lena);
    $this->actingAs($this->lena);

    foreach (range(1, 30) as $ignored) {
        imageFor($comment)->assertCreated();
        $this->post(route('feedback-board.api.v1.reports.attachments.store', $this->item), ['file' => UploadedFile::fake()->image('a.png')])->assertCreated();
    }

    imageFor($comment)->assertTooManyRequests();
});

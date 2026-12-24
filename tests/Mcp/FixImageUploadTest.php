<?php

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{Cache, DB, Exceptions, Notification, Route, Schema, Storage};
use YousefAman\FeedbackBoard\Actions\{DiscardOutcomeReply, SendOutcomeReply};
use YousefAman\FeedbackBoard\Enums\PreparedReplyState;
use YousefAman\FeedbackBoard\Models\{FeedbackAttachment, FeedbackPreparedReply};
use YousefAman\FeedbackBoard\Services\PendingFixImage;


function withImage(): array
{
    [$reply, $url] = replyWithUploadLink();
    test()->post($url, ['image' => UploadedFile::fake()->image('after.png')])->assertOk();

    return [$reply->fresh(), $url];
}

it('keeps the link working after a refused upload', function () {
    [$reply, $url] = replyWithUploadLink();

    $this->post($url, ['image' => UploadedFile::fake()->create('notes.txt', 5, 'text/plain')], ['Accept' => 'application/json'])->assertStatus(422);
    expect($reply->fresh()->image_path)->toBeNull();

    $this->post($url, ['image' => UploadedFile::fake()->image('after.png')])->assertOk();
    expect($reply->fresh()->image_path)->not->toBeNull()->and($reply->fresh()->upload_token_hash)->toBeNull();

    $this->post($url, ['image' => UploadedFile::fake()->image('again.png')])->assertNotFound();
});

it('answers 404 with an empty body to every unauthorised request', function (Closure $mutate) {
    [$reply, $url, $token] = replyWithUploadLink();
    $url = $mutate($reply, $url, $token) ?? $url;

    $response = $this->post($url, ['image' => UploadedFile::fake()->image('after.png')]);

    $response->assertNotFound();
    expect($response->getContent())->toBe('')
        ->and($reply->fresh()->image_path)->toBeNull();
})->with([
    'wrong token' => [fn ($reply, $url) => route('feedback-board.mcp.fix-image', $reply).'?token='.str_repeat('a', 40)],
    'missing token' => [fn ($reply) => route('feedback-board.mcp.fix-image', $reply)],
    'array token' => [fn ($reply) => route('feedback-board.mcp.fix-image', $reply).'?token[]=x'],
    'empty token' => [fn ($reply) => route('feedback-board.mcp.fix-image', $reply).'?token='],
    'expired' => [function () { test()->travel(11)->minutes(); }],
    'approved' => [function ($reply) { approve($reply); }],
    'sent' => [function ($reply) { sendReplyFor($reply); }],
    'discarded' => [function ($reply) { app(DiscardOutcomeReply::class)->handle($reply); }],
    'unknown reply' => [fn ($reply) => str_replace('/'.$reply->id.'?', '/9999?', route('feedback-board.mcp.fix-image', $reply).'?token='.'x')],
    'non-numeric reply' => [fn ($reply) => str_replace('/'.$reply->id, '/abc', route('feedback-board.mcp.fix-image', $reply)).'?token=x'],
]);

function sendReplyFor(FeedbackPreparedReply $reply): void
{
    $reply->forceFill(['state' => PreparedReplyState::Approved, 'approved_by_type' => 'x', 'approved_by_id' => 1])->save();
    $reply->forceFill(['state' => PreparedReplyState::Sent])->save();
}

it('refuses with 422 and stores nothing, leaving the link working', function (Closure $payload, array $config) {
    [$reply, $url] = replyWithUploadLink();
    config()->set($config);

    $response = $this->post($url, $payload(), ['Accept' => 'application/json']);

    $response->assertStatus(422);
    expect($response->getContent())->not->toContain('token')->not->toContain('prepared')
        ->and($reply->fresh()->image_path)->toBeNull()
        ->and($reply->fresh()->upload_token_hash)->not->toBeNull()
        ->and(Storage::disk('local')->allFiles())->toBe([]);
})->with([
    'too big' => [fn () => ['image' => UploadedFile::fake()->image('big.png')->size(50)], ['feedback-board.attachments.max_kb' => 10]],
    'wrong field' => [fn () => ['picture' => UploadedFile::fake()->image('after.png')], []],
    'two files' => [fn () => ['image' => [UploadedFile::fake()->image('a.png'), UploadedFile::fake()->image('b.png')]], []],
    'no file' => [fn () => [], []],
]);

it('answers 422 as JSON even without an Accept header', function () {
    [, $url] = replyWithUploadLink();

    $this->post($url, [])->assertStatus(422)->assertJsonStructure(['errors']);
});

it('replaces the first link when a second is issued', function () {
    [$reply, $first] = replyWithUploadLink();
    $second = route('feedback-board.mcp.fix-image', $reply).'?token='.PendingFixImage::issueToken($reply->fresh());

    $this->post($first, ['image' => UploadedFile::fake()->image('a.png')])->assertNotFound();
    $this->post($second, ['image' => UploadedFile::fake()->image('a.png')])->assertOk();
});

it('puts the file on the attachments disk without an attachment row', function () {
    [$reply] = withImage();

    expect($reply->image_disk)->toBe('local')
        ->and($reply->image_path)->toStartWith('feedback-board/'.$reply->feedback_item_id.'/')
        ->and($reply->image_name)->toBe('after.png')
        ->and($reply->image_mime)->toBe('image/png')
        ->and($reply->image_size)->toBeGreaterThan(0)
        ->and(Storage::disk('local')->exists($reply->image_path))->toBeTrue()
        ->and(FeedbackAttachment::count())->toBe(0);
});

it('deletes the old file when a new upload replaces it', function () {
    [$reply] = withImage();
    $old = $reply->image_path;
    $url = route('feedback-board.mcp.fix-image', $reply).'?token='.PendingFixImage::issueToken($reply);

    $this->post($url, ['image' => UploadedFile::fake()->image('second.png')])->assertOk();

    $reply = $reply->fresh();
    expect($reply->image_name)->toBe('after.png')
        ->and(Storage::disk('local')->exists($old))->toBeFalse()
        ->and(Storage::disk('local')->exists($reply->image_path))->toBeTrue();
});

it('adds no image to a reply that was approved while the disk was writing', function () {
    [$reply, $url] = replyWithUploadLink();
    beforeNextTransaction(function () use ($reply) {
        Cache::store(config('feedback-board.destinations.lock_store'))->lock('feedback-board:prepared:'.$reply->feedback_item_id)->forceRelease();
        approve($reply->fresh());
    });

    $this->post($url, ['image' => UploadedFile::fake()->image('after.png')])->assertNotFound();

    expect($reply->fresh()->state)->toBe(PreparedReplyState::Approved)
        ->and($reply->fresh()->image_path)->toBeNull()
        ->and(Storage::disk('local')->allFiles())->toBe([]);
});

it('returns an approved reply to draft when a link is issued', function () {
    [$reply] = withImage();
    approve($reply);

    PendingFixImage::issueToken($reply->fresh());

    expect($reply->fresh()->state)->toBe(PreparedReplyState::Draft)
        ->and($reply->fresh()->approved_at)->toBeNull()
        ->and($reply->fresh()->image_path)->not->toBeNull();
});

it('deletes the file when the reply is discarded', function () {
    [$reply] = withImage();
    $path = $reply->image_path;

    app(DiscardOutcomeReply::class)->handle($reply);

    expect(Storage::disk('local')->exists($path))->toBeFalse()->and($reply->fresh()->image_path)->toBeNull();
});

it('deletes the file when another reply replaces it', function () {
    [$reply] = withImage();
    $path = $reply->image_path;

    prepare($reply->item, 'A new reply.');

    expect(Storage::disk('local')->exists($path))->toBeFalse();
});

it('deletes the file only after the transaction commits', function () {
    [$reply] = withImage();
    $path = $reply->image_path;

    try {
        DB::transaction(function () use ($reply) {
            app(DiscardOutcomeReply::class)->discard($reply);

            throw new RuntimeException('rollback');
        });
    } catch (RuntimeException) {
    }

    expect(Storage::disk('local')->exists($path))->toBeTrue()
        ->and($reply->fresh()->image_path)->toBe($path)
        ->and($reply->fresh()->state)->toBe(PreparedReplyState::Draft);
});

it('is throttled and uses no session middleware', function () {
    $route = Route::getRoutes()->getByName('feedback-board.mcp.fix-image');

    expect($route->gatherMiddleware())->toBe(['throttle:feedback-board-fix-image'])
        ->and($route->uri())->toEndWith('mcp/fix-image/{preparedReply}');
});

it('answers 404 and reads no table while the ceiling is off', function () {
    config()->set('feedback-board.mcp.outcomes', 'off');
    Schema::drop('feedback_prepared_replies');
    $queries = [];
    DB::listen(function ($q) use (&$queries) { $queries[] = $q->sql; });

    $response = $this->post(route('feedback-board.mcp.fix-image', ['preparedReply' => 1]).'?token=x', ['image' => UploadedFile::fake()->image('a.png')]);

    $response->assertNotFound();
    expect($response->getContent())->toBe('')->and($queries)->toBe([]);
});

function diskWhoseDeleteFails(string $name): void
{
    $fake = Storage::fake($name);
    Storage::set($name, new class($fake->getDriver(), $fake->getAdapter(), $fake->getConfig()) extends FilesystemAdapter
    {
        public function delete($paths)
        {
            throw new RuntimeException('The disk refused the delete.');
        }
    });
}

it('keeps the new image when deleting the old one fails', function () {
    [$reply] = withImage();
    diskWhoseDeleteFails('broken');
    $reply->forceFill(['image_disk' => 'broken', 'image_path' => 'old.png'])->save();
    $url = route('feedback-board.mcp.fix-image', $reply).'?token='.PendingFixImage::issueToken($reply->fresh());
    Exceptions::fake();

    $this->post($url, ['image' => UploadedFile::fake()->image('second.png')])->assertOk();

    $fresh = $reply->fresh();
    expect($fresh->image_disk)->toBe('local')
        ->and($fresh->image_path)->not->toBe('old.png')
        ->and(Storage::disk('local')->exists($fresh->image_path))->toBeTrue()
        ->and($fresh->upload_token_hash)->toBeNull();
    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'The disk refused the delete.');
});

it('names the stored image after its content, not the uploaded file name', function () {
    Notification::fake();
    [$reply, $url] = replyWithUploadLink();
    $png = UploadedFile::fake()->image('x.png');
    $path = tempnam(sys_get_temp_dir(), 'fb-shot');
    copy($png->getPathname(), $path);

    $this->post($url, ['image' => new UploadedFile($path, 'shot.html', 'text/html', null, true)])->assertOk();

    expect($reply->fresh()->image_name)->toBe('after.png')
        ->and($reply->fresh()->image_mime)->toBe('image/png');

    $comment = app(SendOutcomeReply::class)->handle($reply->fresh(), 'board', outcomeDeveloper('sender@x.com'));

    expect($comment->attachments()->sole()->original_name)->toBe('after.png');
});

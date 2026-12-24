<?php

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{DB, Storage};
use Illuminate\Validation\ValidationException;
use YousefAman\FeedbackBoard\Enums\AuthorRole;
use YousefAman\FeedbackBoard\Models\{FeedbackAttachment, FeedbackComment};
use YousefAman\FeedbackBoard\Models\FeedbackItem;
use YousefAman\FeedbackBoard\Services\AttachmentStorage;
use YousefAman\FeedbackBoard\Tests\TestUser;

beforeEach(function () {
    config()->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
    Storage::fake('local');
});

it('stores an allowed image on the private disk', function () {
    $item = FeedbackItem::factory()->create();
    $att = app(AttachmentStorage::class)->store(UploadedFile::fake()->image('shot.png'), $item);

    expect($att->feedback_item_id)->toBe($item->id)
        ->and($att->disk)->toBe('local');
    Storage::disk('local')->assertExists($att->path);
});

it('rejects a disallowed executable upload', function () {
    $item = FeedbackItem::factory()->create();
    app(AttachmentStorage::class)->store(UploadedFile::fake()->create('x.php', 10, 'application/x-php'), $item);
})->throws(ValidationException::class);

it('stores a name as the column takes it, and an image stays one', function (string $name, string $stored) {
    $image = UploadedFile::fake()->image('a.png');
    $item = FeedbackItem::factory()->create();

    $attachment = app(AttachmentStorage::class)->store(new UploadedFile($image->getPathname(), $name, 'image/png', null, true), $item);

    expect($attachment->fresh())->original_name->toBe($stored)->isImage()->toBeTrue();
})->with([
    'too long' => [str_repeat('ص', 300).'.png', str_repeat('ص', 251).'.png'],
    'the longest' => [str_repeat('a', 251).'.png', str_repeat('a', 251).'.png'],
    'not UTF-8' => ["\xE9cran.png", '?cran.png'],
]);

it('leaves no file behind when nothing was saved', function (string $method) {
    $item = FeedbackItem::factory()->create();
    FeedbackAttachment::creating(fn () => throw new RuntimeException('The database is gone.'));

    expect(fn () => app(AttachmentStorage::class)->$method(UploadedFile::fake()->image('a.png'), $item))->toThrow(RuntimeException::class, 'The database is gone.')
        ->and(Storage::disk('local')->allFiles())->toBe([]);
})->with(['store', 'add']);

it('leaves no file behind when the report has all it may have', function () {
    config()->set('feedback-board.attachments.max_files', 1);
    $item = FeedbackItem::factory()->create();
    $first = app(AttachmentStorage::class)->add(UploadedFile::fake()->image('a.png'), $item);

    expect(fn () => app(AttachmentStorage::class)->add(UploadedFile::fake()->image('b.png'), $item))->toThrow(ValidationException::class)
        ->and(Storage::disk('local')->allFiles())->toBe([$first->path]);
});

it('keeps the file of a row that was saved, whatever fails after it', function (string $method) {
    $item = FeedbackItem::factory()->create();
    FeedbackAttachment::created(fn () => DB::afterCommit(fn () => throw new RuntimeException('The CRM is down.')));

    expect(fn () => app(AttachmentStorage::class)->$method(UploadedFile::fake()->image('a.png'), $item))->toThrow(RuntimeException::class);

    Storage::disk('local')->assertExists(FeedbackAttachment::sole()->path);
})->with(['store', 'add']);

it('locks nothing while the disk writes', function (string $method) {
    $image = UploadedFile::fake()->image('a.png');
    $file = new class($image->getPathname(), 'a.png', 'image/png', null, true) extends UploadedFile
    {
        public ?int $open = null;

        public function store($path = '', $options = [])
        {
            $this->open = DB::transactionLevel();

            return parent::store($path, $options);
        }
    };

    app(AttachmentStorage::class)->$method($file, FeedbackItem::factory()->create());

    expect($file->open)->toBe(0);
})->with(['store', 'add']);

it('starts with a write, as SQLite waits for another writer only then', function () {
    $item = FeedbackItem::factory()->create();
    DB::enableQueryLog();

    app(AttachmentStorage::class)->add(UploadedFile::fake()->image('a.png'), $item);

    expect(DB::getQueryLog()[0]['query'])->toStartWith('update');
});

it('gates attachment downloads to authorized users', function () {
    config()->set('feedback-board.authorization.developer_resolver', fn ($u) => $u->name === 'Dev');
    Storage::fake('local');
    $client = TestUser::create(['name' => 'Client', 'email' => 'c@x.com']);
    $stranger = TestUser::create(['name' => 'Nope', 'email' => 'n@x.com']);
    $item = FeedbackItem::factory()->for($client, 'reporter')->create();
    $att = app(AttachmentStorage::class)->store(UploadedFile::fake()->image('s.png'), $item);

    $this->actingAs($stranger)->get(route('feedback-board.attachments.show', $att))->assertForbidden();
    $this->actingAs($client)->get(route('feedback-board.attachments.show', $att))->assertOk();
});

function fbClientWithItem(): array
{
    config()->set('feedback-board.authorization.developer_resolver', fn ($u) => $u->name === 'Dev');
    $client = TestUser::create(['name' => 'Client', 'email' => 'c@x.com']);

    return [$client, FeedbackItem::factory()->for($client, 'reporter')->create()];
}

it('serves allow-listed images inline under a locked-down policy', function () {
    [$client, $item] = fbClientWithItem();
    $attachment = app(AttachmentStorage::class)->store(UploadedFile::fake()->image('shot.png'), $item);

    $response = $this->actingAs($client)->get(route('feedback-board.attachments.show', $attachment))->assertOk();

    expect($response->headers->get('Content-Type'))->toBe('image/png')
        ->and($response->headers->get('Content-Disposition'))->toStartWith('inline')
        ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($response->headers->get('Content-Security-Policy'))->toBe("default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox")
        ->and($response->headers->get('Cache-Control'))->toContain('private')->toContain('max-age=3600');
});

it('downloads SVG, PDF and type/extension mismatches instead of rendering them', function (string $name, string $mime) {
    [$client, $item] = fbClientWithItem();
    $attachment = FeedbackAttachment::create([
        'feedback_item_id' => $item->id, 'disk' => 'local', 'path' => 'feedback-board/'.$item->id.'/'.$name,
        'original_name' => $name, 'mime' => $mime, 'size' => 3,
    ]);
    Storage::disk('local')->put($attachment->path, 'abc');

    $response = $this->actingAs($client)->get(route('feedback-board.attachments.show', $attachment))->assertOk();

    expect($response->headers->get('Content-Disposition'))->toStartWith('attachment');
})->with([
    ['logo.svg', 'image/svg+xml'],
    ['spec.pdf', 'application/pdf'],
    ['photo.png', 'image/jpeg'],
    ['page.png', 'text/html'],
]);

it('returns 404 when the file is gone from the disk', function () {
    [$client, $item] = fbClientWithItem();
    $attachment = app(AttachmentStorage::class)->store(UploadedFile::fake()->image('shot.png'), $item);
    Storage::disk('local')->delete($attachment->path);

    $this->actingAs($client)->get(route('feedback-board.attachments.show', $attachment))->assertNotFound();
});

it('serves an internal note\'s images to developers only', function () {
    [$client, $item] = fbClientWithItem();
    $dev = TestUser::create(['name' => 'Dev', 'email' => 'd@x.com']);
    $note = FeedbackComment::factory()->for($item, 'item')->create(['is_internal' => true, 'author_role' => AuthorRole::Developer]);
    $reply = FeedbackComment::factory()->for($item, 'item')->create(['is_internal' => false, 'author_role' => AuthorRole::Developer]);
    $secret = app(AttachmentStorage::class)->store(UploadedFile::fake()->image('secret.png'), $item, $note);
    $public = app(AttachmentStorage::class)->store(UploadedFile::fake()->image('public.png'), $item, $reply);

    $this->actingAs($client)->get(route('feedback-board.attachments.show', $secret))->assertForbidden();
    $this->actingAs($client)->get(route('feedback-board.attachments.show', $public))->assertOk();
    $this->actingAs($dev)->get(route('feedback-board.attachments.show', $secret))->assertOk();
});

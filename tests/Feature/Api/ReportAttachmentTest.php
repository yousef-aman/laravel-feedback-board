<?php

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use YousefAman\FeedbackBoard\Models\FeedbackAttachment;
use YousefAman\FeedbackBoard\Models\FeedbackItem;
use YousefAman\FeedbackBoard\Tests\TestUser;

beforeEach(function () {
    Storage::fake('local');
});

function apiReporterWithReport(string $email = 'c@x.com'): array
{
    $user = TestUser::create(['name' => 'Client', 'email' => $email]);

    return [$user, FeedbackItem::factory()->for($user, 'reporter')->create()];
}

function apiUpload($test, $user, FeedbackItem $item, string $name = 'a.png')
{
    return $test->actingAs($user)->post(
        route('feedback-board.api.v1.reports.attachments.store', $item),
        ['file' => UploadedFile::fake()->image($name)],
    );
}

it('stores a file for the report\'s reporter', function () {
    [$user, $item] = apiReporterWithReport();

    apiUpload($this, $user, $item)
        ->assertCreated()
        ->assertJsonPath('data.name', 'a.png')
        ->assertJsonStructure(['data' => ['id', 'name', 'size']]);

    $attachment = $item->attachments()->first();
    expect($item->attachments()->count())->toBe(1)
        ->and($attachment->feedback_comment_id)->toBeNull();
    Storage::disk('local')->assertExists($attachment->path);
});

it('makes the first uploaded image the cover', function () {
    [$user, $item] = apiReporterWithReport();

    apiUpload($this, $user, $item, 'a.png')->assertCreated();
    apiUpload($this, $user, $item, 'b.png')->assertCreated();

    expect($item->coverAttachment->original_name)->toBe('a.png');
});

it('keeps the address of 1.2, also in an app that binds "report" to a model of its own', function () {
    Route::model('report', TestUser::class);
    [$user, $item] = apiReporterWithReport();

    $this->actingAs($user)
        ->post(route('feedback-board.api.v1.reports.attachments.store', ['report' => $item->id]), ['file' => UploadedFile::fake()->image('a.png')])
        ->assertCreated();

    expect($item->attachments()->count())->toBe(1);
});

it('answers 404 about a report that does not exist', function () {
    [$user, $item] = apiReporterWithReport();

    $this->actingAs($user)
        ->post(route('feedback-board.api.v1.reports.attachments.store', $item->id + 1), ['file' => UploadedFile::fake()->image('a.png')])
        ->assertNotFound()
        ->assertHeader('Content-Type', 'application/json');
});

it('refuses another signed-in user', function () {
    [, $item] = apiReporterWithReport();
    $other = TestUser::create(['name' => 'Other', 'email' => 'o@x.com']);

    apiUpload($this, $other, $item)->assertForbidden();

    expect(FeedbackAttachment::count())->toBe(0);
});

it('refuses a developer who is not the reporter', function () {
    config()->set('feedback-board.authorization.developer_resolver', fn ($u) => $u->name === 'Dev');
    [, $item] = apiReporterWithReport();
    $dev = TestUser::create(['name' => 'Dev', 'email' => 'd@x.com']);

    apiUpload($this, $dev, $item)->assertForbidden();

    expect(FeedbackAttachment::count())->toBe(0);
});

it('answers 401 as JSON to a guest who sent no Accept header', function () {
    [, $item] = apiReporterWithReport();

    $this->post(route('feedback-board.api.v1.reports.attachments.store', $item), ['file' => UploadedFile::fake()->image('a.png')])
        ->assertUnauthorized()
        ->assertExactJson(['message' => 'Unauthenticated.']);
});

it('refuses a file after the window', function () {
    [$user, $item] = apiReporterWithReport();

    $item->forceFill(['created_at' => now()->subMinutes(31)])->save();
    apiUpload($this, $user, $item)->assertStatus(409);
    expect(FeedbackAttachment::count())->toBe(0);

    $item->forceFill(['created_at' => now()->subMinutes(29)])->save();
    apiUpload($this, $user, $item)->assertCreated();
});

it('refuses the file after max_files', function () {
    config()->set('feedback-board.attachments.max_files', 2);
    [$user, $item] = apiReporterWithReport();

    apiUpload($this, $user, $item, 'a.png')->assertCreated();
    apiUpload($this, $user, $item, 'b.png')->assertCreated();

    apiUpload($this, $user, $item, 'c.png')
        ->assertStatus(422)
        ->assertJsonPath('errors.file.0', __('feedback-board::feedback-board.form.max_files_reached', ['count' => 2]));
    expect($item->attachments()->count())->toBe(2);
});

it('does not count attachments of comments towards the cap', function () {
    config()->set('feedback-board.attachments.max_files', 1);
    [$user, $item] = apiReporterWithReport();
    $comment = \YousefAman\FeedbackBoard\Models\FeedbackComment::factory()->for($item, 'item')->create();
    $item->attachments()->create([
        'feedback_comment_id' => $comment->id,
        'disk' => 'local',
        'path' => 'x/y.png',
        'original_name' => 'y.png',
        'mime' => 'image/png',
        'size' => 10,
    ]);

    apiUpload($this, $user, $item)->assertCreated();
});

it('refuses a wrong type and an oversized file', function () {
    [$user, $item] = apiReporterWithReport();

    $this->actingAs($user)->post(
        route('feedback-board.api.v1.reports.attachments.store', $item),
        ['file' => UploadedFile::fake()->create('a.exe', 5, 'application/x-msdownload')],
    )->assertStatus(422)->assertJsonValidationErrors('file');

    config()->set('feedback-board.attachments.max_kb', 1);
    $this->actingAs($user)->post(
        route('feedback-board.api.v1.reports.attachments.store', $item),
        ['file' => UploadedFile::fake()->create('big.png', 5, 'image/png')],
    )->assertStatus(422)->assertJsonValidationErrors('file');
    expect(FeedbackAttachment::count())->toBe(0);
});

it('requires a file', function () {
    [$user, $item] = apiReporterWithReport();

    $this->actingAs($user)->post(route('feedback-board.api.v1.reports.attachments.store', $item), [])
        ->assertStatus(422)->assertJsonValidationErrors('file');
});

it('limits uploads per user', function () {
    config()->set('feedback-board.attachments.max_files', 100);
    [$user, $item] = apiReporterWithReport();

    for ($i = 0; $i < 60; $i++) {
        apiUpload($this, $user, $item)->assertCreated();
    }

    apiUpload($this, $user, $item)->assertStatus(429);
});

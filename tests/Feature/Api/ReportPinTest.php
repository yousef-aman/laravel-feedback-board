<?php

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use YousefAman\FeedbackBoard\Api\ReportPin;
use YousefAman\FeedbackBoard\Models\FeedbackItem;
use YousefAman\FeedbackBoard\Tests\TestUser;

function pinnedStoreUrl(array $query): string
{
    return route('feedback-board.api.v1.reports.store', $query);
}

beforeEach(function () {
    $this->user = TestUser::create(['name' => 'Lena Hart', 'email' => 'lena@x.com']);
});

it('runs a pinned request in the pinned locale', function () {
    app()->setLocale('en');

    $this->actingAs($this->user)
        ->postJson(pinnedStoreUrl(ReportPin::query('web', 'ar')), ['type' => 'bug', 'title' => 'Save fails'])
        ->assertCreated();

    expect(FeedbackItem::sole()->meta['locale'])->toBe('ar')
        ->and(app()->getLocale())->toBe('en');
});

it('answers validation in the pinned locale', function () {
    Storage::fake('local');
    config()->set('feedback-board.attachments.max_files', 1);
    $item = FeedbackItem::factory()->for($this->user, 'reporter')->create();
    $url = route('feedback-board.api.v1.reports.attachments.store', [$item, ...ReportPin::query('web', 'ar')]);

    $this->actingAs($this->user)->post($url, ['file' => UploadedFile::fake()->image('a.png')])->assertCreated();

    $this->actingAs($this->user)->post($url, ['file' => UploadedFile::fake()->image('b.png')], ['Accept' => 'application/json'])
        ->assertStatus(422)
        ->assertJsonPath('errors.file.0', trans('feedback-board::feedback-board.form.max_files_reached', ['count' => 1], 'ar'));
    expect(trans('feedback-board::feedback-board.form.max_files_reached', ['count' => 1], 'ar'))
        ->not->toBe(trans('feedback-board::feedback-board.form.max_files_reached', ['count' => 1], 'en'));
});

it('refuses a pin that does not verify', function (Closure $tamper) {
    $query = $tamper(ReportPin::query('web', 'ar'));

    $this->actingAs($this->user)
        ->postJson(pinnedStoreUrl($query), ['type' => 'bug', 'title' => 'Save fails'])
        ->assertForbidden();

    expect(FeedbackItem::count())->toBe(0);
})->with([
    'guard changed' => [fn (array $q) => ['guard' => 'api'] + $q],
    'locale changed' => [fn (array $q) => ['locale' => 'fr'] + $q],
    'signature changed' => [fn (array $q) => ['signature' => str_repeat('0', 64)] + $q],
    'signature missing' => [fn (array $q) => ['guard' => $q['guard'], 'locale' => $q['locale']]],
    'guard only' => [fn (array $q) => ['guard' => $q['guard']]],
    'signature only' => [fn (array $q) => ['signature' => $q['signature']]],
    'an array value' => [fn (array $q) => ['guard' => ['web']] + $q],
]);

it('refuses a signed pin for a guard that does not exist', function () {
    $query = ReportPin::query('ghost', 'ar');

    $this->actingAs($this->user)
        ->postJson(pinnedStoreUrl($query), ['type' => 'bug', 'title' => 'Save fails'])
        ->assertForbidden();
});

it('refuses a signed pin with a malformed locale', function () {
    $query = ReportPin::query('web', '../ar');

    $this->actingAs($this->user)
        ->postJson(pinnedStoreUrl($query), ['type' => 'bug', 'title' => 'Save fails'])
        ->assertForbidden();
});

it('handles a request with no pin like before', function () {
    $this->actingAs($this->user)
        ->postJson(route('feedback-board.api.v1.reports.store'), ['type' => 'bug', 'title' => 'Save fails'])
        ->assertCreated();

    expect(FeedbackItem::sole()->meta['locale'])->toBe('en');
});

it('verifies behind a proxy that changes host and scheme', function () {
    $query = ReportPin::query('web', 'ar');

    $this->actingAs($this->user)
        ->call('POST', '/'.config('feedback-board.route_prefix', 'feedback-board').'/api/v1/reports?'.http_build_query($query), [
            'type' => 'bug', 'title' => 'Save fails',
        ], [], [], ['HTTP_HOST' => 'other.test', 'HTTPS' => 'on', 'HTTP_ACCEPT' => 'application/json'])
        ->assertCreated();
});

it('carries the pin to the attachments URL', function () {
    $query = ReportPin::query('web', 'ar');

    $pinned = $this->actingAs($this->user)
        ->postJson(pinnedStoreUrl($query), ['type' => 'bug', 'title' => 'Save fails'])
        ->assertCreated()->json('data.attachments.url');
    parse_str((string) parse_url($pinned, PHP_URL_QUERY), $carried);
    expect($carried)->toBe($query);

    $plain = $this->actingAs($this->user)
        ->postJson(route('feedback-board.api.v1.reports.store'), ['type' => 'bug', 'title' => 'Save fails'])
        ->assertCreated()->json('data.attachments.url');
    expect(parse_url($plain, PHP_URL_QUERY))->toBeNull();
});

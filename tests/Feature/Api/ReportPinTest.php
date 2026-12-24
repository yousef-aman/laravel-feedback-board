<?php

use Illuminate\Http\{Request, UploadedFile};
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\HttpException;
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

it('accepts a locale with a modifier', function () {
    $this->actingAs($this->user)
        ->postJson(pinnedStoreUrl(ReportPin::query('web', 'sr@latin')), ['type' => 'bug', 'title' => 'Save fails'])
        ->assertCreated();

    expect(FeedbackItem::sole()->meta['locale'])->toBe('sr@latin');
});

it('refuses a page that was made for someone else', function () {
    Storage::fake('local');
    $this->actingAs($this->user);
    $query = ReportPin::query('web', 'ar');
    $other = TestUser::create(['name' => 'Someone else', 'email' => 'other@x.com']);
    $own = FeedbackItem::factory()->for($other, 'reporter')->create();
    $this->actingAs($other);

    $this->post(pinnedStoreUrl($query), ['type' => 'bug', 'title' => 'Save fails'], ['Accept' => 'text/html'])
        ->assertUnauthorized()->assertExactJson(['message' => 'Unauthenticated.']);
    $this->post(route('feedback-board.api.v1.reports.attachments.store', [$own, ...$query]), ['file' => UploadedFile::fake()->image('a.png')])
        ->assertUnauthorized()->assertExactJson(['message' => 'Unauthenticated.']);

    expect(FeedbackItem::sole()->id)->toBe($own->id)
        ->and($own->attachments()->count())->toBe(0);
});

it('names the user by a digest that only the app can make', function () {
    $digest = function (TestUser $user): string {
        $this->actingAs($user);

        return ReportPin::query('web', 'ar')['user'];
    };
    $other = TestUser::create(['name' => 'Someone else', 'email' => 'other@x.com']);
    $first = $digest($this->user);

    expect($first)->toMatch('/^[0-9a-f]{16}$/')
        ->and($digest($other))->not->toBe($first)
        ->and($digest($this->user))->toBe($first);

    config()->set('app.key', 'base64:'.base64_encode(str_repeat('b', 32)));
    expect($digest($this->user))->not->toBe($first);
});

it('refuses a pin whose user does not verify', function (Closure $tamper) {
    $this->actingAs($this->user);

    $this->postJson(pinnedStoreUrl($tamper(ReportPin::query('web', 'ar'))), ['type' => 'bug', 'title' => 'Save fails'])
        ->assertForbidden();

    expect(FeedbackItem::count())->toBe(0);
})->with([
    'user changed' => [fn (array $q) => ['user' => str_repeat('0', 16)] + $q],
    'user removed' => [fn (array $q) => array_diff_key($q, ['user' => 1])],
    'an array user' => [fn (array $q) => ['user' => [$q['user']]] + $q],
    'user only' => [fn (array $q) => ['user' => $q['user']]],
]);

it('takes an address signed before it named a user', function () {
    $query = ['guard' => 'web', 'locale' => 'ar', 'signature' => hash_hmac('sha256', 'feedback-board.pin|web|ar', config('app.key'))];

    $this->actingAs($this->user)
        ->postJson(pinnedStoreUrl($query), ['type' => 'bug', 'title' => 'Save fails'])
        ->assertCreated();

    expect(FeedbackItem::sole()->meta['locale'])->toBe('ar');
});

it('keeps the user in the attachments URL', function () {
    Storage::fake('local');
    $this->actingAs($this->user);
    $query = ReportPin::query('web', 'ar');

    $url = $this->postJson(pinnedStoreUrl($query), ['type' => 'bug', 'title' => 'Save fails'])
        ->assertCreated()->json('data.attachments.url');
    parse_str((string) parse_url($url, PHP_URL_QUERY), $carried);
    expect($carried)->toBe($query)->toHaveKey('user');

    $this->postJson($url, ['file' => UploadedFile::fake()->image('a.png')])->assertCreated();
    $this->actingAs(TestUser::create(['name' => 'Someone else', 'email' => 'other@x.com']))
        ->postJson($url, ['file' => UploadedFile::fake()->image('b.png')])->assertUnauthorized();
});

it('takes a page that was signed before the key of the app changed', function () {
    Storage::fake('local');
    $this->actingAs($this->user);
    $page = ReportPin::query('web', 'ar');
    config()->set('app.previous_keys', [config('app.key')]);
    config()->set('app.key', 'base64:'.base64_encode(str_repeat('b', 32)));

    $attachments = $this->postJson(pinnedStoreUrl($page), ['type' => 'bug', 'title' => 'Save fails'])->assertCreated()->json('data.attachments.url');

    expect($attachments)->not->toContain($page['signature']);
    $this->post($attachments, ['file' => UploadedFile::fake()->image('a.png')])->assertCreated();
});

it('takes no page signed with a key the app does not have, nor with an empty one', function (string $key) {
    $current = config('app.key');
    config()->set('app.key', $key);
    $page = ReportPin::query('web', 'ar');
    config()->set('app.key', $current);
    config()->set('app.previous_keys', ['', 'base64:'.base64_encode(str_repeat('b', 32))]);

    expect(fn () => ReportPin::verify(Request::create('/', 'GET', $page)))->toThrow(HttpException::class);
})->with(['another key' => 'base64:'.base64_encode(str_repeat('c', 32)), 'an empty key' => '']);

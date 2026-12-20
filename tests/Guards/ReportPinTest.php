<?php

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use YousefAman\FeedbackBoard\Api\ReportPin;
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Models\FeedbackItem;
use YousefAman\FeedbackBoard\Tests\Filament\FilamentTestUser;
use YousefAman\FeedbackBoard\Tests\Guards\TestClient;

function pinnedCreate($test, ?string $guard)
{
    $query = $guard === null ? [] : ReportPin::query($guard, 'en');

    return $test->postJson(route('feedback-board.api.v1.reports.store', $query), ['type' => 'bug', 'title' => 'Save fails']);
}

beforeEach(function () {
    $this->staffAndClients();
    $this->staff = FilamentTestUser::create(['name' => 'Staff']);
    $this->client = TestClient::create(['name' => 'Client', 'email' => 'c@x.com']);
});

it('files the report as the pinned guard\'s user when two sessions are signed in', function () {
    $this->signIn($this->staff, 'web')->signIn($this->client, 'client');

    pinnedCreate($this, 'client')->assertCreated();

    $item = FeedbackItem::sole();
    expect($item->isReportedBy($this->client))->toBeTrue()
        ->and($item->isReportedBy($this->staff))->toBeFalse();
});

it('answers 401 when nobody is signed in on the pinned guard', function () {
    $this->signIn($this->staff, 'web');

    pinnedCreate($this, 'client')->assertUnauthorized();

    expect(FeedbackItem::count())->toBe(0);
});

it('recognises a pinned guard while auth.guards is null', function () {
    config()->set('feedback-board.auth.guards', null);
    $this->signIn($this->client, 'client');

    pinnedCreate($this, 'client')->assertCreated();

    expect(FeedbackItem::sole()->isReportedBy($this->client))->toBeTrue();
});

it('recognises nobody when the pinned guard is not a configured guard', function () {
    config()->set('feedback-board.auth.guards', ['web']);
    $this->signIn($this->client, 'client');

    pinnedCreate($this, 'client')->assertUnauthorized();
});

it('uses the default order without a pin', function () {
    $this->signIn($this->staff, 'web')->signIn($this->client, 'client');

    pinnedCreate($this, null)->assertCreated();

    expect(FeedbackItem::sole()->isReportedBy($this->staff))->toBeTrue();
});

it('does not keep the pin for the next request', function () {
    $this->signIn($this->staff, 'web')->signIn($this->client, 'client');
    pinnedCreate($this, 'client')->assertCreated();

    $this->nextRequest();
    pinnedCreate($this, null)->assertCreated();

    $items = FeedbackItem::orderBy('id')->get();
    expect($items[0]->isReportedBy($this->client))->toBeTrue()
        ->and($items[1]->isReportedBy($this->staff))->toBeTrue();
});

it('lets only the pinned guard\'s reporter add a file', function () {
    Storage::fake('local');
    $this->signIn($this->staff, 'web')->signIn($this->client, 'client');
    $query = ReportPin::query('client', 'en');
    $own = FeedbackItem::factory()->for($this->client, 'reporter')->create();
    $staffs = FeedbackItem::factory()->for($this->staff, 'reporter')->create();

    $this->postJson(route('feedback-board.api.v1.reports.attachments.store', [$own, ...$query]), ['file' => UploadedFile::fake()->image('a.png')])
        ->assertCreated();

    $this->nextRequest();
    $this->postJson(route('feedback-board.api.v1.reports.attachments.store', [$staffs, ...$query]), ['file' => UploadedFile::fake()->image('b.png')])
        ->assertForbidden();
});

it('pins the guard of the page the document was built on', function () {
    $this->signIn($this->staff, 'web')->signIn($this->client, 'client');
    Auth::shouldUse('client');

    $url = FeedbackBoard::reportConfig()['urls']['reports'];
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    expect($query['guard'])->toBe('client');

    $this->nextRequest();
    $this->postJson($url, ['type' => 'bug', 'title' => 'Save fails'])->assertCreated();

    $item = FeedbackItem::sole();
    expect($item->isReportedBy($this->client))->toBeTrue()
        ->and($item->isReportedBy($this->staff))->toBeFalse();
});

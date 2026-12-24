<?php

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{DB, Gate, Route};
use Illuminate\Testing\TestResponse;
use YousefAman\FeedbackBoard\Api\ReportPin;
use YousefAman\FeedbackBoard\Models\{FeedbackActivity, FeedbackAttachment, FeedbackComment, FeedbackItem};
use YousefAman\FeedbackBoard\Tests\Guards\TestClient;
use YousefAman\FeedbackBoard\Tests\Support\ContractScenario;

/** Sends what the endpoint takes, about a report of Lena's that asks and a comment she has just written. */
function callReporterEndpoint(string $name, array $query = []): TestResponse
{
    [$method, $about, $body] = match ($name) {
        'config', 'reports.index' => ['GET', [], []],
        'reports.show' => ['GET', ['feedbackReport' => 8], []],
        'reports.replies.store' => ['POST', ['feedbackReport' => 8], ['body' => 'Any news?']],
        'reports.answer.store' => ['POST', ['feedbackReport' => 8], ['fixed' => '1', 'asked_at' => '2026-06-13T15:00:00+00:00']],
        'comments.attachments.store' => ['POST', ['feedbackComment' => test()->comment->id], ['file' => UploadedFile::fake()->image('after.png')]],
    };

    // No Accept header: the answer is JSON all the same.
    return test()->call($method, route('feedback-board.api.v1.'.$name, [...$about, ...$query]), $body);
}

/** Nothing was written about the report, and nobody has read it. */
function expectReportUntouched(): void
{
    expect(FeedbackItem::find(8))->reporter_read_at->toBeNull()->reporter_answer->toBeNull()
        ->and([FeedbackComment::count(), FeedbackAttachment::count(), FeedbackActivity::count()])->toBe(test()->rows);
}

dataset('one report', ['reports.show', 'reports.replies.store', 'reports.answer.store', 'comments.attachments.store']);
dataset('reporter endpoints', ['config', 'reports.index', 'reports.show', 'reports.replies.store', 'reports.answer.store', 'comments.attachments.store']);

beforeEach(function () {
    $this->scenario = ContractScenario::seed();
    $this->omar = $this->scenario->person('omar');
    $this->lena = $this->scenario->person('lena');
    $this->yara = $this->scenario->person('yara');
    $this->comment = FeedbackComment::factory()->for($this->scenario->report('asking'), 'item')->for($this->lena, 'author')->create(['author_role' => 'reporter']);
    $this->rows = [FeedbackComment::count(), FeedbackAttachment::count(), FeedbackActivity::count()];
});

it('answers a guest with a JSON 401', function (string $name) {
    callReporterEndpoint($name)->assertUnauthorized()->assertExactJson(['message' => 'Unauthenticated.']);

    expectReportUntouched();
})->with('reporter endpoints');

it('answers the reporter', function (string $name) {
    $this->actingAs($this->lena, 'client');

    callReporterEndpoint($name)->assertSuccessful()->assertHeader('Content-Type', 'application/json');
})->with('reporter endpoints');

it('refuses another reporter', function (string $name) {
    $this->actingAs($this->yara, 'client');

    callReporterEndpoint($name)->assertForbidden();

    expectReportUntouched();
})->with('one report');

it('refuses a developer, even one whose number is the reporter\'s on another guard', function (string $name) {
    expect($this->omar->getKey())->toBe($this->lena->getKey());
    $this->actingAs($this->omar);

    callReporterEndpoint($name)->assertForbidden();

    expectReportUntouched();
})->with('one report');

it('asks the gate, so a host that denies a reporter there denies them here', function (string $name) {
    Gate::before(fn () => false);
    $this->actingAs($this->lena, 'client');

    callReporterEndpoint($name)->assertForbidden();

    expectReportUntouched();
})->with('one report');

it('keeps a report to its reporter, even from someone the gate allows everything', function (string $name) {
    Gate::before(fn () => true);
    $this->actingAs($this->yara, 'client');

    callReporterEndpoint($name)->assertForbidden();

    expectReportUntouched();
})->with('one report');

it('has nothing for a user who may not report and has no reports', function () {
    Gate::before(fn () => false);
    $this->actingAs(TestClient::create(['name' => 'New']), 'client');

    callReporterEndpoint('reports.index')->assertForbidden();
    callReporterEndpoint('config')->assertOk()->assertExactJson(['data' => null]);
});

it('answers for the guard of the page, whoever else is signed in', function (string $name) {
    $this->actingAs($this->lena, 'client')->actingAs($this->omar, 'web');

    callReporterEndpoint($name, ReportPin::query('web', 'en'))->assertForbidden();
    callReporterEndpoint($name)->assertForbidden();
    expectReportUntouched();

    callReporterEndpoint($name, ReportPin::query('client', 'en'))->assertSuccessful();
})->with('one report');

it('keeps answering a page when someone else signs in on another guard', function (string $name) {
    $this->actingAs($this->lena, 'client');
    $page = ReportPin::query('client', 'en');
    // Not Omar: his id is Lena's too, which would hide a mix-up of the guards.
    $this->actingAs($this->scenario->person('dana'), 'web');

    expect(ReportPin::query('client', 'en'))->toBe($page);
    callReporterEndpoint($name, $page)->assertSuccessful();
})->with('one report');

it('lists the reports of the page\'s user when two are signed in', function () {
    $this->actingAs($this->lena, 'client')->actingAs($this->omar, 'web');

    callReporterEndpoint('reports.index', ReportPin::query('client', 'en'))->assertOk()->assertJsonCount(7, 'data');
    callReporterEndpoint('reports.index', ReportPin::query('web', 'en'))->assertOk()->assertJsonPath('data.*.id', [6]);
});

it('answers 401 to a page made for someone else, who has signed out since', function (string $name) {
    $this->actingAs($this->yara, 'client');
    $page = ReportPin::query('client', 'en');
    $this->actingAs($this->lena, 'client');

    callReporterEndpoint($name, $page)->assertUnauthorized()->assertExactJson(['message' => 'Unauthenticated.']);

    expectReportUntouched();
})->with('reporter endpoints');

it('answers 404 for what does not exist', function (string $method, string $path) {
    $this->actingAs($this->lena, 'client');

    $this->call($method, "feedback-board/api/v1/{$path}")->assertNotFound()->assertHeader('Content-Type', 'application/json');
})->with([
    ['GET', 'reports/999'],
    ['POST', 'reports/999/replies'],
    ['POST', 'reports/999/answer'],
    ['POST', 'comments/999/attachments'],
]);

it('answers 404 to an id that no row can have, without asking the database', function (string $method, string $path) {
    $this->actingAs($this->lena, 'client');
    DB::enableQueryLog();

    $this->call($method, "feedback-board/api/v1/{$path}")->assertNotFound();

    expect(DB::getQueryLog())->toBe([]);
})->with([
    ['GET', 'reports/abc'],
    ['POST', 'reports/abc/attachments'],
    ['POST', 'reports/abc/replies'],
    ['POST', 'reports/abc/answer'],
    ['POST', 'comments/abc/attachments'],
    ['GET', 'board/reports/abc'],
    // More than PostgreSQL's bigint takes.
    ['GET', 'reports/9223372036854775808'],
    ['POST', 'reports/9223372036854775808/replies'],
    ['POST', 'comments/9223372036854775808/attachments'],
    ['GET', 'board/reports/9223372036854775808'],
]);

it('finds its own reports and comments in an app that binds these words to its models', function (string $name) {
    Route::model('report', TestClient::class);
    Route::model('comment', TestClient::class);
    $this->actingAs($this->lena, 'client');

    callReporterEndpoint($name)->assertSuccessful();
})->with('one report');

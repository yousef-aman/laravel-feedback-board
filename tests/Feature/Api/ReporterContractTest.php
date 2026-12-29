<?php

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use YousefAman\FeedbackBoard\Api\ReportPin;
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Tests\Support\ContractScenario;

/** As the screens ask: with the query their configuration gave them. */
function reporterAsks(string $method, string $name, array $parameters = [], array $body = []): TestResponse
{
    $query = ReportPin::query(FeedbackBoard::resolveUser()['guard'], 'en');

    return test()->json($method, route('feedback-board.api.v1.'.$name, [...$parameters, ...$query]), $body);
}

function onePixelImage(string $name): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
}

beforeEach(function () {
    Notification::fake();
    $this->scenario = ContractScenario::seed();
    $this->actingAs($this->scenario->person('lena'), 'client');
});

it('configures the button as recorded', function (string $record, bool $mayReport) {
    FeedbackBoard::resolveReportersUsing(fn () => $mayReport);

    ContractScenario::assertRecorded($record, $this->getJson(route('feedback-board.api.v1.config', ['lang' => 'en']))->assertOk());
})->with([
    ['config-form', true],
    ['config-reports', false],
]);

it('configures the reports screen as recorded', function () {
    ContractScenario::assertRecorded('reports-screen', FeedbackBoard::reportsConfig());
});

it('configures the board screen as recorded', function () {
    $this->scenario->needsAgents();
    $this->actingAs($this->scenario->person('omar'), 'web');

    ContractScenario::assertRecorded('board-screen', FeedbackBoard::boardConfig());
});

it('lists the reports as recorded', function () {
    ContractScenario::assertRecorded('reports', reporterAsks('GET', 'reports.index')->assertOk());
});

it('gives a report as recorded', function (string $key, string $person = 'lena', string $guard = 'client') {
    $this->actingAs($this->scenario->person($person), $guard);

    ContractScenario::assertRecorded('report-'.$key, reporterAsks('GET', 'reports.show', ['feedbackReport' => $this->scenario->report($key)])->assertOk());
})->with([
    ['closed'],
    ['declined'],
    ['confirmed'],
    ['reopened'],
    ['conversation'],
    ['asking'],
    ['waiting'],
    ['suggestion', 'yara'],
    ['own', 'omar', 'web'],
]);

it('takes a report and its file as recorded', function () {
    $created = reporterAsks('POST', 'reports.store', body: ['type' => 'bug', 'title' => 'The search finds nothing', 'description' => 'Not even my own name.'])->assertCreated();

    ContractScenario::assertRecorded('report-created', $created);
    ContractScenario::assertRecorded('report-attachment', reporterAsks('POST', 'reports.attachments.store', ['report' => $created->json('data.id')], ['file' => onePixelImage('search.png')])->assertCreated());
});

it('takes a reply as recorded', function () {
    ContractScenario::assertRecorded('report-reply', reporterAsks('POST', 'reports.replies.store', ['feedbackReport' => 10], ['body' => 'I found it: under "Addresses".', 'file' => onePixelImage('addresses.png')])->assertCreated());
});

it('takes an answer as recorded', function (string $record, int $status, array $body) {
    ContractScenario::assertRecorded($record, reporterAsks('POST', 'reports.answer.store', ['feedbackReport' => 8], $body)->assertStatus($status));
})->with([
    ['report-answered-yes', 200, ['fixed' => true, 'asked_at' => '2026-06-13T15:00:00+00:00']],
    ['report-answered-no', 200, ['fixed' => false, 'asked_at' => '2026-06-13T15:00:00+00:00', 'note' => 'It works on my computer, not on my phone.']],
    ['report-refused-answer', 409, ['fixed' => true, 'asked_at' => '2026-06-12T18:00:00+00:00']],
]);

it('takes an image for a comment as recorded', function () {
    $comment = reporterAsks('POST', 'reports.replies.store', ['feedbackReport' => 10], ['body' => 'Here it is.'])->json('data.comment_id');

    ContractScenario::assertRecorded('comment-attachment', reporterAsks('POST', 'comments.attachments.store', ['feedbackComment' => $comment], ['file' => onePixelImage('menu.png'), 'key' => 'menu20260615'])->assertCreated());
});

it('refuses a late file as recorded', function (string $record, string $name, array $parameters) {
    ContractScenario::assertRecorded($record, reporterAsks('POST', $name, $parameters, ['file' => onePixelImage('late.png')])->assertConflict());
})->with([
    ['report-refused-attachment', 'reports.attachments.store', ['report' => 10]],
    ['comment-refused-attachment', 'comments.attachments.store', ['feedbackComment' => 13]],
]);

it('edits as recorded', function (string $record, int $status, string $name, array $parameters, array $body, string $person = 'lena', string $guard = 'client') {
    $this->actingAs($this->scenario->person($person), $guard);

    ContractScenario::assertRecorded($record, reporterAsks('POST', $name, $parameters, $body)->assertStatus($status));
})->with([
    ['report-edited', 200, 'reports.edit', ['feedbackReport' => 7], ['title' => 'التقويم الهجري في الفواتير', 'description' => 'نحتاج التاريخ **الهجري** بجانب الميلادي.', 'format' => 'markdown', 'edited_at' => '2026-06-11T06:45:00+00:00'], 'yara'],
    ['report-refused-edit', 409, 'reports.edit', ['feedbackReport' => 1], ['title' => 'The footer says 2025', 'description' => null, 'format' => 'plain', 'edited_at' => null]],
    ['comment-edited', 200, 'comments.edit', ['feedbackComment' => 13], ['body' => 'Still nothing. I looked in *spam* too.', 'format' => 'markdown', 'edited_at' => '2026-06-14T08:05:00+00:00']],
    ['comment-refused-edit', 409, 'comments.edit', ['feedbackComment' => 13], ['body' => 'It came!', 'format' => 'plain', 'edited_at' => null]],
]);

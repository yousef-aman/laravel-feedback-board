<?php

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{Notification, Route};
use YousefAman\FeedbackBoard\Models\FeedbackPreparedReply;
use YousefAman\FeedbackBoard\Tests\Support\ContractScenario;

function boardRoute(string $name, array $parameters = []): string
{
    return route('feedback-board.api.v1.'.$name, $parameters);
}

beforeEach(function () {
    Notification::fake();
    $this->scenario = ContractScenario::seed()->needsAgents();
    // Registered at boot when agents are on, which is too late here.
    Route::post('feedback-board/mcp', fn () => null)->name('feedback-board.mcp');
    Route::getRoutes()->refreshNameLookups();
    $this->actingAs($this->scenario->person('omar'));
});

it('reads as recorded', function (string $record, string $name, array $parameters = []) {
    ContractScenario::assertRecorded($record, $this->getJson(boardRoute($name, $parameters))->assertOk());
})->with([
    ['board', 'board.show'],
    ['agent-keys', 'agent-keys.index'],
]);

it('gives a report as recorded', function (string $key) {
    ContractScenario::assertRecorded('board-report-'.$key, $this->getJson(boardRoute('board.reports.show', ['feedbackReport' => $this->scenario->report($key)]))->assertOk());
})->with(['confirmed', 'reopened', 'conversation', 'suggestion', 'asking', 'anonymous', 'waiting']);

it('changes as recorded', function (string $record, int $status, string $name, array $parameters, array $body) {
    ContractScenario::assertRecorded($record, $this->postJson(boardRoute($name, $parameters), $body)->assertStatus($status));
})->with([
    ['board-moved', 200, 'board.moves.store', [], ['report' => 10, 'status' => 'in_review', 'shown' => 'new']],
    ['board-refused-move', 409, 'board.moves.store', [], ['report' => 4, 'status' => 'closed', 'shown' => 'resolved']],
    ['board-report-status', 200, 'board.reports.status', ['feedbackReport' => 10], ['status' => 'in_progress', 'shown' => 'new']],
    ['board-report-refused-status', 409, 'board.reports.status', ['feedbackReport' => 4], ['status' => 'closed', 'shown' => 'resolved']],
    ['board-report-priority', 200, 'board.reports.priority', ['feedbackReport' => 10], ['priority' => 'high']],
    ['board-report-assignee', 200, 'board.reports.assignee', ['feedbackReport' => 10], ['assignee' => 'me']],
    ['board-report-refused-reply', 409, 'board.reports.prepared.send', ['feedbackReport' => 7], ['fingerprint' => 'an older one']],
    ['agent-keys-issued', 201, 'agent-keys.store', [], ['name' => 'phone', 'level' => 'drafts']],
    ['agent-keys-revoked', 200, 'agent-keys.revoke', ['id' => 1], []],
]);

it('takes a comment with an image as recorded', function () {
    $image = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');

    ContractScenario::assertRecorded('board-report-comment', $this->post(boardRoute('board.reports.comments.store', ['feedbackReport' => 10]), [
        'body' => 'Open your profile, then Addresses.',
        'internal' => '0',
        'file' => UploadedFile::fake()->createWithContent('addresses.png', $image),
    ], ['Accept' => 'application/json'])->assertCreated());
});

it('acts on a prepared reply as recorded', function (string $record, string $action, array $body = []) {
    $seen = FeedbackPreparedReply::active()->where('feedback_item_id', 7)->sole()->fingerprint();

    ContractScenario::assertRecorded($record, $this->postJson(boardRoute('board.reports.prepared.'.$action, ['feedbackReport' => 7]), ['fingerprint' => $seen, ...$body])->assertOk());
})->with([
    ['board-report-sent', 'send'],
    ['board-report-approved', 'approve'],
    ['board-report-edited', 'edit', ['body' => 'شكرًا على الاقتراح. سنعود إليه لاحقًا.']],
    ['board-report-discarded', 'discard'],
]);

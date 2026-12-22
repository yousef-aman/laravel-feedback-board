<?php

use YousefAman\FeedbackBoard\Enums\{FeedbackStatus, ReporterAnswer};
use YousefAman\FeedbackBoard\Mcp\FeedbackBoardServer;
use YousefAman\FeedbackBoard\Mcp\Support\ReportPresenter;
use YousefAman\FeedbackBoard\Mcp\Tools\GetReport;
use YousefAman\FeedbackBoard\Models\{FeedbackComment, FeedbackItem};

function getReport(array $args)
{
    return FeedbackBoardServer::actingAs(test()->developer())->tool(GetReport::class, $args);
}

it('answers the preamble and the JSON', function () {
    $item = FeedbackItem::factory()->create(['title' => 'Crash ✓ /x']);
    FeedbackComment::factory()->create(['feedback_item_id' => $item->id]);

    $response = getReport(['id' => $item->id])->assertOk();
    $text = (fn () => $this->response->toArray()['result']['content'][0]['text'])->call($response);

    expect($text)->toStartWith(ReportPresenter::PREAMBLE."\n\n")
        ->and(json_decode(substr($text, strlen(ReportPresenter::PREAMBLE) + 2), true))
        ->toBe(json_decode(json_encode(ReportPresenter::present($item)), true))
        ->and($text)->toContain('Crash ✓ /x');
});

it('pages the thread and refuses a bad page or id', function () {
    $item = FeedbackItem::factory()->create();

    getReport(['id' => $item->id, 'thread_page' => 2])->assertOk();
    getReport(['id' => $item->id, 'thread_page' => 0])->assertHasErrors();
    getReport(['id' => 999999])->assertHasErrors(['Report 999999 was not found.']);
});

it('answers the generic tool error for a description that is not valid UTF-8', function () {
    \Illuminate\Support\Facades\Exceptions::fake();
    $item = FeedbackItem::factory()->create();
    \Illuminate\Support\Facades\DB::table('feedback_items')->where('id', $item->id)->update(['description' => "bad \xB1\x31 bytes"]);

    getReport(['id' => $item->id])
        ->assertHasErrors(['The tool failed; the error was reported to the app.'])
        ->assertDontSee(ReportPresenter::PREAMBLE);
});

it('shows the active prepared reply when outcomes are on', function () {
    $this->keyFor($dev = $this->developer());
    $item = openReport();
    $reply = prepare($item, 'Fixed.', null, FeedbackStatus::Resolved, str_repeat('c', 40));

    $text = (fn () => $this->response->toArray()['result']['content'][0]['text'])->call(getReport(['id' => $item->id])->assertOk());
    $data = json_decode(substr($text, strlen(ReportPresenter::PREAMBLE) + 2), true);

    expect($data['prepared_reply'])->toBe([
        'outcome' => 'resolved',
        'reply' => 'Fixed.',
        'state' => 'draft',
        'commit' => str_repeat('c', 40),
        'has_image' => false,
        'prepared_at' => $reply->created_at->toIso8601String(),
    ])->and($text)->not->toContain('reporter@x.com')->not->toContain('Reporter');
});

it('leaves prepared_reply out with no active reply or with the ceiling off', function () {
    $this->keyFor($this->developer());
    $item = openReport();

    expect(ReportPresenter::present($item))->not->toHaveKey('prepared_reply');

    prepare($item, 'Fixed.');
    expect(ReportPresenter::present($item->fresh()))->toHaveKey('prepared_reply');

    config()->set('feedback-board.mcp.outcomes', 'off');
    expect(ReportPresenter::present($item->fresh()))->not->toHaveKey('prepared_reply');
});

it('shows the reporter\'s answer with outcomes off, without their name or e-mail', function () {
    $this->keyFor($this->developer(), 'drafts', 'off');
    [$item, $reporter] = resolvedReport();
    $reporter->update(['name' => 'Nora Person', 'email' => 'nora@example.com']);
    $item->forceFill(['reporter_name' => 'Nora Person', 'reporter_email' => 'nora@example.com'])->save();
    reporterAnswers($item, ReporterAnswer::NotFixed, $reporter, 'Still broken');

    $text = (fn () => $this->response->toArray()['result']['content'][0]['text'])->call(getReport(['id' => $item->id])->assertOk());
    $data = json_decode(substr($text, strlen(ReportPresenter::PREAMBLE) + 2), true);

    expect($data['reporter_answer']['answer'])->toBe('not_fixed')
        ->and($data['reporter_answer']['comment_id'])->toBe($item->comments()->sole()->id)
        ->and($text)->not->toContain('Nora')->not->toContain('nora@example.com');
});

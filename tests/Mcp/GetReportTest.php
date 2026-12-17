<?php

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

<?php

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Sleep;
use YousefAman\FeedbackBoard\Enums\{FeedbackPriority, FeedbackStatus};
use YousefAman\FeedbackBoard\Mcp\FeedbackBoardServer;
use YousefAman\FeedbackBoard\Mcp\Tools\LinkPullRequest;
use YousefAman\FeedbackBoard\Models\FeedbackItem;

function linkPr($dev, array $args)
{
    return FeedbackBoardServer::actingAs($dev)->tool(LinkPullRequest::class, $args);
}

it('stores the link and a second call replaces it', function () {
    $dev = $this->developer();
    $item = FeedbackItem::factory()->create(['external_refs' => ['github' => ['issue_number' => 3]]]);

    linkPr($dev, ['id' => $item->id, 'url' => 'https://github.com/o/r/pull/1'])->assertOk()->assertSee("Pull request linked to report {$item->id}.");
    expect($item->fresh()->external_refs['pr_url'])->toBe('https://github.com/o/r/pull/1');

    linkPr($dev, ['id' => $item->id, 'url' => 'https://github.com/o/r/pull/2'])->assertOk();
    expect($item->fresh()->external_refs)->toBe(['github' => ['issue_number' => 3], 'pr_url' => 'https://github.com/o/r/pull/2']);
});

it('refuses an unsafe address', function () {
    $item = FeedbackItem::factory()->create();

    linkPr($this->developer(), ['id' => $item->id, 'url' => 'http://github.com/o/r/pull/1'])
        ->assertHasErrors(['The URL must be an https link to a pull request, at most 2048 characters.']);
    expect($item->fresh()->external_refs['pr_url'] ?? null)->toBeNull();
});

it('answers a busy error while the github lock is held', function () {
    Sleep::fake(syncWithCarbon: true);
    $item = FeedbackItem::factory()->create();
    $lock = Cache::store(config('feedback-board.destinations.lock_store'))->lock('feedback-board:github:'.$item->id, 10);
    expect($lock->get())->toBeTrue();

    try {
        linkPr($this->developer(), ['id' => $item->id, 'url' => 'https://github.com/o/r/pull/1'])
            ->assertHasErrors(["Report {$item->id} is busy; try again in a moment."]);
    } finally {
        $lock->release();
    }
});

it('leaves status, priority and assignee alone', function () {
    $item = FeedbackItem::factory()->create(['status' => FeedbackStatus::InProgress, 'priority' => FeedbackPriority::High]);

    linkPr($this->developer(), ['id' => $item->id, 'url' => 'https://github.com/o/r/pull/1'])->assertOk();

    $fresh = $item->fresh();
    expect($fresh->status)->toBe(FeedbackStatus::InProgress)
        ->and($fresh->priority)->toBe(FeedbackPriority::High)
        ->and($fresh->assignee_id)->toBe($item->assignee_id);
});

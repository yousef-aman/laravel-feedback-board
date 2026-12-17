<?php

use Illuminate\Support\Facades\Notification;
use YousefAman\FeedbackBoard\Enums\AuthorRole;
use YousefAman\FeedbackBoard\Mcp\FeedbackBoardServer;
use YousefAman\FeedbackBoard\Mcp\Tools\AddNote;
use YousefAman\FeedbackBoard\Models\FeedbackItem;

function addNote($dev, array $args)
{
    return FeedbackBoardServer::actingAs($dev)->tool(AddNote::class, $args);
}

it('writes an internal AI note authored by the key\'s owner', function () {
    $dev = $this->developer();
    $item = FeedbackItem::factory()->create();

    addNote($dev, ['id' => $item->id, 'body' => 'root cause: cache'])->assertOk();

    $note = $item->comments()->firstOrFail();
    expect($note->body)->toBe('root cause: cache')
        ->and($note->is_internal)->toBeTrue()
        ->and($note->author_role)->toBe(AuthorRole::Ai)
        ->and($note->author->is($dev))->toBeTrue();
    addNote($dev, ['id' => $item->id, 'body' => 'again'])->assertSee("Note {$item->comments()->latest('id')->value('id')} added to report {$item->id}.");
});

it('notifies no reporter', function () {
    Notification::fake();
    $dev = $this->developer();
    $item = FeedbackItem::factory()->create();

    addNote($dev, ['id' => $item->id, 'body' => 'private'])->assertOk();

    Notification::assertNothingSent();
});

it('refuses an empty body and one over the limit', function () {
    $dev = $this->developer();
    $item = FeedbackItem::factory()->create();
    config()->set('feedback-board.runner.max_analysis_chars', 20);

    addNote($dev, ['id' => $item->id, 'body' => ''])->assertHasErrors();
    addNote($dev, ['id' => $item->id, 'body' => str_repeat('a', 21)])->assertHasErrors();
    addNote($dev, ['id' => $item->id, 'body' => str_repeat('a', 20)])->assertOk();

    expect($item->comments()->count())->toBe(1);
});

it('answers a tool error for an unknown report', function () {
    addNote($this->developer(), ['id' => 999, 'body' => 'x'])->assertHasErrors(['Report 999 was not found.']);
});

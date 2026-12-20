<?php

use Illuminate\Support\Facades\Notification;
use YousefAman\FeedbackBoard\Enums\{ActivityAction, FeedbackPriority};
use YousefAman\FeedbackBoard\Mcp\FeedbackBoardServer;
use YousefAman\FeedbackBoard\Mcp\Tools\SetReportPriority;

function setPriorityCall($dev, array $args)
{
    return FeedbackBoardServer::actingAs($dev)->tool(SetReportPriority::class, $args);
}

it('sets each priority and logs one activity with the key owner as actor', function (string $value) {
    Notification::fake();
    $this->keyFor($dev = $this->developer());
    $item = openReport();

    setPriorityCall($dev, ['id' => $item->id, 'priority' => $value])->assertOk()->assertSee("Report {$item->id} priority set to {$value}.");

    $activities = $item->activities()->where('action', ActivityAction::PriorityChanged)->get();
    expect($item->fresh()->priority)->toBe(FeedbackPriority::from($value))
        ->and($activities)->toHaveCount(1)
        ->and($activities->first()->actor_id)->toBe($dev->getKey())
        ->and($activities->first()->properties['to'])->toBe($value);
    Notification::assertNothingSent();
})->with(['low', 'medium', 'high', 'urgent']);

it('clears the priority with null', function () {
    $this->keyFor($dev = $this->developer());
    $item = openReport();
    $item->update(['priority' => FeedbackPriority::High]);

    setPriorityCall($dev, ['id' => $item->id, 'priority' => null])->assertOk()->assertSee("Report {$item->id} priority cleared.");

    expect($item->fresh()->priority)->toBeNull();
});

it('writes one activity when the same value is set twice', function () {
    $this->keyFor($dev = $this->developer());
    $item = openReport();

    setPriorityCall($dev, ['id' => $item->id, 'priority' => 'high'])->assertOk();
    setPriorityCall($dev, ['id' => $item->id, 'priority' => 'high'])->assertOk();

    expect($item->activities()->where('action', ActivityAction::PriorityChanged)->count())->toBe(1);
});

it('refuses an unknown value and a call without priority', function () {
    $this->keyFor($dev = $this->developer());
    $item = openReport();
    $item->update(['priority' => FeedbackPriority::High]);

    setPriorityCall($dev, ['id' => $item->id, 'priority' => 'critical'])->assertHasErrors();
    setPriorityCall($dev, ['id' => $item->id])->assertHasErrors();

    expect($item->fresh()->priority)->toBe(FeedbackPriority::High);
});

it('is not offered to a notes key or under an off ceiling', function (string $level, string $ceiling) {
    $this->keyFor($dev = $this->developer(), $level, $ceiling);
    FeedbackBoardServer::actingAs($dev)->tools()->assertNotRegistered(SetReportPriority::class);
})->with([['notes', 'drafts'], ['drafts', 'off']]);

it('is offered to a drafts key', function () {
    $this->keyFor($dev = $this->developer(), 'drafts');
    FeedbackBoardServer::actingAs($dev)->tools()->assertRegistered(SetReportPriority::class);
});

it('describes priority in its schema as the four values or null, and requires both arguments', function () {
    $schema = (new SetReportPriority)->toArray()['inputSchema'];

    expect($schema['properties']['priority']['enum'])->toBe(['low', 'medium', 'high', 'urgent', null])
        ->and($schema['properties']['priority']['type'])->toContain('null')
        ->and($schema['required'])->toContain('id', 'priority');
});

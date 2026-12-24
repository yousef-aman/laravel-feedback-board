<?php

use Illuminate\Support\Facades\Storage;
use YousefAman\FeedbackBoard\Enums\{ActivityAction, AgentLevel, FeedbackStatus, FeedbackType, PreparedReplyState};
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Models\{FeedbackActivity, FeedbackAgentKey, FeedbackAttachment, FeedbackItem, FeedbackPreparedReply};
use YousefAman\FeedbackBoard\Tests\Support\ContractScenario;

it('has every status, type, activity and agent level', function () {
    ContractScenario::seed();

    $values = fn (array $cases) => collect($cases)->pluck('value')->sort()->values()->all();
    $stored = fn (string $model, string $column) => $model::query()->toBase()->distinct()->pluck($column)->sort()->values()->all();

    expect($stored(FeedbackItem::class, 'status'))->toBe($values(FeedbackStatus::cases()))
        ->and($stored(FeedbackItem::class, 'type'))->toBe($values(FeedbackType::cases()))
        ->and($stored(FeedbackActivity::class, 'action'))->toBe($values(ActivityAction::cases()))
        ->and($stored(FeedbackAgentKey::class, 'level'))->toBe($values(AgentLevel::cases()))
        ->and($stored(FeedbackPreparedReply::class, 'state'))->toBe($values([PreparedReplyState::Draft, PreparedReplyState::Approved, PreparedReplyState::Sent]));
});

it('freezes the clock and signs the same people in on two guards', function () {
    $scenario = ContractScenario::seed();

    expect(now()->toIso8601String())->toBe('2026-06-15T12:00:00+00:00')
        ->and($scenario->person('lena')->getKey())->toBe($scenario->person('omar')->getKey())
        ->and($scenario->report('asking')->asksReporter($scenario->person('lena')))->toBeTrue()
        ->and($scenario->report('own')->isReportedBy($scenario->person('lena')))->toBeFalse();

    $this->actingAs($scenario->person('lena'), 'client');
    expect(FeedbackBoard::isDeveloper($scenario->person('lena')))->toBeFalse()
        ->and(FeedbackBoard::isDeveloper($scenario->person('omar')))->toBeTrue();
});

it('has a file behind every attachment', function () {
    ContractScenario::seed();

    FeedbackAttachment::all()->each(fn (FeedbackAttachment $file) => Storage::disk($file->disk)->assertExists($file->path));
    Storage::disk('local')->assertExists(FeedbackPreparedReply::whereNotNull('image_path')->sole()->image_path);
});

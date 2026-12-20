<?php

use Illuminate\Database\Eloquent\Model;
use YousefAman\FeedbackBoard\Actions\{ApproveOutcomeReply, PrepareOutcomeReply};
use YousefAman\FeedbackBoard\Enums\{AgentLevel, FeedbackStatus};
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Models\{FeedbackAgentKey, FeedbackItem, FeedbackPreparedReply};
use YousefAman\FeedbackBoard\Tests\TestUser;

function onCeiling(string $value): void
{
    config()->set('feedback-board.mcp.enabled', true);
    config()->set('feedback-board.mcp.outcomes', $value);
    FeedbackBoard::resolveDevelopersUsing(fn ($user) => $user->email !== 'reporter@x.com');
}

function outcomeDeveloper(string $email = 'dev@x.com'): TestUser
{
    return TestUser::create(['name' => 'Dev', 'email' => $email]);
}

function openReport(FeedbackStatus $status = FeedbackStatus::New): FeedbackItem
{
    return reportWith($status);
}

function reportWith(FeedbackStatus $status): FeedbackItem
{
    $reporter = TestUser::create(['name' => 'Reporter', 'email' => 'reporter@x.com']);

    return FeedbackItem::factory()->create([
        'status' => $status,
        'reporter_type' => $reporter->getMorphClass(),
        'reporter_id' => $reporter->getKey(),
    ]);
}

function draftsKey(?Model $owner = null, string $name = 'laptop', string $level = 'drafts'): FeedbackAgentKey
{
    return FeedbackAgentKey::issue($owner ?? outcomeDeveloper(), $name, AgentLevel::from($level))['key'];
}

function prepare(FeedbackItem $item, string $body, ?FeedbackAgentKey $key = null, FeedbackStatus $outcome = FeedbackStatus::Resolved, ?string $commit = null, bool $replaceApproved = false): FeedbackPreparedReply
{
    return app(PrepareOutcomeReply::class)->handle($item, $outcome, $body, $key ?? draftsKey(), $commit, $replaceApproved);
}

function approve(FeedbackPreparedReply $reply, ?Model $by = null, string $via = 'board'): FeedbackPreparedReply
{
    return app(ApproveOutcomeReply::class)->handle($reply, $by ?? outcomeDeveloper('approver@x.com'), $via);
}

<?php

use Illuminate\Support\Facades\Schema;
use YousefAman\FeedbackBoard\Enums\AgentLevel;
use YousefAman\FeedbackBoard\Mcp\AgentAccess;
use YousefAman\FeedbackBoard\Models\FeedbackAgentKey;

it('reads the ceiling from config and treats anything else as off', function (string $value, ?string $expected) {
    config()->set('feedback-board.mcp.outcomes', $value);
    expect(AgentAccess::ceiling()?->value)->toBe($expected);
})->with([['off', null], ['drafts', 'drafts'], ['send', 'send'], ['SEND', null], ['', null], ['yes', null]]);

it('has no ceiling when the server is disabled', function () {
    config()->set('feedback-board.mcp.outcomes', 'drafts');
    config()->set('feedback-board.mcp.enabled', false);

    expect(AgentAccess::ceiling())->toBeNull()->and(AgentAccess::outcomesOn())->toBeFalse();
});

it('gives the lower of the key level and the ceiling', function (string $ceiling, string $key, string $expected) {
    $this->keyFor($this->developer(), $key, $ceiling);
    expect(AgentAccess::level()->value)->toBe($expected);
})->with([['off', 'send', 'notes'], ['send', 'send', 'send'], ['send', 'drafts', 'drafts'], ['drafts', 'notes', 'notes'], ['drafts', 'drafts', 'drafts'], ['drafts', 'send', 'drafts']]);

it('is notes without a key', fn () => expect(AgentAccess::level()->value)->toBe('notes'));

it('ranks levels', function () {
    expect(AgentLevel::Send->atLeast(AgentLevel::Drafts))->toBeTrue()
        ->and(AgentLevel::Notes->atLeast(AgentLevel::Drafts))->toBeFalse()
        ->and(AgentLevel::lower(AgentLevel::Send, AgentLevel::Notes))->toBe(AgentLevel::Notes);
});

it('works on a keys table that was never migrated while the ceiling is off', function () {
    Schema::table('feedback_agent_keys', fn ($t) => $t->dropColumn('level'));
    ['key' => $key] = FeedbackAgentKey::issue($this->developer(), 'laptop');
    expect($key->fresh()->agentLevel())->toBe(AgentLevel::Notes);
});

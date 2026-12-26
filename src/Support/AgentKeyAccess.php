<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use YousefAman\FeedbackBoard\Enums\AgentLevel;
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Mcp\AgentAccess;

/** Who may own an agent key, and what a new key may be allowed to do. */
final class AgentKeyAccess
{
    // A developer on no agent guard could never authenticate with a key.
    public static function allows(?Authenticatable $user): bool
    {
        return $user !== null
            && AgentAccess::available()
            && FeedbackBoard::isDeveloper($user)
            && FeedbackBoard::agentGuardFor($user) !== null;
    }

    /** @return list<AgentLevel> */
    public static function levels(): array
    {
        $ceiling = AgentAccess::ceiling();

        return array_values(array_filter(
            AgentLevel::cases(),
            fn (AgentLevel $level) => $ceiling === null ? $level === AgentLevel::Notes : $ceiling->atLeast($level),
        ));
    }
}

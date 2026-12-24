<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use YousefAman\FeedbackBoard\Enums\AgentLevel;
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Mcp\AgentAccess;
use YousefAman\FeedbackBoard\Models\{FeedbackAgentKey, FeedbackPreparedReply};

/** The agent keys of the signed-in developer. */
final class OwnAgentKeys
{
    /** The signed-in developer; 404 where agents cannot connect, 403 for who may not own a key. */
    public static function owner(): Model
    {
        abort_unless(AgentAccess::available(), 404);
        $user = FeedbackBoard::user();
        abort_unless($user instanceof Model && AgentKeyAccess::allows($user), 403);

        return $user;
    }

    /** @return array<string, mixed> */
    public static function rules(): array
    {
        return [
            'name' => ['required', 'string', Utf8::RULE, 'max:60'],
            'level' => ['required', Rule::in(array_map(fn (AgentLevel $level) => $level->value, AgentKeyAccess::levels()))],
        ];
    }

    /** Somebody else's key is left alone. */
    public static function revoke(Model $owner, int $id): void
    {
        if (FeedbackAgentKey::ownedBy($owner)->whereKey($id)->delete() > 0 && Schema::hasTable('feedback_prepared_replies')) {
            FeedbackPreparedReply::returnKeyApprovalsToDraft($id);
        }
    }

    /** @return array{command: string, json: string} what connects an agent with a new key */
    public static function connection(#[\SensitiveParameter] string $plain): array
    {
        $url = AgentAccess::url();

        return [
            'command' => AgentAccess::claudeCommand($url, $plain),
            'json' => json_encode(
                ['mcpServers' => [AgentAccess::connectionName() => ['type' => 'http', 'url' => $url, 'headers' => ['Authorization' => 'Bearer '.$plain]]]],
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            ),
        ];
    }
}

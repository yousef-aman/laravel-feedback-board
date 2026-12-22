<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Mcp\Tools;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\{Description, Name};
use Laravel\Mcp\Server\Tools\Annotations\{IsDestructive, IsOpenWorld};
use YousefAman\FeedbackBoard\Actions\SendOutcomeReply;
use YousefAman\FeedbackBoard\Enums\{AgentLevel, PreparedReplyState};
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Mcp\{AgentAccess, ToolError, TrustedClient};
use YousefAman\FeedbackBoard\Support\OutcomeReplyProblem;

#[Name('release_reply')]
#[Description('Send the approved reply that is waiting on a report, once its fix is live. Call it only when the developer says the fix is live.')]
#[IsDestructive]
#[IsOpenWorld(false)]
final class ReleaseReply extends AgentTool
{
    public function __construct()
    {
        $this->setMeta('anthropic/requiresUserInteraction', true);
    }

    public function shouldRegister(): bool
    {
        return AgentAccess::level()->atLeast(AgentLevel::Drafts);
    }

    public function schema(JsonSchema $schema): array
    {
        return ['id' => $schema->integer()->min(1)->required()->description('The report id.')];
    }

    protected function run(Request $request): Response|ResponseFactory
    {
        $item = $this->findReport($request);
        $url = FeedbackBoard::reportUrl($item, 'developer');

        if (AgentAccess::level() !== AgentLevel::Send || ! app(TrustedClient::class)->trusted($request)) {
            throw new ToolError("This key or client cannot send replies. Tell the developer to press \"Fix is live\" on the card: {$url}");
        }

        $reply = $item->preparedReply()->first();

        if ($reply === null) {
            throw new ToolError("Report {$item->id} has no approved reply waiting.");
        }

        if ($reply->state === PreparedReplyState::Draft) {
            throw new ToolError("Report {$item->id} has a draft that nobody approved yet. Tell the developer to review and send it from the board: {$url}");
        }

        try {
            app(SendOutcomeReply::class)->handle($reply, 'terminal');
        } catch (LockTimeoutException) {
            throw new ToolError("Report {$item->id} is busy; try again in a moment.");
        } catch (OutcomeReplyProblem $e) {
            throw new ToolError(match ($e->reason) {
                'approver_gone' => "The person who approved the reply on report {$item->id} can no longer manage the board, so it went back to a draft. Tell the developer to review and send it from the board: {$url}",
                'not_open' => "Report {$item->id} is already ".($item->fresh()?->status ?? $item->status)->value.'.',
                default => $e->getMessage(),
            });
        }

        return Response::text("Reply sent to the reporter; report {$item->id} is {$item->fresh()->status->value}.");
    }
}

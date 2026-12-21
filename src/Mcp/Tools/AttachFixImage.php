<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\{Description, Name};
use Laravel\Mcp\Server\Tools\Annotations\{IsDestructive, IsIdempotent};
use YousefAman\FeedbackBoard\Enums\AgentLevel;
use YousefAman\FeedbackBoard\Mcp\{AgentAccess, ToolError};
use YousefAman\FeedbackBoard\Models\FeedbackPreparedReply;
use YousefAman\FeedbackBoard\Services\{AttachmentStorage, PendingFixImage};
use YousefAman\FeedbackBoard\Support\OutcomeReplyProblem;

#[Name('attach_fix_image')]
#[Description("Get a one-time upload command for an after screenshot on a report's prepared reply. Run the command, then tell the developer. The reply goes back to draft.")]
#[IsDestructive(false)]
#[IsIdempotent(false)]
final class AttachFixImage extends AgentTool
{
    public function shouldRegister(): bool
    {
        return AgentAccess::level()->atLeast(AgentLevel::Drafts);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->min(1)->required()->description('The report id.'),
        ];
    }

    protected function run(Request $request): Response|ResponseFactory
    {
        $item = $this->findReport($request);

        if (app(AttachmentStorage::class)->imageMimes() === []) {
            throw new ToolError('This app does not accept images.');
        }

        $reply = FeedbackPreparedReply::active()->where('feedback_item_id', $item->id)->first()
            ?? throw new ToolError("Report {$item->id} has no prepared reply. Call finish_report first with live: false.");

        try {
            $token = PendingFixImage::issueToken($reply);
        } catch (OutcomeReplyProblem) {
            throw new ToolError("Report {$item->id} has no prepared reply. Call finish_report first with live: false.");
        }

        $url = AgentAccess::secure(route('feedback-board.mcp.fix-image', $reply)).'?token='.$token;

        return Response::text("The developer sees the image on the board before anything is sent. The link works once and expires in ".PendingFixImage::TOKEN_MINUTES." minutes.\n\ncurl -sS -F image=@FILE \"{$url}\"");
    }
}

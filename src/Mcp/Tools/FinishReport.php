<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Mcp\Tools;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\{Description, Name};
use Laravel\Mcp\Server\Tools\Annotations\{IsDestructive, IsOpenWorld};
use YousefAman\FeedbackBoard\Actions\{ApproveOutcomeReply, PrepareOutcomeReply, SendOutcomeReply};
use YousefAman\FeedbackBoard\Enums\{AgentLevel, FeedbackStatus};
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Mcp\{AgentAccess, ToolError, TrustedClient};
use YousefAman\FeedbackBoard\Support\{ExternalRefs, OutcomeReplyProblem, PullRequestUrl, ReplyText};

#[Name('finish_report')]
#[Description('Prepare the reply that ends a report; a person approves it before the reporter sees it. The reply must be plain text with no links or addresses outside the app. File or package names written with a dot (config.json, Node.js) count as addresses and are refused, so write them another way.')]
#[IsDestructive]
#[IsOpenWorld(false)]
final class FinishReport extends AgentTool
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
        return [
            'id' => $schema->integer()->min(1)->required()->description('The report id.'),
            'reply' => $schema->string()->required()->description('The reply the reporter will read, in plain text.'),
            'outcome' => $schema->string()->enum(['resolved', 'declined', 'closed'])->default('resolved')->description('How the report ends. Use declined and closed only when the developer asked for them.'),
            'live' => $schema->boolean()->default(false)->description('True when the change is already live for users; ignored for declined and closed.'),
            'pr_url' => $schema->string()->description('The https address of the pull request.'),
            'commit' => $schema->string()->description('The commit, 40 or 64 lowercase hex characters.'),
            'replace' => $schema->boolean()->default(false)->description('True to replace a reply that is already approved.'),
        ];
    }

    protected function run(Request $request): Response|ResponseFactory
    {
        $item = $this->findReport($request);

        $data = $request->validate([
            'reply' => ['present', 'nullable', 'string'],
            'outcome' => ['sometimes', 'string', Rule::in(['resolved', 'declined', 'closed'])],
            'live' => ['sometimes', 'boolean'],
            'pr_url' => ['sometimes', 'nullable', 'string'],
            'commit' => ['sometimes', 'nullable', 'string', 'regex:/^(?:[0-9a-f]{40}|[0-9a-f]{64})$/'],
            'replace' => ['sometimes', 'boolean'],
        ], ['commit.regex' => 'The commit must be 40 or 64 lowercase hex characters.']);

        $reply = ReplyText::clean((string) $data['reply']);

        if ($problem = ReplyText::problem($reply)) {
            throw new ToolError($problem);
        }

        $prUrl = null;

        if (($data['pr_url'] ?? null) !== null) {
            $prUrl = PullRequestUrl::safe($data['pr_url'])
                ?? throw new ToolError('The URL must be an https link to a pull request, at most '.PullRequestUrl::MAX.' characters.');
        }

        $key = AgentAccess::key() ?? throw new ToolError('This request has no agent key.');
        $outcome = FeedbackStatus::from($data['outcome'] ?? 'resolved');
        $sentNow = false;
        $approved = false;

        try {
            if ($prUrl !== null) {
                ExternalRefs::put($item->id, 'pr_url', $prUrl);
            }

            $prepared = app(PrepareOutcomeReply::class)->handle($item, $outcome, $reply, $key, $data['commit'] ?? null, (bool) ($data['replace'] ?? false));

            if (AgentAccess::level() === AgentLevel::Send && app(TrustedClient::class)->trusted($request)) {
                try {
                    $owner = $key->owner;
                    $seen = $prepared->fingerprint();

                    if ($outcome !== FeedbackStatus::Resolved || (bool) ($data['live'] ?? false)) {
                        app(SendOutcomeReply::class)->handle($prepared, 'terminal', $owner, $seen);
                        $sentNow = true;
                    } else {
                        app(ApproveOutcomeReply::class)->handle($prepared, $owner, 'terminal', $seen);
                        $approved = true;
                    }
                } catch (OutcomeReplyProblem $e) {
                    // The draft stays the result when the approver is gone, it changed since the prompt, or it has an image.
                    if (! in_array($e->reason, ['approver_gone', 'changed', 'has_image'], true)) {
                        throw $e;
                    }
                }
            }
        } catch (LockTimeoutException) {
            throw new ToolError("Report {$item->id} is busy; try again in a moment.");
        } catch (OutcomeReplyProblem $e) {
            throw new ToolError(match ($e->reason) {
                'not_open' => "Report {$item->id} is already ".($item->fresh()?->status ?? $item->status)->value.'.',
                'approved_exists' => "Report {$item->id} already has an approved reply waiting. Call release_reply when the fix is live, or pass replace: true to prepare another.",
                default => $e->getMessage(),
            });
        }

        if ($sentNow) {
            return Response::text("Reply sent to the reporter; report {$item->id} is {$item->fresh()->status->value}.");
        }

        if ($approved) {
            return Response::text("Reply approved and waiting on report {$item->id}. It is sent when the fix is live: the developer presses \"Fix is live\" on the card, the release command runs after a deploy, or you call release_reply.");
        }

        $url = FeedbackBoard::reportUrl($item, 'developer');

        return Response::text("Saved as a draft on report {$item->id}: this key or this client cannot send. Tell the developer to review and send it from the board: {$url}");
    }
}

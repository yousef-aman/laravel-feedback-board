<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Mcp\Tools;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\{Description, Name};
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use YousefAman\FeedbackBoard\Mcp\ToolError;
use YousefAman\FeedbackBoard\Support\{ExternalRefs, PullRequestUrl};

#[Name('link_pull_request')]
#[Description('Link a pull request to a report; a second call replaces the link.')]
#[IsIdempotent]
final class LinkPullRequest extends AgentTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->min(1)->required()->description('The report id.'),
            'url' => $schema->string()->required()->description('The https address of the pull request.'),
        ];
    }

    protected function run(Request $request): Response|ResponseFactory
    {
        $item = $this->findReport($request);
        $url = PullRequestUrl::safe($request->get('url'))
            ?? throw new ToolError('The URL must be an https link to a pull request, at most '.PullRequestUrl::MAX.' characters.');

        try {
            ExternalRefs::put($item->id, 'pr_url', $url);
        } catch (LockTimeoutException) {
            throw new ToolError("Report {$item->id} is busy; try again in a moment.");
        }

        return Response::text("Pull request linked to report {$item->id}.");
    }
}

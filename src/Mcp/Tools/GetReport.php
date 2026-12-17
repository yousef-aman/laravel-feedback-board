<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\{Description, Name};
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use YousefAman\FeedbackBoard\Mcp\Support\ReportPresenter;

#[Name('get_report')]
#[Description('Read one report in full: its text, the code context, and its thread (images: get_report_images).')]
#[IsReadOnly]
final class GetReport extends AgentTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->min(1)->required()->description('The report id.'),
            'thread_page' => $schema->integer()->min(1)->default(1)->description('Thread page, newest first; 1 is the newest comments.'),
        ];
    }

    protected function run(Request $request): Response|ResponseFactory
    {
        $item = $this->findReport($request);
        $page = (int) ($request->validate(['thread_page' => ['sometimes', 'integer', 'min:1']])['thread_page'] ?? 1);

        $json = json_encode(
            ReportPresenter::present($item, $page),
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR,
        );

        return Response::text(ReportPresenter::PREAMBLE."\n\n".$json);
    }
}

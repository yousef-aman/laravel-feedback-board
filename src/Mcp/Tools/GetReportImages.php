<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\{Description, Name};
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use YousefAman\FeedbackBoard\Mcp\Support\ReportImages;

#[Name('get_report_images')]
#[Description('Get a report\'s screenshots as images, a few per page.')]
#[IsReadOnly]
final class GetReportImages extends AgentTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'id' => $schema->integer()->min(1)->required()->description('The report id.'),
            'page' => $schema->integer()->min(1)->default(1)->description('Page of images, starting at 1.'),
        ];
    }

    protected function run(Request $request): Response|ResponseFactory
    {
        $item = $this->findReport($request);
        $page = (int) ($request->validate(['page' => ['sometimes', 'integer', 'min:1']])['page'] ?? 1);

        $result = ReportImages::page(
            $item,
            $page,
            max(1, (int) config('feedback-board.mcp.max_images', 4)),
            (int) config('feedback-board.mcp.max_image_kb', 3072),
        );

        $summary = json_encode([
            'notice' => ReportImages::NOTICE,
            'page' => $result['page'],
            'has_more' => $result['has_more'],
            'images' => array_map(fn (array $image) => [
                'attachment_id' => $image['attachment_id'],
                'name' => $image['name'],
                'comment_id' => $image['comment_id'],
            ], $result['images']),
            'skipped' => $result['skipped'],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return Response::make([
            Response::text($summary),
            ...array_map(fn (array $image) => Response::image($image['bytes'], $image['mime']), $result['images']),
        ]);
    }
}

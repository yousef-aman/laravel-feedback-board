<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\{Description, Name};
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use YousefAman\FeedbackBoard\Enums\{FeedbackPriority, FeedbackStatus, FeedbackType};
use YousefAman\FeedbackBoard\Mcp\AgentAccess;
use YousefAman\FeedbackBoard\Mcp\Support\ReportPresenter;
use YousefAman\FeedbackBoard\Models\FeedbackItem;

#[Name('list_reports')]
#[Description("List the app's reports, newest first; open reports unless a status is given.")]
#[IsReadOnly]
final class ListReports extends AgentTool
{
    public function schema(JsonSchema $schema): array
    {
        return [
            'status' => $schema->array()
                ->items($schema->string()->enum(array_column(FeedbackStatus::cases(), 'value')))
                ->description('Statuses to include; the open ones (new, in_review, in_progress) when omitted.'),
            'type' => $schema->string()->enum(array_column(FeedbackType::cases(), 'value'))->description('Only this type.'),
            'priority' => $schema->string()->enum(array_column(FeedbackPriority::cases(), 'value'))->description('Only this priority.'),
            'limit' => $schema->integer()->min(1)->max(50)->default(20)->description('Reports per page.'),
            'page' => $schema->integer()->min(1)->default(1)->description('Page number.'),
        ];
    }

    protected function run(Request $request): Response|ResponseFactory
    {
        $data = $request->validate([
            'status' => ['sometimes', 'array'],
            'status.*' => ['string', Rule::enum(FeedbackStatus::class)],
            'type' => ['sometimes', 'string', Rule::enum(FeedbackType::class)],
            'priority' => ['sometimes', 'string', Rule::enum(FeedbackPriority::class)],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $limit = (int) ($data['limit'] ?? 20);
        $page = (int) ($data['page'] ?? 1);
        $statuses = ($data['status'] ?? []) ?: array_column(FeedbackStatus::openCases(), 'value');

        $outcomes = AgentAccess::outcomesOn();

        $items = FeedbackItem::query()
            ->withCount(['comments', 'attachments'])
            ->when($outcomes, fn ($query) => $query->with('preparedReply'))
            ->whereIn('status', $statuses)
            ->when($data['type'] ?? null, fn ($query, $type) => $query->where('type', $type))
            ->when($data['priority'] ?? null, fn ($query, $priority) => $query->where('priority', $priority))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->offset(($page - 1) * $limit)
            ->limit($limit + 1)
            ->get();

        $hasMore = $items->count() > $limit;
        $items = $items->take($limit);

        $lines = $items->map(function (FeedbackItem $item) {
            $priority = $item->priority?->value ?? 'none';
            // On a line of its own, a part of a title would look like another report.
            $title = preg_replace('/\R+/u', ' ', $item->title) ?? $item->title;

            return "#{$item->id} · {$item->status->value} · {$priority} · {$item->type->value} · {$title}";
        });

        $text = $lines->isEmpty() ? 'No reports.' : ReportPresenter::LIST_PREAMBLE."\n\n".$lines->implode("\n");

        if ($hasMore) {
            $text .= "\nMore on page ".($page + 1).'.';
        }

        return Response::make(Response::text($text))->withStructuredContent([
            'reports' => $items->map(fn (FeedbackItem $item) => [
                'id' => $item->id,
                'title' => $item->title,
                'type' => $item->type->value,
                'status' => $item->status->value,
                'priority' => $item->priority?->value,
                'created_at' => $item->created_at?->toIso8601String(),
                'comments' => $item->comments_count,
                'attachments' => $item->attachments_count,
                'has_context' => $item->context() !== null,
                'reporter_answer' => $item->reporterAnswer()?->value,
            ] + ($outcomes ? ['prepared_reply' => $item->preparedReply?->state->value] : []))->all(),
            'page' => $page,
            'has_more' => $hasMore,
            'user_written' => ['reports[].title'],
        ]);
    }
}

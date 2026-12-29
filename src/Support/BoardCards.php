<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Support;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\{Builder, Collection, Model};
use YousefAman\FeedbackBoard\Enums\{FeedbackStatus, ReporterAnswer};
use YousefAman\FeedbackBoard\Mcp\AgentAccess;
use YousefAman\FeedbackBoard\Models\{FeedbackAttachment, FeedbackItem};

/** Every report in the order of the board, with what its card shows a developer. */
final class BoardCards
{
    /** @param  Collection<int, FeedbackItem>  $items */
    private function __construct(
        public readonly Collection $items,
        private readonly Model $developer,
        private readonly ?CarbonInterface $baseline,
    ) {}

    /** The developer's first load writes their baseline. */
    public static function for(Model $developer): self
    {
        // One query for every card, with its counts; the people, the labels and the cover are eager-loaded.
        // Nothing runs per card.
        $baseline = DeveloperReads::begin($developer);
        $items = FeedbackItem::query()
            ->with(['coverAttachment', 'assignee'])
            ->withCount([
                'comments as replies_count' => fn (Builder $comments) => $comments->where('is_internal', false),
                'comments as internal_count' => fn (Builder $comments) => $comments->where('is_internal', true),
                'attachments',
            ])
            // Only of an open report: about a finished one the dialog shows no prepared reply either.
            ->when(AgentAccess::outcomesOn(), fn (Builder $query) => $query->withExists(['preparedReplies as has_prepared_reply' => fn (Builder $replies) => $replies->active()
                ->whereIn($query->qualifyColumn('status'), array_column(FeedbackStatus::openCases(), 'value'))]))
            ->when(FeedbackItem::storesPlans(), fn (Builder $query) => $query->with(['labels', 'members.member'])->withCount([
                'tasks', 'tasks as done_tasks_count' => fn (Builder $tasks) => $tasks->where('done', true),
            ]))
            ->latest()
            ->orderByDesc('id');

        // Without a baseline the reads table may be missing, so the markers are left out.
        $baseline !== null && DeveloperReads::apply($items, $developer, $baseline);

        return new self(BoardPlace::sort($items->get()), $developer, $baseline);
    }

    /** @return array{cover: ?FeedbackAttachment, reporter: ?string, assignee: ?string, news: ?array{new: bool, unread: int}, answer: ?ReporterAnswer} */
    public function card(FeedbackItem $item): array
    {
        $cover = $item->coverAttachment;

        return [
            // The relation filters by MIME type; isImage() also checks the extension.
            'cover' => $cover?->isImage() ? $cover : null,
            'reporter' => $item->reporterLabel(),
            'assignee' => $item->assignee_id !== null ? Person::name($item->assignee, $item->assignee_id) : null,
            'news' => $this->baseline !== null ? DeveloperReads::marker($item, $this->developer, $this->baseline) : null,
            'answer' => $item->reporterAnswer(),
        ];
    }
}

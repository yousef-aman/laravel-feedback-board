<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Api;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Gate;
use YousefAman\FeedbackBoard\Enums\{ActivityAction, AuthorRole, FeedbackStatus, ReporterAnswer};
use YousefAman\FeedbackBoard\Models\{FeedbackAttachment, FeedbackComment, FeedbackItem};

/** What a reporter sees of their reports: every field is named here, never taken from the model as a whole. */
final class ReporterDocuments
{
    /** @return Collection<int, FeedbackItem> with `unread_count` and `replies_count`, latest activity first */
    public static function reports(mixed $reporter): Collection
    {
        return FeedbackItem::query()
            ->ownedBy($reporter)
            ->withUnreadCount()
            ->withCount(['comments as replies_count' => fn (Builder $comments) => $comments->where('is_internal', false)])
            ->latestForReporter()
            ->get();
    }

    /** Marks the report read, and gives the mark before: replies after it are new. */
    public static function read(FeedbackItem $item, mixed $reader): ?string
    {
        $before = $item->readMarker()?->toIso8601String();
        $item->markReadBy($reader);

        return $before;
    }

    /** @return Collection<int, FeedbackAttachment> the report's own files */
    public static function files(FeedbackItem $item): Collection
    {
        return $item->attachments()->whereNull('feedback_comment_id')->orderBy('id')->get();
    }

    /** @return Collection<int, FeedbackComment> never an internal note, whoever is looking (developers included) */
    public static function comments(FeedbackItem $item): Collection
    {
        return $item->comments()
            ->where('is_internal', false)
            ->with(['attachments' => fn (HasMany $files) => $files->orderBy('id')])
            ->oldest()->orderBy('id')
            ->get();
    }

    /** Null for a text that was never edited, and when the app has not run the migration. */
    public static function editedAt(FeedbackItem|FeedbackComment $text): ?string
    {
        return ($text->getAttributes()['edited_at'] ?? null) === null ? null : $text->edited_at->toIso8601String();
    }

    public static function isMine(FeedbackComment $comment, mixed $reader): bool
    {
        return $comment->isWrittenBy($reader);
    }

    /** Closed or declined: a banner stands in place of the steps. */
    public static function isClosed(FeedbackItem $item): bool
    {
        return in_array($item->status, [FeedbackStatus::Closed, FeedbackStatus::Declined], true);
    }

    public static function closedAt(FeedbackItem $item): ?CarbonInterface
    {
        return self::isClosed($item)
            ? $item->activities()->where('action', ActivityAction::StatusChanged)->first()?->created_at
            : null;
    }

    /** The resolution "Did this fix the problem?" is about; null when it is not asked. */
    public static function askedAt(FeedbackItem $item, mixed $reader): ?string
    {
        return $item->asksReporter($reader) && Gate::forUser($reader)->allows('answer', $item)
            ? $item->resolved_at->toIso8601String()
            : null;
    }

    public static function isConfirmed(FeedbackItem $item, mixed $reader): bool
    {
        return $item->isReportedBy($reader) && $item->reporterAnswer() === ReporterAnswer::Fixed;
    }

    /** @return array<string, mixed> `ReportRow` in ui/core/contract.ts, for an item of reports() */
    public static function row(FeedbackItem $item): array
    {
        return [
            'id' => $item->id,
            'type' => $item->type->value,
            'title' => $item->title,
            'status' => $item->status->value,
            'activity_at' => $item->reporterActivity()?->toIso8601String(),
            'replies' => (int) $item->replies_count,
            'unread' => (int) $item->unread_count,
        ];
    }

    /** @return array<string, mixed> `ReporterReport` in ui/core/contract.ts; the reader has read it now */
    public static function report(FeedbackItem $item, Model $reader): array
    {
        // Read first: a reply that lands before the comments are loaded counts as unread later.
        $readBefore = self::read($item, $reader);
        $page = $item->meta['url'] ?? null;

        return [
            'id' => $item->id,
            'type' => $item->type->value,
            'title' => $item->title,
            'description' => filled($item->description) ? $item->description : null,
            'format' => $item->descriptionFormat()->value,
            'edited_at' => self::editedAt($item),
            'editable' => $item->isEditableBy($reader),
            'status' => $item->status->value,
            'created_at' => $item->created_at?->toIso8601String(),
            'page_url' => is_string($page) && filled($page) ? $page : null,
            'closed_at' => self::closedAt($item)?->toIso8601String(),
            'attachments' => self::files($item)->map(AttachmentDocument::of(...))->all(),
            'comments' => self::comments($item)->map(fn (FeedbackComment $comment) => [
                'id' => $comment->id,
                'role' => $comment->author_role->value,
                'mine' => self::isMine($comment, $reader),
                'body' => $comment->body,
                'format' => $comment->bodyFormat()->value,
                'edited_at' => self::editedAt($comment),
                'editable' => $comment->author_role === AuthorRole::Reporter && $comment->isEditableBy($reader, $item),
                'created_at' => $comment->created_at?->toIso8601String(),
                'attachments' => $comment->attachments->map(AttachmentDocument::of(...))->all(),
            ])->all(),
            'asked_at' => self::askedAt($item, $reader),
            'confirmed' => self::isConfirmed($item, $reader),
            'read_before' => $readBefore,
        ];
    }
}

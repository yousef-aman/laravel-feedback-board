<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Api;

use YousefAman\FeedbackBoard\Enums\ActivityAction;
use YousefAman\FeedbackBoard\Enums\FeedbackPriority;
use YousefAman\FeedbackBoard\Models\FeedbackActivity;
use YousefAman\FeedbackBoard\Models\FeedbackAttachment;
use YousefAman\FeedbackBoard\Models\FeedbackComment;
use YousefAman\FeedbackBoard\Models\FeedbackItem;
use YousefAman\FeedbackBoard\Models\FeedbackPreparedReply;
use YousefAman\FeedbackBoard\Support\Person;
use YousefAman\FeedbackBoard\Support\PreparedReplies;
use YousefAman\FeedbackBoard\Support\ReportDetails;
use YousefAman\FeedbackBoard\Support\Ui;

final class DeveloperReportDocument
{
    /** @return array<string, mixed> */
    public static function of(FeedbackItem $item, mixed $reader): array
    {
        $cover = $item->coverAttachment;
        $sent = PreparedReplies::sent($item);
        $prepared = PreparedReplies::waiting($item, ['preparedBy', 'approvedBy']);

        return [
            'id' => $item->id,
            'type' => $item->type->value,
            'title' => $item->title,
            'description' => $item->description,
            'format' => $item->descriptionFormat()->value,
            'edited_at' => ReporterDocuments::editedAt($item),
            'editable' => $item->isEditableBy($reader),
            'status' => $item->status->value,
            'priority' => $item->priority?->value,
            'created_at' => $item->created_at?->toIso8601String(),
            'reporter' => $item->reporterLabel(),
            'assignee' => $item->assignee_id === null ? null : Person::name($item->assignee, $item->assignee_id),
            'answer' => $item->reporterAnswer()?->value,
            // The relation filters by MIME type; isImage() also checks the extension.
            'cover' => $cover?->isImage() ? AttachmentDocument::of($cover) : null,
            'attachments' => self::files($item->attachments()->orderBy('id')->get()),
            'context' => ReportDetails::context($item),
            // The runner's own record is there even when the copy among the links was lost.
            'pull_request' => ReportDetails::pullRequest($item) ?? Ui::safeUrl(($item->ai_state ?? [])['runner']['pr_url'] ?? null),
            'feed' => ReportDetails::feed($item)
                ->map(fn (array $entry) => $entry['kind'] === 'comment'
                    ? self::comment($entry, $sent->get($entry['id']), $item, $reader)
                    : self::activity($entry))
                ->all(),
            'prepared' => $prepared === null ? null : self::prepared($prepared),
            ...PlanDocuments::of($item),
        ];
    }

    /**
     * @param  iterable<FeedbackAttachment>  $attachments
     * @return list<array<string, mixed>>
     */
    private static function files(iterable $attachments): array
    {
        return array_values(collect($attachments)->map(AttachmentDocument::of(...))->all());
    }

    private static function comment(array $entry, ?FeedbackPreparedReply $sent, FeedbackItem $item, mixed $reader): array
    {
        /** @var FeedbackComment $comment */
        $comment = $entry['model'];

        return [
            'kind' => 'comment',
            'id' => $comment->id,
            'role' => $comment->author_role->value,
            'name' => $entry['name'],
            'internal' => $comment->is_internal,
            'body' => $comment->body,
            'format' => $comment->bodyFormat()->value,
            'edited_at' => ReporterDocuments::editedAt($comment),
            'editable' => $comment->isEditableBy($reader, $item),
            'created_at' => $comment->created_at?->toIso8601String(),
            'attachments' => self::files($comment->attachments),
            'written_by' => $sent === null ? null : self::writer($sent),
        ];
    }

    private static function activity(array $entry): array
    {
        /** @var FeedbackActivity $activity */
        $activity = $entry['model'];
        $properties = (array) $activity->properties;
        $to = $properties['to'] ?? null;
        // An old entry without the key was an assignment.
        $unassigned = array_key_exists('assignee_id', $properties) && $properties['assignee_id'] === null;

        return [
            'kind' => 'activity',
            'id' => $activity->id,
            'action' => $activity->action === ActivityAction::Assigned && $unassigned ? 'unassigned' : $activity->action->value,
            'actor' => $entry['actor'],
            'from' => $activity->from_status?->value,
            'to' => match ($activity->action) {
                ActivityAction::StatusChanged => $activity->to_status?->value,
                ActivityAction::PriorityChanged => FeedbackPriority::tryFrom((string) $to)?->value,
                ActivityAction::TypeChanged, ActivityAction::DueChanged => is_string($to) ? $to : null,
                default => null,
            },
            'assignee' => $entry['assignee'],
            'created_at' => $activity->created_at?->toIso8601String(),
        ];
    }

    private static function prepared(FeedbackPreparedReply $reply): array
    {
        return [
            'state' => $reply->state->value,
            'outcome' => $reply->outcome->value,
            'body' => $reply->body,
            // The address changes with the image, so a replaced one is not taken from the browser's cache.
            'image_url' => $reply->hasImage()
                ? route('feedback-board.prepared-replies.image', ['preparedReply' => $reply, 'v' => substr(sha1((string) $reply->image_path), 0, 12)])
                : null,
            'written_by' => self::writer($reply),
            'approved_by' => $reply->approvedBy === null ? null : Person::name($reply->approvedBy, $reply->approved_by_id),
            'fingerprint' => $reply->fingerprint(),
        ];
    }

    /** @return array{name: ?string, key: string} */
    private static function writer(FeedbackPreparedReply $reply): array
    {
        return ['name' => Person::name($reply->preparedBy, $reply->prepared_by_id), 'key' => (string) $reply->agent_key_name];
    }
}

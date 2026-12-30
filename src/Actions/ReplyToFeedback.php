<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Actions;

use Illuminate\Database\Eloquent\Model;
use YousefAman\FeedbackBoard\Support\FeedbackDatabase;
use YousefAman\FeedbackBoard\Enums\{ActivityAction, AuthorRole, TextFormat};
use YousefAman\FeedbackBoard\Events\FeedbackReplied;
use YousefAman\FeedbackBoard\Models\{FeedbackComment, FeedbackItem};

class ReplyToFeedback
{
    public function handle(FeedbackItem $item, string $body, ?Model $author, AuthorRole $role, bool $isInternal = false, bool $notifyReporter = true, bool $notifyDevelopers = true, TextFormat $format = TextFormat::Plain): FeedbackComment
    {
        return FeedbackDatabase::transaction(function () use ($item, $body, $author, $role, $isInternal, $notifyReporter, $notifyDevelopers, $format) {
            // The reporter sees public replies (including ingest and AI comments) as activity. Written first: on MySQL
            // a new comment holds a shared lock on its report, and two replies that both upgrade it are a deadlock.
            if (! $isInternal) {
                $item->forceFill(['reporter_activity_at' => $item->freshTimestamp()])->save();
            }

            $comment = $item->comments()->create([
                'author_type' => $author?->getMorphClass(),
                'author_id' => $author?->getKey(),
                'author_role' => $role,
                ...$format->columns('body', $body),
                'is_internal' => $isInternal,
            ]);

            $item->activities()->create([
                'actor_type' => $author?->getMorphClass(),
                'actor_id' => $author?->getKey(),
                'action' => ActivityAction::Replied,
                'properties' => ['is_internal' => $isInternal],
            ]);

            FeedbackReplied::dispatch($comment, $notifyReporter, $notifyDevelopers);

            return $comment;
        });
    }
}

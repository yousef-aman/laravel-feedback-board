<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Actions;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use YousefAman\FeedbackBoard\Support\FeedbackDatabase;
use Illuminate\Support\Str;
use YousefAman\FeedbackBoard\Enums\{ActivityAction, AuthorRole, FeedbackStatus, ReporterAnswer};
use YousefAman\FeedbackBoard\Events\FeedbackReopened;
use YousefAman\FeedbackBoard\Models\{FeedbackComment, FeedbackItem};

class AnswerResolvedReport
{
    public function __construct(private ReplyToFeedback $replyTo, private TransitionStatus $transition) {}

    /** @param  CarbonInterface  $shown  the `resolved_at` of the resolution the reporter was asked about */
    public function handle(FeedbackItem $item, ReporterAnswer $answer, Model $reporter, CarbonInterface $shown, ?string $note = null): bool
    {
        return FeedbackDatabase::transaction(function () use ($item, $answer, $reporter, $shown, $note): bool {
            $stored = $item->lockStored();

            if (! $stored->asksReporter($reporter) || $stored->resolved_at->getTimestamp() !== $shown->getTimestamp()) {
                return false;
            }

            if ($answer === ReporterAnswer::Fixed) {
                $this->record($stored, $answer, $reporter, ActivityAction::ReporterConfirmed);

                return true;
            }

            $comment = Str::trim((string) $note) !== ''
                ? $this->replyTo->handle($stored, (string) $note, $reporter, AuthorRole::Reporter, notifyDevelopers: false)
                : null;
            $this->transition->handle($stored, FeedbackStatus::InReview, $reporter);
            // After the transition, which clears the answer.
            $this->record($stored, $answer, $reporter, ActivityAction::ReporterReopened, $comment);

            FeedbackReopened::dispatch($stored, $comment);

            return true;
        });
    }

    private function record(FeedbackItem $item, ReporterAnswer $answer, Model $reporter, ActivityAction $action, ?FeedbackComment $comment = null): void
    {
        $item->forceFill(['reporter_answer' => $answer, 'reporter_answered_at' => now()])->save();

        $item->activities()->create([
            'actor_type' => $reporter->getMorphClass(),
            'actor_id' => $reporter->getKey(),
            'action' => $action,
            'properties' => $comment === null ? null : ['comment_id' => $comment->id],
        ]);
    }
}

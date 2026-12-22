<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Actions;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use YousefAman\FeedbackBoard\Enums\{ActivityAction, FeedbackStatus, ReporterAnswer};
use YousefAman\FeedbackBoard\Events\FeedbackStatusChanged;
use YousefAman\FeedbackBoard\Models\{FeedbackComment, FeedbackItem};
use YousefAman\FeedbackBoard\Support\ReopenedByReporter;

class TransitionStatus
{
    /** @param  ?FeedbackStatus  $shown  the status the person moving the report was looking at */
    public function handle(FeedbackItem $item, FeedbackStatus $to, ?Model $actor, ?FeedbackComment $reply = null, ?FeedbackStatus $shown = null): FeedbackItem
    {
        return DB::transaction(function () use ($item, $to, $actor, $reply, $shown) {
            $stored = $item->newQueryWithoutScopes()->whereKey($item->getKey())->lockForUpdate()->firstOrFail();
            // The caller's copy may be older than the row; its loaded counts stay.
            $item->setRawAttributes([...$item->getAttributes(), ...$stored->getAttributes()], true);
            $from = $item->status;
            $answer = $item->reporterAnswer();

            if ($shown === FeedbackStatus::Resolved && $from !== FeedbackStatus::Resolved && $answer === ReporterAnswer::NotFixed) {
                throw new ReopenedByReporter($item);
            }

            if ($from === $to) {
                return $item;
            }

            // An answer belongs to one resolution.
            if ($answer !== null && ($to === FeedbackStatus::Resolved || ($from->isTerminal() && $to->isOpen()))) {
                $item->forceFill(['reporter_answer' => null, 'reporter_answered_at' => null]);
            }

            $item->status = $to;
            $item->resolved_at = $to === FeedbackStatus::Resolved ? now() : ($to->isTerminal() ? $item->resolved_at : null);
            $item->reporter_activity_at = $item->freshTimestamp();
            $item->save();

            $item->activities()->create([
                'actor_type' => $actor?->getMorphClass(),
                'actor_id' => $actor?->getKey(),
                'action' => ActivityAction::StatusChanged,
                'from_status' => $from,
                'to_status' => $to,
            ]);

            FeedbackStatusChanged::dispatch($item, $from, $to, $actor, $reply);

            return $item;
        });
    }
}

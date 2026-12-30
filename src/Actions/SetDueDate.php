<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Actions;

use Illuminate\Database\Eloquent\Model;
use YousefAman\FeedbackBoard\Support\FeedbackDatabase;
use YousefAman\FeedbackBoard\Enums\ActivityAction;
use YousefAman\FeedbackBoard\Models\FeedbackItem;

class SetDueDate
{
    /** A date input gives the year 26 for "26": such a day is a slip. */
    public const RULES = ['nullable', 'date_format:Y-m-d', 'after_or_equal:2000-01-01'];

    /**
     * Sets or clears (null) the day and logs the change; an unchanged value writes nothing.
     *
     * @param  string|null  $day  as "2026-06-20"
     */
    public function handle(FeedbackItem $item, ?string $day, ?Model $actor): FeedbackItem
    {
        $from = $item->dueOn();

        if ($from === $day) {
            return $item;
        }

        return FeedbackDatabase::transaction(function () use ($item, $from, $day, $actor) {
            $item->forceFill(['due_on' => $day])->save();

            $item->activities()->create([
                'actor_type' => $actor?->getMorphClass(),
                'actor_id' => $actor?->getKey(),
                'action' => ActivityAction::DueChanged,
                'properties' => ['from' => $from, 'to' => $day],
            ]);

            return $item;
        });
    }
}

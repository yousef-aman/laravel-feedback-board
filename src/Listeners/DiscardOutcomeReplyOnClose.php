<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Listeners;

use Illuminate\Events\Dispatcher;
use YousefAman\FeedbackBoard\Actions\DiscardOutcomeReply;
use YousefAman\FeedbackBoard\Events\FeedbackStatusChanged;
use YousefAman\FeedbackBoard\Mcp\AgentAccess;
use YousefAman\FeedbackBoard\Models\FeedbackPreparedReply;

class DiscardOutcomeReplyOnClose
{
    public function handle(FeedbackStatusChanged $event): void
    {
        if (! AgentAccess::outcomesOn() || ! $event->to->isTerminal()) {
            return;
        }

        $discard = app(DiscardOutcomeReply::class);
        FeedbackPreparedReply::active()->where('feedback_item_id', $event->item->id)->get()
            ->each(fn (FeedbackPreparedReply $reply) => $discard->handle($reply));
    }

    public function subscribe(Dispatcher $events): array
    {
        return [FeedbackStatusChanged::class => 'handle'];
    }
}

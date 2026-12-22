<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use YousefAman\FeedbackBoard\Models\{FeedbackComment, FeedbackItem};

/** The reporter of a resolved report said that the problem is still there. */
class FeedbackReopened implements ShouldDispatchAfterCommit
{
    use Dispatchable, SerializesModels;

    public function __construct(public FeedbackItem $item, public ?FeedbackComment $note = null) {}
}

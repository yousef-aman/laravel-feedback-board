<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Support;

use RuntimeException;
use YousefAman\FeedbackBoard\Models\FeedbackItem;

final class ReopenedByReporter extends RuntimeException
{
    public function __construct(public readonly FeedbackItem $item)
    {
        parent::__construct('The reporter reopened report '.$item->id.'.');
    }
}

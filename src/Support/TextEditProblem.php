<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Support;

use RuntimeException;

final class TextEditProblem extends RuntimeException
{
    /** @param  'closed'|'changed'  $reason */
    private function __construct(public readonly string $reason)
    {
        parent::__construct(__('feedback-board::feedback-board.edit.'.$reason));
    }

    public static function closed(): self
    {
        return new self('closed');
    }

    public static function changed(): self
    {
        return new self('changed');
    }
}

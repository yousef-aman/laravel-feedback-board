<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Support;

use RuntimeException;

/** The label, person, checklist or task is not there any more. */
final class PlanProblem extends RuntimeException
{
    public function __construct()
    {
        parent::__construct(__('feedback-board::feedback-board.plan.gone'));
    }
}

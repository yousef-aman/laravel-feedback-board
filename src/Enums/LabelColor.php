<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Enums;

enum LabelColor: string
{
    case Gray = 'gray';
    case Red = 'red';
    case Orange = 'orange';
    case Yellow = 'yellow';
    case Green = 'green';
    case Blue = 'blue';
    case Purple = 'purple';
    case Pink = 'pink';

    public function label(): string
    {
        return __('feedback-board::feedback-board.plan.colors.'.$this->value);
    }
}

<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Enums;

enum ReporterAnswer: string
{
    case Fixed = 'fixed';
    case NotFixed = 'not_fixed';

    public function label(): string
    {
        return __('feedback-board::feedback-board.answer.badge_'.$this->value);
    }

    public function color(): string
    {
        return match ($this) {
            self::Fixed => 'success',
            self::NotFixed => 'warning',
        };
    }
}

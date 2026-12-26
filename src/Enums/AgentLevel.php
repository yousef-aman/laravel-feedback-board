<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Enums;

enum AgentLevel: string
{
    case Notes = 'notes';
    case Drafts = 'drafts';
    case Send = 'send';

    public function rank(): int
    {
        return match ($this) {
            self::Notes => 0,
            self::Drafts => 1,
            self::Send => 2,
        };
    }

    public function atLeast(self $other): bool
    {
        return $this->rank() >= $other->rank();
    }

    public static function lower(self $a, self $b): self
    {
        return $a->rank() <= $b->rank() ? $a : $b;
    }

    public function label(): string
    {
        return __('feedback-board::feedback-board.agents.level_'.$this->value);
    }

    public function icon(): string
    {
        return match ($this) {
            self::Notes => 'lock-closed',
            self::Drafts => 'document',
            self::Send => 'paper-airplane',
        };
    }
}

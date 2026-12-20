<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Enums;

enum PreparedReplyState: string
{
    case Draft = 'draft';
    case Approved = 'approved';
    case Sent = 'sent';
    case Discarded = 'discarded';

    public function isActive(): bool
    {
        return $this === self::Draft || $this === self::Approved;
    }
}

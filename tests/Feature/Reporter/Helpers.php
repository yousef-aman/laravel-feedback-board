<?php

use YousefAman\FeedbackBoard\Enums\FeedbackStatus;
use YousefAman\FeedbackBoard\Models\FeedbackItem;
use YousefAman\FeedbackBoard\Tests\TestUser;

/** @return array{FeedbackItem, TestUser} */
function resolvedReport(?DateTimeInterface $at = null, array $attributes = []): array
{
    $reporter = TestUser::create(['name' => 'Reporter', 'email' => 'reporter@x.com']);

    $item = FeedbackItem::factory()->create([
        'status' => FeedbackStatus::Resolved,
        'resolved_at' => $at ?? now(),
        'reporter_type' => $reporter->getMorphClass(),
        'reporter_id' => $reporter->getKey(),
        ...$attributes,
    ]);

    return [$item->fresh(), $reporter];
}

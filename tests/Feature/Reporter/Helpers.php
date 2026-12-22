<?php

use YousefAman\FeedbackBoard\Actions\AnswerResolvedReport;
use YousefAman\FeedbackBoard\Enums\{FeedbackStatus, ReporterAnswer};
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

function reporterAnswers(FeedbackItem $item, ReporterAnswer $answer, TestUser $reporter, ?string $note = null): void
{
    $item = $item->fresh();

    expect(app(AnswerResolvedReport::class)->handle($item, $answer, $reporter, $item->resolved_at, $note))->toBeTrue();
}

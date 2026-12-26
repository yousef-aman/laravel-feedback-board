<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Support;

use Illuminate\Database\Eloquent\Collection;
use YousefAman\FeedbackBoard\Enums\FeedbackStatus;
use YousefAman\FeedbackBoard\Models\FeedbackItem;

/** Where a developer put a card in its column: right below one card, else right above another. */
final class BoardPlace
{
    /** Positions are microseconds, as a report without one stands at the time it was sent. */
    private const STEP = 1000;

    private function __construct(private readonly ?int $above, private readonly ?int $below) {}

    /** Null when neither card is named: the report then stands where it stood, or at its date. */
    public static function between(?int $above, ?int $below): ?self
    {
        return $above === null && $below === null ? null : new self($above, $below);
    }

    /**
     * @param  Collection<int, FeedbackItem>  $newestFirst
     * @return Collection<int, FeedbackItem>
     */
    public static function sort(Collection $newestFirst): Collection
    {
        return $newestFirst->sortByDesc(self::of(...))->values();
    }

    /** Within the transaction that has locked the report. */
    public function take(FeedbackItem $item, FeedbackStatus $column): void
    {
        // The app has not run the migration.
        if (! array_key_exists('board_position', $item->getAttributes())) {
            return;
        }

        $others = self::sort(FeedbackItem::query()->where('status', $column->value)->whereKeyNot($item->getKey())
            ->latest()->orderByDesc('id')->get(['id', 'board_position', 'created_at']));
        $index = $this->index($others);

        if ($index === null) {
            return;
        }

        $upper = $index === 0 ? null : self::of($others[$index - 1]);
        $lower = isset($others[$index]) ? self::of($others[$index]) : null;
        $position = match (true) {
            $upper === null => max((int) now()->format('Uu'), $lower + self::STEP),
            $lower === null || $upper - $lower < 2 => $upper - self::STEP,
            default => intdiv($upper + $lower, 2),
        };
        self::store($item, $position);

        // There was no room between the two, so what is below moves down as far as needed.
        foreach ($others->slice($index) as $other) {
            if (self::of($other) < $position) {
                break;
            }
            self::store($other, $position -= self::STEP);
        }
    }

    /** @param  Collection<int, FeedbackItem>  $others */
    private function index(Collection $others): ?int
    {
        $above = $others->search(fn (FeedbackItem $other) => $other->id === $this->above);
        if ($above !== false) {
            return $above + 1;
        }
        $below = $others->search(fn (FeedbackItem $other) => $other->id === $this->below);

        return $below === false ? null : $below;
    }

    private static function of(FeedbackItem $item): int
    {
        return (int) ($item->getAttributes()['board_position'] ?? $item->created_at?->format('Uu'));
    }

    /** Leaves updated_at alone. */
    private static function store(FeedbackItem $item, int $position): void
    {
        FeedbackItem::query()->whereKey($item->getKey())->toBase()->update(['board_position' => $position]);
        $item->forceFill(['board_position' => $position])->syncOriginalAttribute('board_position');
    }
}

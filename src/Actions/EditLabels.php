<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Actions;

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\Rule;
use YousefAman\FeedbackBoard\Enums\LabelColor;
use YousefAman\FeedbackBoard\Models\{FeedbackItem, FeedbackLabel};
use YousefAman\FeedbackBoard\Support\{PlanProblem, Utf8};

/** The board's labels, and which of them a report carries. Not logged: a card shows its labels itself. */
class EditLabels
{
    /** @return array<string, list<mixed>> */
    public static function rules(): array
    {
        return [
            'name' => ['required', 'string', Utf8::RULE, 'max:50'],
            'color' => ['required', Rule::enum(LabelColor::class)],
        ];
    }

    public function add(string $name, LabelColor $color): FeedbackLabel
    {
        return FeedbackLabel::query()->create(['name' => $name, 'color' => $color]);
    }

    /** @throws PlanProblem */
    public function change(int $id, string $name, LabelColor $color): void
    {
        $this->find($id)->update(['name' => $name, 'color' => $color]);
    }

    /** From every report too. */
    public function delete(int $id): void
    {
        FeedbackLabel::query()->whereKey($id)->delete();
    }

    /** @throws PlanProblem */
    public function put(FeedbackItem $item, int $id, bool $on): void
    {
        if (! $on) {
            $item->labels()->detach($id);

            return;
        }

        try {
            $item->labels()->syncWithoutDetaching([$this->find($id)->getKey()]);
        } catch (UniqueConstraintViolationException) {
            // Somebody else put it on a moment ago.
        }
    }

    private function find(int $id): FeedbackLabel
    {
        return FeedbackLabel::query()->find($id) ?? throw new PlanProblem;
    }
}

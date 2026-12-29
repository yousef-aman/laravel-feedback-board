<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Http\Controllers\Api\Board;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use YousefAman\FeedbackBoard\Actions\EditLabels;
use YousefAman\FeedbackBoard\Api\{Answer, PlanDocuments, Refusal};
use YousefAman\FeedbackBoard\Enums\LabelColor;
use YousefAman\FeedbackBoard\Support\PlanProblem;

/** The board's own labels. An id is a string: a number too large for an integer names no label. */
final class LabelController
{
    public function store(Request $request, EditLabels $labels): JsonResponse
    {
        $label = $labels->add(...$this->input($request));

        return Answer::of(['id' => $label->id, 'labels' => PlanDocuments::labels()], 201);
    }

    public function update(Request $request, string $label, EditLabels $labels): JsonResponse
    {
        $input = $this->input($request);

        try {
            $labels->change((int) $label, ...$input);
        } catch (PlanProblem $problem) {
            throw Refusal::because('gone', $problem->getMessage(), PlanDocuments::labels());
        }

        return Answer::of(PlanDocuments::labels());
    }

    public function delete(string $label, EditLabels $labels): JsonResponse
    {
        $labels->delete((int) $label);

        return Answer::of(PlanDocuments::labels());
    }

    /** @return array{name: string, color: LabelColor} */
    private function input(Request $request): array
    {
        $data = $request->validate(EditLabels::rules());

        return ['name' => $data['name'], 'color' => LabelColor::from($data['color'])];
    }
}

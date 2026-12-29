<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Http\Controllers\Api\Board;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use YousefAman\FeedbackBoard\Actions\EditChecklists;
use YousefAman\FeedbackBoard\Http\Controllers\Api\Board\Concerns\ChangesPlan;
use YousefAman\FeedbackBoard\Models\FeedbackItem;

/** The checklists of a report and their tasks. An id is a string: a number too large for an integer names nothing. */
final class ChecklistController
{
    use ChangesPlan;

    public function __construct(private readonly EditChecklists $lists) {}

    public function store(Request $request, FeedbackItem $feedbackReport): JsonResponse
    {
        $data = $request->validate(['title' => EditChecklists::TITLE]);

        return $this->change($feedbackReport, fn () => $this->lists->add($feedbackReport, $data['title']), 201);
    }

    public function update(Request $request, FeedbackItem $feedbackReport, string $checklist): JsonResponse
    {
        $data = $request->validate(['title' => EditChecklists::TITLE]);

        return $this->change($feedbackReport, fn () => $this->lists->rename($feedbackReport, (int) $checklist, $data['title']));
    }

    public function delete(FeedbackItem $feedbackReport, string $checklist): JsonResponse
    {
        return $this->change($feedbackReport, fn () => $this->lists->delete($feedbackReport, (int) $checklist));
    }

    public function storeTask(Request $request, FeedbackItem $feedbackReport, string $checklist): JsonResponse
    {
        $data = $request->validate(['text' => EditChecklists::TEXT]);

        return $this->change($feedbackReport, fn () => $this->lists->addTask($feedbackReport, (int) $checklist, $data['text']), 201);
    }

    public function updateTask(Request $request, FeedbackItem $feedbackReport, string $task): JsonResponse
    {
        $data = $request->validate(['text' => ['sometimes', ...EditChecklists::TEXT], 'done' => ['sometimes', 'required', 'boolean']]);

        return $this->change($feedbackReport, fn () => $this->lists->changeTask($feedbackReport, (int) $task, $data));
    }

    public function moveTask(Request $request, FeedbackItem $feedbackReport, string $task): JsonResponse
    {
        $data = $request->validate([
            'checklist' => ['required', 'integer'],
            'above' => ['nullable', 'integer'],
            'below' => ['nullable', 'integer'],
        ]);
        [$above, $below] = array_map(fn (string $other) => isset($data[$other]) ? (int) $data[$other] : null, ['above', 'below']);

        return $this->change($feedbackReport, fn () => $this->lists->moveTask($feedbackReport, (int) $task, (int) $data['checklist'], $above, $below));
    }

    public function deleteTask(FeedbackItem $feedbackReport, string $task): JsonResponse
    {
        return $this->change($feedbackReport, fn () => $this->lists->deleteTask($feedbackReport, (int) $task));
    }
}

<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Actions;

use Illuminate\Support\Collection;
use YousefAman\FeedbackBoard\Support\FeedbackDatabase;
use YousefAman\FeedbackBoard\Models\{FeedbackChecklist, FeedbackItem, FeedbackTask};
use YousefAman\FeedbackBoard\Support\{PlanProblem, Utf8};

/** The checklists of a report. Not logged: a list shows itself what is done. */
class EditChecklists
{
    public const TITLE = ['required', 'string', Utf8::RULE, 'max:120'];

    public const TEXT = ['required', 'string', Utf8::RULE, 'max:500'];

    public function add(FeedbackItem $item, string $title): FeedbackChecklist
    {
        return $item->checklists()->create(['title' => $title]);
    }

    /** @throws PlanProblem */
    public function rename(FeedbackItem $item, int $checklist, string $title): void
    {
        $this->checklist($item, $checklist)->update(['title' => $title]);
    }

    public function delete(FeedbackItem $item, int $checklist): void
    {
        // Not while a task is on its way into the list.
        FeedbackDatabase::transaction(fn () => $item->lockStored()->checklists()->whereKey($checklist)->delete());
    }

    /** @throws PlanProblem */
    public function addTask(FeedbackItem $item, int $checklist, string $text): FeedbackTask
    {
        return FeedbackDatabase::transaction(function () use ($item, $checklist, $text): FeedbackTask {
            $tasks = $this->checklist($item->lockStored(), $checklist)->tasks();

            return $tasks->create(['text' => $text, 'position' => (int) $tasks->max('position') + 1]);
        });
    }

    /**
     * @param  array{text?: string, done?: bool}  $changes
     *
     * @throws PlanProblem
     */
    public function changeTask(FeedbackItem $item, int $task, array $changes): void
    {
        $this->task($item, $task)->update($changes);
    }

    /**
     * Right below one task of the list, else right above another, else last.
     *
     * @throws PlanProblem
     */
    public function moveTask(FeedbackItem $item, int $task, int $checklist, ?int $above, ?int $below): void
    {
        FeedbackDatabase::transaction(function () use ($item, $task, $checklist, $above, $below): void {
            $stored = $item->lockStored();
            $moved = $this->task($stored, $task);
            $others = $this->checklist($stored, $checklist)->tasks()->whereKeyNot($task)->get();

            $others->splice($this->index($others, $above, $below), 0, [$moved]);

            foreach ($others->values() as $position => $one) {
                $one->fill(['feedback_checklist_id' => $checklist, 'position' => $position + 1])->save();
            }
        });
    }

    public function deleteTask(FeedbackItem $item, int $task): void
    {
        FeedbackTask::query()->whereKey($task)
            ->whereIn('feedback_checklist_id', $item->checklists()->reorder()->select('id'))
            ->delete();
    }

    /** @param  Collection<int, FeedbackTask>  $others */
    private function index(Collection $others, ?int $above, ?int $below): int
    {
        $at = fn (?int $id): int|false => $id === null ? false : $others->search(fn (FeedbackTask $task) => $task->id === $id);

        return match (true) {
            ($index = $at($above)) !== false => $index + 1,
            ($index = $at($below)) !== false => $index,
            default => $others->count(),
        };
    }

    private function checklist(FeedbackItem $item, int $id): FeedbackChecklist
    {
        return $item->checklists()->find($id) ?? throw new PlanProblem;
    }

    private function task(FeedbackItem $item, int $id): FeedbackTask
    {
        return FeedbackTask::query()->whereKey($id)
            ->whereIn('feedback_checklist_id', $item->checklists()->reorder()->select('id'))
            ->first() ?? throw new PlanProblem;
    }
}

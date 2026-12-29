<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Livewire\Concerns;

use Closure;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use YousefAman\FeedbackBoard\Actions\{EditChecklists, EditLabels, SetDueDate, SetMember};
use YousefAman\FeedbackBoard\Api\PlanDocuments;
use YousefAman\FeedbackBoard\Enums\LabelColor;
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Models\{FeedbackItem, FeedbackLabel};
use YousefAman\FeedbackBoard\Support\PlanProblem;

/** The due date, the members, the labels and the checklists of a report. */
trait PlansReport
{
    /** Which of them is open below the properties: `due`, `members` or `labels`. */
    #[Locked]
    public ?string $planOpen = null;

    /** What a form stands in place of: `label-3`, `list-2`, `task-4`, or `label-new` and `list-new`. */
    #[Locked]
    public ?string $planForm = null;

    /** What closed last, of both, or what stands beside it when it was deleted: its button takes the focus. */
    #[Locked]
    public ?string $planClosed = null;

    /** Opens one of them, or closes the one that is open. */
    public function openPlan(string $part): void
    {
        $this->guardPlan();
        $this->planClosed = $this->planOpen;
        $this->planOpen = $this->planOpen === $part ? null : $part;
        $this->planForm = $this->planOpen === 'labels' && ! FeedbackLabel::query()->exists() ? 'label-new' : null;
        $this->resetErrorBag(['plan', 'tasks']);
    }

    public function openPlanForm(string $form): void
    {
        $this->guardPlan();
        $this->planForm = $form;
        $this->planClosed = null;
        $this->resetErrorBag(['plan', 'tasks']);
    }

    public function closePlanForm(): void
    {
        $this->guardPlan();
        $this->planClosed = $this->planForm;
        $this->planForm = null;
        $this->resetErrorBag(['plan', 'tasks']);
    }

    public function saveDue(string $day, SetDueDate $set): void
    {
        $saved = $this->plan('plan', function () use ($day, $set): void {
            $valid = self::valid(['due' => $day === '' ? null : $day], ['due' => SetDueDate::RULES]);
            $set->handle($this->item, $valid['due'], FeedbackBoard::user());
        });

        if ($saved) {
            $this->planClosed = 'due';
            $this->planOpen = null;
        }
    }

    public function putMember(string $member, bool $on, SetMember $set): void
    {
        $this->plan('plan', fn () => $set->handle($this->item, $member, $on, FeedbackBoard::user()));
    }

    public function putLabel(int $label, bool $on, EditLabels $labels): void
    {
        $this->plan('plan', fn () => $labels->put($this->item, $label, $on));
    }

    /** Whoever makes a label, without an id, wants it on the report that is open. */
    public function saveLabel(?int $label, string $name, string $color, EditLabels $labels): void
    {
        $this->plan('plan', function () use ($label, $name, $color, $labels): void {
            ['name' => $name, 'color' => $color] = self::valid(['name' => $name, 'color' => $color], EditLabels::rules());
            $label === null
                ? $labels->put($this->item, $labels->add($name, LabelColor::from($color))->id, true)
                : $labels->change($label, $name, LabelColor::from($color));
            $this->closePlanForm();
        });
    }

    public function deleteLabel(int $label, EditLabels $labels): void
    {
        $this->plan('plan', function () use ($label, $labels): void {
            $labels->delete($label);
            $this->closePlanForm();
            $this->planClosed = 'label-new';
        });
    }

    public function saveChecklist(?int $list, string $title, EditChecklists $lists): void
    {
        $this->plan('tasks', function () use ($list, $title, $lists): void {
            ['title' => $title] = self::valid(['title' => $title], ['title' => EditChecklists::TITLE]);
            $list === null ? $lists->add($this->item, $title) : $lists->rename($this->item, $list, $title);
            $this->closePlanForm();
        });
    }

    public function deleteChecklist(int $list, EditChecklists $lists): void
    {
        $this->plan('tasks', function () use ($list, $lists): void {
            $lists->delete($this->item, $list);
            $this->closePlanForm();
            $this->planClosed = 'list-new';
        });
    }

    /** @return bool whether it was added: the page keeps the text otherwise */
    public function addTask(int $list, string $text, EditChecklists $lists): bool
    {
        return $this->plan('tasks', fn () => $lists->addTask($this->item, $list, self::valid(['task' => $text], ['task' => EditChecklists::TEXT])['task']));
    }

    public function saveTask(int $task, string $text, EditChecklists $lists): void
    {
        $this->plan('tasks', function () use ($task, $text, $lists): void {
            $lists->changeTask($this->item, $task, ['text' => self::valid(['task' => $text], ['task' => EditChecklists::TEXT])['task']]);
            $this->closePlanForm();
        });
    }

    public function checkTask(int $task, bool $done, EditChecklists $lists): void
    {
        $this->plan('tasks', fn () => $lists->changeTask($this->item, $task, ['done' => $done]));
    }

    public function moveTask(int $task, int $list, ?int $above, ?int $below, EditChecklists $lists): void
    {
        $this->plan('tasks', fn () => $lists->moveTask($this->item, $task, $list, $above, $below));
    }

    public function deleteTask(int $task, EditChecklists $lists): void
    {
        $this->plan('tasks', function () use ($task, $lists): void {
            $beside = $this->besideTask($task);
            $lists->deleteTask($this->item, $task);
            $this->closePlanForm();
            $this->planClosed = $beside;
        });
    }

    /** The next task, or the one before the last, or the checklist of an only one. */
    private function besideTask(int $task): ?string
    {
        foreach ($this->item->checklists()->with('tasks')->get() as $list) {
            $ids = $list->tasks->modelKeys();
            if (($at = array_search($task, $ids, true)) !== false) {
                $beside = $ids[$at + 1] ?? $ids[$at - 1] ?? null;

                return $beside === null ? 'list-'.$list->getKey() : 'task-'.$beside;
            }
        }

        return null;
    }

    /** @return array{plan: ?array<string, mixed>, planLabels: list<array{id: int, name: string, color: string}>, planPeople: list<array{key: string, name: string}>, planAlone: bool} */
    private function planData(): array
    {
        $plan = FeedbackItem::storesPlans() ? PlanDocuments::of($this->item) : null;
        $team = $plan !== null && $this->planOpen === 'members' ? PlanDocuments::team(FeedbackBoard::user()) : [];

        return [
            'plan' => $plan,
            'planLabels' => PlanDocuments::labels(),
            // Somebody who left the team can still be on the report.
            'planPeople' => $team === [] ? [] : [...array_udiff($plan['members'], $team, fn (array $a, array $b) => $a['key'] <=> $b['key']), ...$team],
            'planAlone' => count($team) < 2,
        ];
    }

    private function guardPlan(): void
    {
        $this->guard();
        abort_unless(FeedbackItem::storesPlans(), 404);
    }

    /** Makes a change and says whether it was made. Why it was not stands as an error named `$bag`. */
    private function plan(string $bag, Closure $change): bool
    {
        $this->guardPlan();
        $this->resetErrorBag(['plan', 'tasks']);
        // Else a button that is drawn again, because its task moved, would take the focus.
        $this->planClosed = null;

        try {
            $change();
        } catch (PlanProblem $problem) {
            $this->addError($bag, $problem->getMessage());
        } catch (ValidationException $e) {
            $this->addError($bag, (string) $e->validator->errors()->first());
        }

        $this->changed();

        return ! $this->getErrorBag()->has($bag);
    }

    /**
     * @param  array<string, ?string>  $input  by names that are texts of `plan` too
     * @param  array<string, list<mixed>>  $rules
     * @return array<string, ?string>
     */
    private static function valid(array $input, array $rules): array
    {
        $names = array_map(fn (string $field) => __('feedback-board::feedback-board.plan.'.$field), array_combine($fields = array_keys($rules), $fields));

        return Validator::make(array_map(fn (?string $text) => $text === null ? null : Str::trim($text), $input), $rules, attributes: $names)->validate();
    }
}

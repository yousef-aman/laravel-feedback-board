<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Api;

use Illuminate\Database\Eloquent\Model;
use YousefAman\FeedbackBoard\Models\{FeedbackChecklist, FeedbackItem, FeedbackLabel, FeedbackMember, FeedbackTask};
use YousefAman\FeedbackBoard\Support\{Person, Team};

/** Labels, the due date, members and checklists: for developers only. */
final class PlanDocuments
{
    /** @return list<array{id: int, name: string, color: string}> */
    public static function labels(): array
    {
        return ! FeedbackItem::storesPlans() ? [] : FeedbackLabel::query()->orderBy('id')->get()
            ->map(fn (FeedbackLabel $label) => ['id' => $label->id, 'name' => $label->name, 'color' => $label->color->value])
            ->all();
    }

    /** @return list<array{key: string, name: string}> */
    public static function team(Model $developer): array
    {
        return Team::of($developer)->map(fn (Model $person, string $key) => ['key' => $key, 'name' => Person::name($person)])->values()->all();
    }

    /** @return array{labels: list<int>, due_on: ?string, members: list<array{key: string, name: string}>, checklists: list<array<string, mixed>>} */
    public static function of(FeedbackItem $item): array
    {
        if (! FeedbackItem::storesPlans()) {
            return ['labels' => [], 'due_on' => null, 'members' => [], 'checklists' => []];
        }

        return [
            'labels' => $item->labels()->get()->modelKeys(),
            'due_on' => $item->dueOn(),
            'members' => $item->members()->with('member')->get()
                ->map(fn (FeedbackMember $member) => ['key' => Team::key($member->member_type, $member->member_id), 'name' => Person::name($member->member, $member->member_id)])
                ->all(),
            'checklists' => $item->checklists()->with('tasks')->get()
                ->map(fn (FeedbackChecklist $list) => [
                    'id' => $list->id,
                    'title' => $list->title,
                    'tasks' => $list->tasks->map(fn (FeedbackTask $task) => ['id' => $task->id, 'text' => $task->text, 'done' => $task->done])->all(),
                ])
                ->all(),
        ];
    }

    /** @return array{labels: list<int>, due_on: ?string, members: list<string>, tasks: array{done: int, total: int}|null} for an item of BoardCards */
    public static function card(FeedbackItem $item): array
    {
        if (! FeedbackItem::storesPlans()) {
            return ['labels' => [], 'due_on' => null, 'members' => [], 'tasks' => null];
        }

        return [
            'labels' => $item->labels->modelKeys(),
            'due_on' => $item->dueOn(),
            'members' => $item->members->map(fn (FeedbackMember $member) => Person::name($member->member, $member->member_id))->all(),
            'tasks' => (int) $item->tasks_count === 0 ? null : ['done' => (int) $item->done_tasks_count, 'total' => (int) $item->tasks_count],
        ];
    }
}

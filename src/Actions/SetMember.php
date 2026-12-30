<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Actions;

use Illuminate\Database\Eloquent\Model;
use YousefAman\FeedbackBoard\Support\FeedbackDatabase;
use YousefAman\FeedbackBoard\Enums\ActivityAction;
use YousefAman\FeedbackBoard\Models\{FeedbackItem, FeedbackMember};
use YousefAman\FeedbackBoard\Support\{PlanProblem, Team};

class SetMember
{
    /**
     * Puts a person on a report or takes them off, and logs the change; one who is there already is not added twice.
     *
     * @param  string  $key  of `Team::key()`
     *
     * @throws PlanProblem
     */
    public function handle(FeedbackItem $item, string $key, bool $on, Model $actor): void
    {
        $on ? $this->add($item, Team::of($actor)->get($key) ?? throw new PlanProblem, $actor) : $this->remove($item, $key, $actor);
    }

    private function add(FeedbackItem $item, Model $person, Model $actor): void
    {
        FeedbackDatabase::transaction(function () use ($item, $person, $actor): void {
            $member = $item->members()->createOrFirst(['member_type' => $person->getMorphClass(), 'member_id' => $person->getKey()]);

            $member->wasRecentlyCreated && self::log($item, ActivityAction::MemberAdded, $person->getMorphClass(), $person->getKey(), $actor);
        });
    }

    private function remove(FeedbackItem $item, string $key, Model $actor): void
    {
        $member = $item->members()->get()->first(fn (FeedbackMember $member) => Team::key($member->member_type, $member->member_id) === $key);

        FeedbackDatabase::transaction(function () use ($item, $member, $actor): void {
            // Zero when somebody else took them off a moment ago.
            if ($member !== null && $member->newQuery()->whereKey($member->getKey())->delete() > 0) {
                self::log($item, ActivityAction::MemberRemoved, $member->member_type, $member->member_id, $actor);
            }
        });
    }

    private static function log(FeedbackItem $item, ActivityAction $action, string $type, int|string $id, Model $actor): void
    {
        $item->activities()->create([
            'actor_type' => $actor->getMorphClass(),
            'actor_id' => $actor->getKey(),
            'action' => $action,
            // The names of an assignment, so one query finds the people of both.
            'properties' => ['assignee_id' => $id, 'assignee_type' => $type],
        ]);
    }
}

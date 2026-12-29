<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use YousefAman\FeedbackBoard\Policies\FeedbackItemPolicy;

/**
 * The developers who can be put on a report. The host's users are not searched: these are the ones the app
 * notifies, the ones who have opened the board, and the one who asks.
 */
final class Team
{
    /** @return Collection<string, Model> by key, in the order of their names */
    public static function of(Model $developer): Collection
    {
        return app(DeveloperRecipients::class)->resolve()
            ->filter(fn (mixed $recipient) => $recipient instanceof Model)
            ->concat(Person::find(DeveloperReads::readers()))
            ->push($developer)
            ->keyBy(fn (Model $person) => self::key($person->getMorphClass(), $person->getKey()))
            ->filter(FeedbackItemPolicy::isDeveloper(...))
            ->sortBy(fn (Model $person) => mb_strtolower((string) Person::name($person)));
    }

    /** Names a person in an answer without giving away the class or the id. */
    public static function key(string $type, int|string $id): string
    {
        return hash('sha256', $type.':'.$id);
    }
}

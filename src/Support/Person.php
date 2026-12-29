<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;

/** Display names for the people on a report: users of the host app, whatever their columns. */
final class Person
{
    /** The name, then the e-mail, then "#id"; null when there is nothing to show. */
    public static function name(?Model $model, int|string|null $id = null): ?string
    {
        foreach (['name', 'email'] as $attribute) {
            $value = data_get($model, $attribute);

            if (is_string($value) && trim($value) !== '') {
                return $value;
            }
        }

        $id ??= $model?->getKey();

        return $id === null || $id === '' ? null : '#'.$id;
    }

    /**
     * One query for each type; whoever is not found is left out.
     *
     * @param  iterable<array{0: string, 1: int|string}>  $people  type and id
     * @return list<Model>
     */
    public static function find(iterable $people): array
    {
        $models = [];

        foreach (collect($people)->groupBy(fn (array $person) => $person[0]) as $type => $rows) {
            $class = Relation::getMorphedModel($type) ?? $type;

            if (is_subclass_of($class, Model::class)) {
                array_push($models, ...$class::query()->whereKey($rows->pluck(1)->unique()->values()->all())->get());
            }
        }

        return $models;
    }

    /** One letter for an avatar: a single code point, never two joined Arabic letters. */
    public static function initial(string $name): string
    {
        $letter = mb_strtoupper(mb_substr(trim($name), 0, 1));

        return $letter !== '' ? $letter : '?';
    }

    /** A stable 1–4 avatar hue from the name. */
    public static function hue(string $name): int
    {
        return crc32($name) % 4 + 1;
    }
}

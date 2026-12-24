<?php

use YousefAman\FeedbackBoard\Support\Person;

/** The interface computes both on its own; tests/ui/core/person.test.ts reads the same file. */
it('gives a name the initial and the hue of the shared cases', function (string $name, string $initial, int $hue) {
    expect(Person::initial($name))->toBe($initial)
        ->and(Person::hue($name))->toBe($hue);
})->with(fn () => array_map(
    array_values(...),
    json_decode(file_get_contents(__DIR__.'/../contract/people.json'), true, flags: JSON_THROW_ON_ERROR),
));

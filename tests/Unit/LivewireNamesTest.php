<?php

// In the browser $wire.<name> resolves to the property, so a same-named action can never be called.
it('gives no Livewire component a public property and a public method of the same name', function () {
    $clashes = [];

    foreach (glob(__DIR__.'/../../src/Livewire/*.php') as $file) {
        $class = new ReflectionClass('YousefAman\\FeedbackBoard\\Livewire\\'.basename($file, '.php'));

        foreach ($class->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            if (! $property->isStatic() && $class->hasMethod($property->getName()) && $class->getMethod($property->getName())->isPublic()) {
                $clashes[] = $class->getShortName().'::'.$property->getName();
            }
        }
    }

    expect($clashes)->toBe([]);
});

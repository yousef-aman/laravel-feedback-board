<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Livewire\Concerns;

use Illuminate\Validation\ValidationException;

/** Tells the component's own view that a form was refused; see partials/wrong-field. */
trait LeadsToWrongField
{
    public function exceptionLeadsToWrongField(\Throwable $e): void
    {
        if ($e instanceof ValidationException) {
            $this->dispatch('feedback-refused')->self();
        }
    }
}

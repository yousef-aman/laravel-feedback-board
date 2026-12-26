{{-- The new-report sheet inside a slide-over: the form component renders its own heading, intro and close. Needs $titleId. --}}
@livewire('feedback-board::feedback-form', ['titleId' => $titleId], key($titleId))

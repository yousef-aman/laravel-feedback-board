{{--
    A small form in place of what it changes; see PlansReport. `save` is an Alpine expression that calls `target`,
    and `close` and `delete` are Livewire actions. Here and in every view, .catch() takes the refusal that Livewire 4
    gives to a call that failed: Livewire has told the person, and Alpine would report it as an error of the page.
--}}
@props(['save', 'target', 'close' => 'closePlanForm()', 'delete' => null, 'confirm' => null])
<form class="fb-inline" x-data x-on:submit.prevent="{{ $save }}.catch(() => {})" x-on:keydown.escape.stop="$event.isComposing || $wire.{{ $close }}.catch(() => {})">
    {{ $slot }}
    <div class="fb-actions">
        <button type="submit" class="fb-btn fb-btn--primary fb-btn--sm" x-init="@include('feedback-board::partials.focus-back')" wire:loading.attr="disabled" wire:target="{{ $target }}">{{ __('feedback-board::feedback-board.outcomes.save') }}</button>
        <button type="button" class="fb-btn fb-btn--sm" wire:click="{{ $close }}">{{ __('feedback-board::feedback-board.outcomes.cancel') }}</button>
        @if ($delete !== null)
            <button type="button" class="fb-btn fb-btn--sm fb-btn--danger" wire:click="{{ $delete }}" @if ($confirm !== null) wire:confirm="{{ $confirm }}" @endif>{{ __('feedback-board::feedback-board.plan.delete') }}</button>
        @endif
        {{ $more ?? '' }}
    </div>
</form>

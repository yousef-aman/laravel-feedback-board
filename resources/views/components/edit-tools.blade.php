{{-- Says that a text was edited, and lets its author do that; see EditsTexts. `text` is its name there, `of` its model. --}}
@props(['text', 'of', 'editable', 'editing', 'closed'])
@if (\YousefAman\FeedbackBoard\Api\ReporterDocuments::editedAt($of) !== null)
    <span class="fb-edited" title="{{ \YousefAman\FeedbackBoard\Support\Time::ago($of->edited_at) }}">{{ __('feedback-board::feedback-board.edit.edited') }}</span>
@endif
@if ($editable && ! in_array($text, $editing, true))
    <button type="button" class="fb-text-btn" wire:key="edit-{{ $text }}" wire:click="editText('{{ $text }}')" wire:loading.attr="disabled" wire:target="editText('{{ $text }}')"
            @if ($closed === $text) x-init="$nextTick(() => document.activeElement === document.body && $el.focus({ preventScroll: true }))" @endif>{{ __('feedback-board::feedback-board.outcomes.edit') }}</button>
@endif

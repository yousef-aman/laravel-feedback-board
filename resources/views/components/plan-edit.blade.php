{{-- Opens the form of `form`, and takes the focus back when that closes. --}}
@props(['form', 'closed'])
<button type="button" wire:click="openPlanForm('{{ $form }}')" wire:key="edit-{{ $form }}" {{ $attributes }}
        @if ($closed === $form) x-init="$nextTick(() => document.activeElement === document.body && $el.focus({ preventScroll: true }))" @endif>{{ $slot }}</button>

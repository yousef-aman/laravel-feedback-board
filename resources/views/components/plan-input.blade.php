{{-- The text of a plan-form. It opens with the cursor behind what is there. --}}
@props(['label', 'value' => '', 'max'])
<input name="text" class="fb-input" aria-label="{{ $label }}" value="{{ $value }}" required maxlength="{{ $max }}" dir="auto" autocomplete="off"
       x-init="$nextTick(() => { $el.focus(); $el.setSelectionRange($el.value.length, $el.value.length); })" {{ $attributes }}>

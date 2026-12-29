<div class="fb-edit" x-data="{ @include('feedback-board::partials.upload-queue') }"
     x-on:feedback-refused="@include('feedback-board::partials.wrong-field')">
    <form wire:submit="save" class="fb-edit">
        @if ($comment === null)
            <label class="fb-sr-only" for="{{ $uid }}-title">{{ __('feedback-board::feedback-board.form.title') }}</label>
            <input type="text" id="{{ $uid }}-title" class="fb-input" wire:model="title" maxlength="255" aria-required="true" dir="auto" @error('title') aria-invalid="true" aria-describedby="{{ $uid }}-title-error" @enderror>
            @error('title') <span id="{{ $uid }}-title-error" class="fb-error">{{ $message }}</span> @enderror
        @endif
        <label class="fb-sr-only" for="{{ $uid }}-body">{{ __('feedback-board::feedback-board.'.($comment === null ? 'item.description' : 'outcomes.edit')) }}</label>
        <x-feedback-board::text-field :id="$uid.'-body'" model="body" format="bodyFormat" rows="5" :images="$images" :takes-files="$canAttach" :pick-images="$canAttach" focus
            :aria-invalid="$errors->has('body') ? 'true' : null" :aria-describedby="$errors->has('body') ? $uid.'-body-error' : null" />
        @error('body') <span id="{{ $uid }}-body-error" class="fb-error">{{ $message }}</span> @enderror
        @include('feedback-board::partials.pending-images')
        <p class="fb-hint" x-show="uploading > 0" x-cloak>{{ __('feedback-board::feedback-board.form.uploading') }} <span x-text="progress + '%'"></span></p>
        @include('feedback-board::partials.upload-errors')
        @if ($imagesFailed)
            <span class="fb-error" role="alert">{{ __('feedback-board::feedback-board.composer.images_failed') }}</span>
        @endif
        @error('edit') <span class="fb-error" role="alert">{{ $message }}</span> @enderror
        @include('feedback-board::partials.session-ended')
        <div class="fb-actions">
            <button type="submit" class="fb-btn fb-btn--primary fb-btn--sm" x-init="@include('feedback-board::partials.focus-back')" x-bind:disabled="uploading > 0" wire:loading.attr="disabled" wire:target="save">{{ __('feedback-board::feedback-board.outcomes.save') }}</button>
            <button type="button" class="fb-btn fb-btn--sm" wire:click="$parent.stopEditing('{{ $text }}')" wire:loading.attr="disabled" wire:target="save">{{ __('feedback-board::feedback-board.outcomes.cancel') }}</button>
        </div>
    </form>
</div>

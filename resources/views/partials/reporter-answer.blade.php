@if ($answerResult === 'late')
    <p class="fb-notice fb-notice--warning" wire:key="answer-late" role="status" tabindex="-1" x-init="$nextTick(() => $el.focus())">{{ __('feedback-board::feedback-board.answer.late') }}</p>
@endif

@if ($asking)
    {{-- x-show reveals an element one animation frame later, after $nextTick: focus waits for that frame. --}}
    <section class="fb-panel fb-section" wire:key="answer-{{ $askedAt }}" aria-labelledby="{{ $uid }}-question"
             x-data="{
                writing: false,
                focusOn(ref) { this.$nextTick(() => requestAnimationFrame(() => this.$refs[ref].focus())) },
                write() { this.writing = true; this.focusOn('note') },
                cancel() { this.writing = false; this.$wire.note = ''; this.focusOn('notYet') },
             }">
        <h3 id="{{ $uid }}-question" class="fb-section-title fb-question">{{ __('feedback-board::feedback-board.answer.question') }}</h3>
        <div class="fb-actions" x-show="! writing">
            <button type="button" class="fb-btn fb-btn--primary" wire:click="confirmFixed" wire:loading.attr="disabled" wire:target="confirmFixed,notYet">{{ __('feedback-board::feedback-board.answer.yes') }}</button>
            <button type="button" class="fb-btn" x-ref="notYet" x-on:click="write()" wire:loading.attr="disabled" wire:target="confirmFixed,notYet">{{ __('feedback-board::feedback-board.answer.not_yet') }}</button>
        </div>
        <form class="fb-field" wire:submit="notYet" x-show="writing" x-cloak>
            <label class="fb-label" for="{{ $uid }}-note">{{ __('feedback-board::feedback-board.answer.note') }}</label>
            <textarea id="{{ $uid }}-note" class="fb-textarea" x-ref="note" wire:model="note" rows="3" dir="auto"></textarea>
            @error('note') <span class="fb-error">{{ $message }}</span> @enderror
            <div class="fb-actions">
                <button type="submit" class="fb-btn fb-btn--primary" wire:loading.attr="disabled" wire:target="confirmFixed,notYet">{{ __('feedback-board::feedback-board.composer.send') }}</button>
                <button type="button" class="fb-btn" x-on:click="cancel()" wire:loading.attr="disabled" wire:target="confirmFixed,notYet">{{ __('feedback-board::feedback-board.form.cancel') }}</button>
            </div>
        </form>
    </section>
@elseif ($item->reporterAnswer() === \YousefAman\FeedbackBoard\Enums\ReporterAnswer::Fixed)
    <p class="fb-notice" wire:key="answer-thanks" role="status" tabindex="-1" @if ($answerResult === 'fixed') x-init="$nextTick(() => $el.focus())" @endif>{{ __('feedback-board::feedback-board.answer.thanks') }}</p>
@elseif ($answerResult === 'not_fixed' && $item->status->isOpen())
    <p class="fb-notice" wire:key="answer-reopened" role="status" tabindex="-1" x-init="$nextTick(() => $el.focus())">{{ __('feedback-board::feedback-board.answer.reopened') }}</p>
@endif

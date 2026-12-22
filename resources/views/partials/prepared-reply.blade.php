@if ($prepared)
    @php($isApproved = $prepared->state === \YousefAman\FeedbackBoard\Enums\PreparedReplyState::Approved)
    @php($confirm = __('feedback-board::feedback-board.outcomes.send_confirm', ['outcome' => $prepared->outcome->label()]))
    <section class="fb-panel fb-section" wire:key="prepared-{{ $prepared->id }}">
        <p>
            <strong>{{ __('feedback-board::feedback-board.outcomes.ready') }}</strong>
            · <span class="fb-muted">{{ $isApproved ? __('feedback-board::feedback-board.outcomes.waiting') : __('feedback-board::feedback-board.outcomes.not_reviewed') }}</span>
            <span class="fb-badge fb-badge--{{ $prepared->outcome->color() }}">{{ $prepared->outcome->label() }}</span>
        </p>
        <p class="fb-hint">
            {{ __('feedback-board::feedback-board.outcomes.written_by', ['name' => $preparedAuthor, 'key' => $prepared->agent_key_name]) }}
            @if ($isApproved && $preparedApprover !== null)
                · {{ __('feedback-board::feedback-board.outcomes.approved_by', ['name' => $preparedApprover]) }}
            @endif
        </p>

        @if ($editingPrepared)
            <label class="fb-sr-only" for="{{ $uid }}-prepared">{{ __('feedback-board::feedback-board.outcomes.edit') }}</label>
            <textarea id="{{ $uid }}-prepared" class="fb-textarea" wire:model="preparedBody" rows="5" dir="auto"></textarea>
            @error('preparedBody') <span class="fb-error">{{ $message }}</span> @enderror
            <div class="fb-actions">
                <button type="button" class="fb-btn fb-btn--primary fb-btn--sm" wire:click="savePrepared">{{ __('feedback-board::feedback-board.outcomes.save') }}</button>
                <button type="button" class="fb-btn fb-btn--sm" wire:click="cancelPreparedEdit">{{ __('feedback-board::feedback-board.outcomes.cancel') }}</button>
            </div>
        @else
            <p class="fb-prose" dir="auto">{{ $prepared->body }}</p>
            @if ($prepared->hasImage())
                <img src="{{ route('feedback-board.prepared-replies.image', ['preparedReply' => $prepared, 'v' => substr(sha1((string) $prepared->image_path), 0, 12)]) }}" alt="{{ __('feedback-board::feedback-board.outcomes.image_alt') }}" loading="lazy" style="max-width:12rem;max-height:9rem;border-radius:.375rem">
            @endif
            <div class="fb-actions">
                @if ($isApproved)
                    <button type="button" class="fb-btn fb-btn--primary fb-btn--sm" wire:click="sendPrepared" wire:confirm="{{ $confirm }}">{{ __('feedback-board::feedback-board.outcomes.live_send') }}</button>
                @else
                    <button type="button" class="fb-btn fb-btn--primary fb-btn--sm" wire:click="sendPrepared" wire:confirm="{{ $confirm }}">{{ __('feedback-board::feedback-board.outcomes.send_now') }}</button>
                    @if ($prepared->outcome === \YousefAman\FeedbackBoard\Enums\FeedbackStatus::Resolved)
                        <button type="button" class="fb-btn fb-btn--sm" wire:click="approvePrepared">{{ __('feedback-board::feedback-board.outcomes.approve') }}</button>
                    @endif
                @endif
                <button type="button" class="fb-btn fb-btn--sm" wire:click="editPrepared">{{ __('feedback-board::feedback-board.outcomes.edit') }}</button>
                <button type="button" class="fb-btn fb-btn--sm" wire:click="discardPrepared" wire:confirm="{{ __('feedback-board::feedback-board.outcomes.discard_confirm') }}">{{ __('feedback-board::feedback-board.outcomes.discard') }}</button>
            </div>
        @endif
    </section>
@endif
@error('prepared') <p class="fb-notice fb-notice--warning">{{ $message }}</p> @enderror

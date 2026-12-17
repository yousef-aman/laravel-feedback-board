@php($t = fn (string $key, array $replace = []) => __('feedback-board::feedback-board.agents.'.$key, $replace))
<div class="fb-scope" data-fb-theme="{{ \YousefAman\FeedbackBoard\Support\Ui::theme() }}" dir="{{ __('feedback-board::feedback-board.dir') }}">
    @if ($allowed)
        <button type="button" class="fb-btn fb-btn--sm" wire:click="open">{{ $t('connect') }}</button>

        @if ($open)
            <div class="fb-dialog" x-data x-on:keydown.escape.window="$wire.close()">
                <div class="fb-dialog__backdrop" wire:click="close"></div>
                <div class="fb-dialog__panel fb-agents__panel" role="dialog" aria-modal="true" aria-labelledby="agent-keys-title" x-trap.noscroll="true">
                    <h2 id="agent-keys-title" class="fb-label">{{ $t('title') }}</h2>

                    <form class="fb-field" wire:submit="create">
                        <label class="fb-label" for="agent-key-name">{{ $t('name') }}</label>
                        <input type="text" id="agent-key-name" class="fb-input" wire:model="name" maxlength="60" aria-required="true" dir="auto" autocomplete="off" />
                        @error('name') <span class="fb-error">{{ $message }}</span> @enderror
                        <div><button type="submit" class="fb-btn fb-btn--sm">{{ $t('create') }}</button></div>
                    </form>

                    @if ($plain !== null)
                        <div class="fb-field">
                            <span class="fb-label">{{ $t('key') }}</span>
                            <div x-data="{ copied: false, copy() { const el = this.$refs.text; const done = () => { this.copied = true; setTimeout(() => this.copied = false, 2000); }; const pick = () => { const r = document.createRange(); r.selectNodeContents(el); const s = window.getSelection(); s.removeAllRanges(); s.addRange(r); }; navigator.clipboard ? navigator.clipboard.writeText(el.textContent.trim()).then(done, pick) : pick(); } }">
                                <pre class="fb-agents__code" dir="ltr" x-ref="text">{{ $plain }}</pre>
                                <button type="button" class="fb-btn fb-btn--sm" x-on:click="copy()"><span x-show="!copied">{{ $t('copy') }}</span><span x-show="copied" x-cloak>{{ $t('copied') }}</span></button>
                            </div>
                        </div>

                        <div class="fb-field">
                            <span class="fb-label">{{ $t('claude') }}</span>
                            <div x-data="{ copied: false, copy() { const el = this.$refs.text; const done = () => { this.copied = true; setTimeout(() => this.copied = false, 2000); }; const pick = () => { const r = document.createRange(); r.selectNodeContents(el); const s = window.getSelection(); s.removeAllRanges(); s.addRange(r); }; navigator.clipboard ? navigator.clipboard.writeText(el.textContent.trim()).then(done, pick) : pick(); } }">
                                <pre class="fb-agents__code" dir="ltr" x-ref="text"><code>{{ $command }}</code></pre>
                                <button type="button" class="fb-btn fb-btn--sm" x-on:click="copy()"><span x-show="!copied">{{ $t('copy') }}</span><span x-show="copied" x-cloak>{{ $t('copied') }}</span></button>
                            </div>
                        </div>

                        <div class="fb-field">
                            <span class="fb-label">{{ $t('json') }}</span>
                            <div x-data="{ copied: false, copy() { const el = this.$refs.text; const done = () => { this.copied = true; setTimeout(() => this.copied = false, 2000); }; const pick = () => { const r = document.createRange(); r.selectNodeContents(el); const s = window.getSelection(); s.removeAllRanges(); s.addRange(r); }; navigator.clipboard ? navigator.clipboard.writeText(el.textContent.trim()).then(done, pick) : pick(); } }">
                                <pre class="fb-agents__code" dir="ltr" x-ref="text"><code>{{ $json }}</code></pre>
                                <button type="button" class="fb-btn fb-btn--sm" x-on:click="copy()"><span x-show="!copied">{{ $t('copy') }}</span><span x-show="copied" x-cloak>{{ $t('copied') }}</span></button>
                            </div>
                        </div>
                    @endif

                    <div class="fb-field">
                        <span class="fb-label">{{ $t('keys') }}</span>
                        @forelse ($keys as $key)
                            <ul class="fb-agents__keys">
                                <li class="fb-agents__key" wire:key="agent-key-{{ $key->id }}">
                                    <span dir="auto">{{ $key->name }}</span>
                                    <span class="fb-muted">
                                        <time datetime="{{ $key->created_at->toIso8601String() }}" title="{{ $key->created_at->toIso8601String() }}">{{ \YousefAman\FeedbackBoard\Support\Time::ago($key->created_at) }}</time>
                                        ·
                                        @if ($key->last_used_at)
                                            {{ $t('used', ['time' => \YousefAman\FeedbackBoard\Support\Time::ago($key->last_used_at)]) }}
                                        @else
                                            {{ $t('never_used') }}
                                        @endif
                                    </span>
                                    <button type="button" class="fb-btn fb-btn--sm" wire:click="revoke({{ $key->id }})" wire:confirm="{{ $t('revoke_confirm') }}">{{ $t('revoke') }}</button>
                                </li>
                            </ul>
                        @empty
                            <p class="fb-muted">{{ $t('none') }}</p>
                        @endforelse
                    </div>

                    <div><button type="button" class="fb-btn fb-btn--sm" wire:click="close">{{ $t('close') }}</button></div>
                </div>
            </div>
        @endif
    @endif
</div>

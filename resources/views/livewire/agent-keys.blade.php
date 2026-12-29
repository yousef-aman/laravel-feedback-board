@php($t = fn (string $key, array $replace = []) => __('feedback-board::feedback-board.agents.'.$key, $replace))
<div class="fb-scope" data-fb-theme="{{ \YousefAman\FeedbackBoard\Support\Ui::theme() }}" dir="{{ __('feedback-board::feedback-board.dir') }}">
    @if ($allowed)
        <button type="button" class="fb-btn fb-btn--sm" wire:click="open">{{ $t('connect') }}</button>
        @include('feedback-board::partials.session-ended')

        @if ($showing)
            <div class="fb-dialog" x-data x-on:keydown.escape.window="$wire.close().catch(() => {})">
                <div class="fb-dialog__backdrop" wire:click="close"></div>
                <div class="fb-dialog__panel fb-agents__panel" role="dialog" aria-modal="true" aria-labelledby="agent-keys-title" x-trap.noscroll="true">
                    <div class="fb-agents__head">
                        <h2 id="agent-keys-title" class="fb-slide-over__title">{{ $t('title') }}</h2>
                    </div>

                    <div class="fb-agents__body">
                        <form class="fb-agents__form" wire:submit="create">
                            <div class="fb-field">
                                <label class="fb-label" for="agent-key-name">{{ $t('name') }}</label>
                                <input type="text" id="agent-key-name" class="fb-input" wire:model="name" maxlength="60" aria-required="true" dir="auto" autocomplete="off" />
                                @error('name') <span class="fb-error">{{ $message }}</span> @enderror
                            </div>
                            @if (\YousefAman\FeedbackBoard\Mcp\AgentAccess::outcomesOn())
                                <fieldset class="fb-field fb-fieldset">
                                    <legend class="fb-label fb-legend">{{ $t('level') }}</legend>
                                    <div class="fb-agents__levels">
                                        @foreach ($levels as $option)
                                            <label class="fb-type">
                                                <input type="radio" class="fb-type__input" wire:model="level" value="{{ $option->value }}" />
                                                <span class="fb-type__card">
                                                    <span class="fb-type-icon fb-type-icon--sm fb-type-icon--other" aria-hidden="true"><x-feedback-board::icon :name="$option->icon()" /></span>
                                                    <span class="fb-type__text">
                                                        <span class="fb-type__label">{{ $option->label() }}</span>
                                                        <span class="fb-type__hint">{{ $t('level_'.$option->value.'_hint') }}</span>
                                                    </span>
                                                </span>
                                            </label>
                                        @endforeach
                                    </div>
                                    @error('level') <span class="fb-error">{{ $message }}</span> @enderror
                                </fieldset>
                            @endif
                            <div><button type="submit" class="fb-btn fb-btn--primary">{{ $t('create') }}</button></div>
                            @include('feedback-board::partials.session-ended')
                        </form>

                        @if ($plain !== null)
                            <div class="fb-agents__made" wire:key="agent-key-made-{{ $keys->first()?->id }}" x-init="$el.scrollIntoView({ block: 'nearest' })">
                                <div class="fb-field">
                                    <span class="fb-label">{{ $t('key') }}</span>
                                    <x-feedback-board::copy-block :text="$plain" />
                                </div>

                                <div class="fb-field">
                                    <span class="fb-label">{{ $t('claude') }}</span>
                                    <x-feedback-board::copy-block :text="$command" code />
                                </div>

                                <div class="fb-field">
                                    <span class="fb-label">{{ $t('json') }}</span>
                                    <x-feedback-board::copy-block :text="$json" code />
                                </div>
                            </div>
                        @endif

                        <div class="fb-agents__own">
                            <h3 class="fb-label">{{ $t('keys') }}</h3>
                            @if ($keys->isNotEmpty())
                                <ul class="fb-agents__keys">
                                    @foreach ($keys as $key)
                                    <li class="fb-agents__key" wire:key="agent-key-{{ $key->id }}">
                                        <div class="fb-agents__about">
                                            <span class="fb-agents__name" dir="auto">{{ $key->name }}</span>
                                            @if (\YousefAman\FeedbackBoard\Mcp\AgentAccess::outcomesOn())
                                                <span class="fb-badge">{{ $key->agentLevel()->label() }}</span>
                                            @endif
                                            <span class="fb-agents__times">
                                                <time datetime="{{ $key->created_at->toIso8601String() }}" title="{{ $key->created_at->toIso8601String() }}">{{ \YousefAman\FeedbackBoard\Support\Time::ago($key->created_at) }}</time>
                                                ·
                                                @if ($key->last_used_at)
                                                    {{ $t('used', ['time' => \YousefAman\FeedbackBoard\Support\Time::ago($key->last_used_at)]) }}
                                                @else
                                                    {{ $t('never_used') }}
                                                @endif
                                            </span>
                                        </div>
                                        <button type="button" class="fb-btn fb-btn--sm" wire:click="revoke({{ $key->id }})" wire:confirm="{{ $t('revoke_confirm') }}">{{ $t('revoke') }}</button>
                                    </li>
                                    @endforeach
                                </ul>
                            @else
                                <p class="fb-muted">{{ $t('none') }}</p>
                            @endif
                        </div>
                    </div>

                    {{-- Last, so the dialog opens with the focus on the name; it is drawn in the head. --}}
                    <button type="button" class="fb-icon-btn fb-agents__close" wire:click="close"><x-feedback-board::icon name="x-mark" /><span class="fb-sr-only">{{ $t('close') }}</span></button>
                </div>
            </div>
        @endif
    @endif
</div>

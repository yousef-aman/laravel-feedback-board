@php($t = fn (string $key, array $replace = []) => __('feedback-board::feedback-board.agents.'.$key, $replace))
<div class="fb-scope" data-fb-theme="{{ \YousefAman\FeedbackBoard\Support\Ui::theme() }}" dir="{{ __('feedback-board::feedback-board.dir') }}">
    @if ($allowed)
        <button type="button" class="fb-btn fb-btn--sm" wire:click="open">{{ $t('connect') }}</button>
        @include('feedback-board::partials.session-ended')

        @if ($showing)
            <div class="fb-dialog" x-data x-on:keydown.escape.window="$wire.close()">
                <div class="fb-dialog__backdrop" wire:click="close"></div>
                <div class="fb-dialog__panel fb-agents__panel" role="dialog" aria-modal="true" aria-labelledby="agent-keys-title" x-trap.noscroll="true">
                    <h2 id="agent-keys-title" class="fb-label">{{ $t('title') }}</h2>

                    <form class="fb-field" wire:submit="create">
                        <label class="fb-label" for="agent-key-name">{{ $t('name') }}</label>
                        <input type="text" id="agent-key-name" class="fb-input" wire:model="name" maxlength="60" aria-required="true" dir="auto" autocomplete="off" />
                        @error('name') <span class="fb-error">{{ $message }}</span> @enderror
                        @if (\YousefAman\FeedbackBoard\Mcp\AgentAccess::outcomesOn())
                            <fieldset class="fb-field fb-fieldset">
                                <legend class="fb-label">{{ $t('level') }}</legend>
                                @foreach ($levels as $option)
                                    <label class="fb-agents__level">
                                        <input type="radio" wire:model="level" value="{{ $option->value }}" />
                                        <span>{{ $option->label() }}</span>
                                        <span class="fb-muted">{{ $t('level_'.$option->value.'_hint') }}</span>
                                    </label>
                                @endforeach
                                @error('level') <span class="fb-error">{{ $message }}</span> @enderror
                            </fieldset>
                        @endif
                        <div><button type="submit" class="fb-btn fb-btn--sm">{{ $t('create') }}</button></div>
                        @include('feedback-board::partials.session-ended')
                    </form>

                    @if ($plain !== null)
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
                    @endif

                    <div class="fb-field">
                        <span class="fb-label">{{ $t('keys') }}</span>
                        @if ($keys->isNotEmpty())
                            <ul class="fb-agents__keys">
                                @foreach ($keys as $key)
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
                                        @if (\YousefAman\FeedbackBoard\Mcp\AgentAccess::outcomesOn())
                                            · {{ $key->agentLevel()->label() }}
                                        @endif
                                    </span>
                                    <button type="button" class="fb-btn fb-btn--sm" wire:click="revoke({{ $key->id }})" wire:confirm="{{ $t('revoke_confirm') }}">{{ $t('revoke') }}</button>
                                </li>
                                @endforeach
                            </ul>
                        @else
                            <p class="fb-muted">{{ $t('none') }}</p>
                        @endif
                    </div>

                    <div><button type="button" class="fb-btn fb-btn--sm" wire:click="close">{{ $t('close') }}</button></div>
                </div>
            </div>
        @endif
    @endif
</div>

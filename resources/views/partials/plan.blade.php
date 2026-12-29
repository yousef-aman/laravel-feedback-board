{{-- When the work is due, who else is on it, and its labels. Each opens in place, below the properties, to be changed. --}}
@foreach (['due', 'members', 'labels'] as $part)
    @php($isOpen = $planOpen === $part)
    <div class="fb-prop">
        <span id="{{ $uid }}-{{ $part }}" class="fb-prop__label">{{ __('feedback-board::feedback-board.plan.'.$part) }}</span>
        <div class="fb-prop__who">
            @if (blank($plan[$part === 'due' ? 'due_on' : $part]))
                <span class="fb-muted">{{ __('feedback-board::feedback-board.plan.none') }}</span>
            @elseif ($part === 'due')
                <x-feedback-board::due :item="$item" />
            @elseif ($part === 'members')
                @foreach ($plan['members'] as $member)
                    <span class="fb-member"><x-feedback-board::avatar :name="$member['name']" /><bdi>{{ $member['name'] }}</bdi></span>
                @endforeach
            @else
                @foreach ($planLabels as $label)
                    @if (in_array($label['id'], $plan['labels'], true))
                        <x-feedback-board::tag :label="$label" />
                    @endif
                @endforeach
            @endif
            {{-- A new element each time it closes, so x-init runs and takes the focus back. --}}
            <button type="button" id="{{ $uid }}-{{ $part }}-edit" class="fb-btn fb-btn--sm" wire:key="plan-{{ $part }}-{{ $isOpen ? 'open' : 'closed' }}" wire:click="openPlan('{{ $part }}')"
                    aria-labelledby="{{ $uid }}-{{ $part }}-edit {{ $uid }}-{{ $part }}" aria-expanded="{{ $isOpen ? 'true' : 'false' }}" @if ($isOpen) aria-controls="{{ $uid }}-plan" @endif
                    @if ($planClosed === $part && ! $isOpen) x-init="$nextTick(() => document.activeElement === document.body && $el.focus({ preventScroll: true }))" @endif>{{ __('feedback-board::feedback-board.outcomes.edit') }}</button>
        </div>
    </div>
@endforeach

@if ($planOpen !== null)
    <div id="{{ $uid }}-plan" class="fb-plan" wire:key="plan-{{ $planOpen }}" role="group" aria-labelledby="{{ $uid }}-{{ $planOpen }}" x-data x-on:keydown.escape.stop="$wire.openPlan('{{ $planOpen }}').catch(() => {})"
         x-init="$nextTick(() => $el.querySelector('input, button').focus())">
        @if ($planOpen === 'due')
            <x-feedback-board::plan-form save="$wire.saveDue($el.elements.day.value)" target="saveDue" close="openPlan('due')">
                <input type="date" name="day" class="fb-input" aria-label="{{ __('feedback-board::feedback-board.plan.due') }}" value="{{ $plan['due_on'] }}" min="2000-01-01" required>
                @if ($plan['due_on'] !== null)
                    <x-slot:more><button type="button" class="fb-btn fb-btn--sm" wire:click="saveDue('')">{{ __('feedback-board::feedback-board.plan.remove_date') }}</button></x-slot:more>
                @endif
            </x-feedback-board::plan-form>
        @elseif ($planOpen === 'members')
            <ul class="fb-choices">
                @foreach ($planPeople as $person)
                    <li class="fb-choice" wire:key="member-{{ $person['key'] }}">
                        <label class="fb-check">
                            <input type="checkbox" x-bind:checked="{{ in_array($person, $plan['members'], true) ? 'true' : 'false' }}" @checked(in_array($person, $plan['members'], true)) x-on:change="$wire.putMember({{ \Illuminate\Support\Js::from($person['key']) }}, $el.checked).catch(() => {})">
                            <x-feedback-board::avatar :name="$person['name']" />
                            <bdi>{{ $person['name'] }}</bdi>
                        </label>
                    </li>
                @endforeach
            </ul>
            @if ($planAlone)
                <p class="fb-hint">{{ __('feedback-board::feedback-board.plan.only_you') }}</p>
            @endif
        @else
            @if ($planLabels !== [])
                <ul class="fb-choices">
                    @foreach ($planLabels as $label)
                        @if ($planForm === 'label-'.$label['id'])
                            <li wire:key="label-form-{{ $label['id'] }}">@include('feedback-board::partials.plan-label-form')</li>
                        @else
                            <li class="fb-choice" wire:key="label-{{ $label['id'] }}">
                                <label class="fb-check" id="{{ $uid }}-label-{{ $label['id'] }}">
                                    <input type="checkbox" x-bind:checked="{{ in_array($label['id'], $plan['labels'], true) ? 'true' : 'false' }}" @checked(in_array($label['id'], $plan['labels'], true)) x-on:change="$wire.putLabel({{ $label['id'] }}, $el.checked).catch(() => {})">
                                    <x-feedback-board::tag :label="$label" />
                                </label>
                                <x-feedback-board::plan-edit class="fb-pencil" :form="'label-'.$label['id']" :closed="$planClosed" aria-describedby="{{ $uid }}-label-{{ $label['id'] }}"><x-feedback-board::icon name="pencil" /><span class="fb-sr-only">{{ __('feedback-board::feedback-board.outcomes.edit') }}</span></x-feedback-board::plan-edit>
                            </li>
                        @endif
                    @endforeach
                </ul>
            @endif
            @if ($planForm === 'label-new')
                <div wire:key="label-form-new">@include('feedback-board::partials.plan-label-form', ['label' => null])</div>
            @else
                <div wire:key="label-new">
                    <x-feedback-board::plan-edit class="fb-btn fb-btn--sm" form="label-new" :closed="$planClosed"><x-feedback-board::icon name="plus" />{{ __('feedback-board::feedback-board.plan.new_label') }}</x-feedback-board::plan-edit>
                </div>
            @endif
        @endif
        @error('plan') <p class="fb-notice fb-notice--warning" role="alert">{{ $message }}</p> @enderror
        @if ($planOpen !== 'due')
            <div class="fb-actions">
                <button type="button" class="fb-btn fb-btn--sm" wire:click="openPlan('{{ $planOpen }}')">{{ __('feedback-board::feedback-board.close') }}</button>
            </div>
        @endif
    </div>
@endif

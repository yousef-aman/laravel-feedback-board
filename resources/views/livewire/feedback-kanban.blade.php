<div class="fb-scope fb-kanban" data-fb-theme="{{ \YousefAman\FeedbackBoard\Support\Ui::theme() }}" dir="{{ __('feedback-board::feedback-board.dir') }}"
     x-data x-on:dragover.prevent="">
    @include('feedback-board::partials.assets')

    <div class="fb-kanban__bar">
        <div class="fb-filters" role="group" aria-label="{{ __('feedback-board::feedback-board.kanban.filter_label') }}">
            @foreach ($filters as $filter)
                <button type="button" @class(['fb-filter', 'fb-tint' => $filter['active']]) aria-pressed="{{ $filter['active'] ? 'true' : 'false' }}" wire:click="filterType('{{ $filter['value'] }}')">
                    @if ($filter['type'])
                        <x-feedback-board::icon :name="$filter['type']->icon()" />
                    @endif
                    {{ $filter['label'] }}
                    <span class="fb-count">{{ $filter['count'] }}</span>
                </button>
            @endforeach
        </div>
        @if ($labels !== [])
            <select class="fb-select fb-kanban__label" aria-label="{{ __('feedback-board::feedback-board.plan.filter_label') }}" wire:change="filterLabel($event.target.value)">
                <option value="" @selected($label === null)>{{ __('feedback-board::feedback-board.plan.all_labels') }}</option>
                @foreach ($labels as $id => $one)
                    <option value="{{ $id }}" @selected($label === $id)>{{ $one['name'] }}</option>
                @endforeach
            </select>
        @endif
        @if (\YousefAman\FeedbackBoard\Mcp\AgentAccess::available())
            @livewire('feedback-board::agent-keys')
        @endif
    </div>

    @if ($numbers)
        @include('feedback-board::partials.board-numbers')
    @endif

    @error('move') <p class="fb-notice fb-notice--warning" role="alert">{{ $message }}</p> @enderror
    @include('feedback-board::partials.session-ended', ['class' => 'fb-notice fb-notice--warning'])

    {{-- The card moves at once and is dimmed until the board is drawn again. Between two columns, and below a short one, the nearest column counts. --}}
    <div class="fb-kanban__columns"
         x-data="{
             card: null,
             gap: null,
             columnAt(event) {
                 const beside = (column) => { const { left, right } = column.getBoundingClientRect(); return Math.max(left - event.clientX, event.clientX - right); };
                 return event.target.closest?.('[data-status]') ?? [...this.$root.children].reduce((best, column) => beside(column) < beside(best) ? column : best);
             },
             pick(event) {
                 const card = event.target.closest?.('.fb-card');
                 if (! card) return;
                 event.dataTransfer.effectAllowed = 'move';
                 event.dataTransfer.setData('id', card.dataset.report);
                 event.dataTransfer.setData('shown', this.shown(card));
                 this.card = card;
             },
             {{-- A change of a resolved card may still be on its way: what was seen is the resolved one. --}}
             shown(card) { return card.dataset.shown === 'resolved' ? 'resolved' : card.closest('[data-status]').dataset.status; },
             over(event) {
                 if (! event.dataTransfer.types.includes('id')) return;
                 if (! this.gap) {
                     this.gap = Object.assign(document.createElement('div'), { className: 'fb-card-gap' });
                     if (this.card) this.gap.style.blockSize = this.card.offsetHeight + 'px';
                 }
                 const body = this.columnAt(event).querySelector('.fb-col__body');
                 const next = [...body.querySelectorAll('.fb-card')].find((card) => {
                     const { top, height } = card.getBoundingClientRect();
                     return card !== this.card && event.clientY < top + height / 2;
                 }) ?? body.querySelector('.fb-col__empty');
                 if (this.gap.parentElement !== body || this.gap.nextElementSibling !== next) body.insertBefore(this.gap, next);
                 this.card?.classList.add('fb-card--away');
                 this.$root.classList.add('fb-kanban__columns--dropping');
             },
             leave(event) {
                 const { left, right, top, bottom } = this.$root.getBoundingClientRect();
                 if (event.clientX < left || event.clientX > right || event.clientY < top || event.clientY > bottom) this.back();
             },
             back() {
                 this.gap?.remove();
                 this.gap = null;
                 this.card?.classList.remove('fb-card--away');
                 this.$root.classList.remove('fb-kanban__columns--dropping');
             },
             drop(event) {
                 const id = event.dataTransfer.getData('id');
                 if (! id) return;
                 this.over(event);
                 const { card, gap } = this;
                 const same = card && gap.previousElementSibling === card;
                 const from = card?.closest('[data-status]').dataset.status;
                 if (card && ! same) gap.after(card);
                 if (! same) this.save(card ?? gap, id, event.dataTransfer.getData('shown') || null, from);
                 this.back();
                 this.card = null;
             },
             save(place, id, shown, from) {
                 const to = place.closest('[data-status]').dataset.status;
                 const beside = (side) => { let card = place[side]; while (card && ! card.dataset.report) card = card[side]; return card ? Number(card.dataset.report) : null; };
                 {{-- With a place, the server takes the same status twice for a card that only changes its place. --}}
                 const kept = shown === to && from !== to;
                 if (place.dataset.report) place.classList.add('fb-card--dragging');
                 return $wire.moveTo(id, to, shown, ...(kept ? [] : [beside('previousElementSibling'), beside('nextElementSibling')])).catch(() => {});
             },
             async step(event, by) {
                 const card = event.target.closest('.fb-card');
                 const cards = [...(card?.parentElement.querySelectorAll('.fb-card') ?? [])];
                 const next = cards[cards.indexOf(card) + by];
                 if (event.repeat || ! next) return;
                 const status = card.closest('[data-status]').dataset.status;
                 next[by < 0 ? 'before' : 'after'](card);
                 card.focus();
                 await this.save(card, card.dataset.report, this.shown(card), status);
                 {{-- The board is drawn again after the answer, and the browser drops the focus of an element that moves. --}}
                 setTimeout(() => document.activeElement === document.body && card.focus());
             },
         }"
         x-on:dragstart="pick($event)"
         x-on:dragenter.prevent="over($event)"
         x-on:dragover.prevent="over($event)"
         x-on:dragleave="leave($event)"
         x-on:drop.prevent="drop($event)"
         x-on:dragend="back(); card = null"
         x-on:keydown.alt.up.prevent="step($event, -1)"
         x-on:keydown.alt.down.prevent="step($event, 1)">
        @foreach ($columns as $status => $items)
            @php($columnStatus = \YousefAman\FeedbackBoard\Enums\FeedbackStatus::from($status))
            <section class="fb-col" data-status="{{ $status }}" wire:key="col-{{ $status }}">
                <header class="fb-col__header">
                    <span class="fb-dot fb-dot--{{ $columnStatus->color() }}" aria-hidden="true"></span>
                    <h3 class="fb-col__title">{{ $columnStatus->label() }}</h3>
                    <span class="fb-col__count">{{ count($items) }}</span>
                </header>
                <div class="fb-col__body">
                    @forelse ($items as $item)
                        @php([$card, $plan] = [$cards[$item->id], $plans[$item->id]])
                        <div class="fb-card" wire:key="k-{{ $item->id }}" data-report="{{ $item->id }}" data-shown="{{ $status }}"
                             role="button" tabindex="0" aria-keyshortcuts="Alt+ArrowUp Alt+ArrowDown"
                             wire:click="open({{ $item->id }})"
                             x-on:keydown.enter.prevent="$wire.open({{ $item->id }}).catch(() => {})"
                             x-on:keydown.space.prevent="$wire.open({{ $item->id }}).catch(() => {})"
                             draggable="true">
                            @if ($card['news']['new'] ?? false)
                                <span class="fb-card__news fb-card__news--new"><span aria-hidden="true">{{ __('feedback-board::feedback-board.kanban.new') }}</span><span class="fb-sr-only">{{ __('feedback-board::feedback-board.kanban.new_report') }}</span></span>
                            @elseif (($card['news']['unread'] ?? 0) > 0)
                                <span class="fb-card__news"><x-feedback-board::icon name="bell" /><span aria-hidden="true">{{ $card['news']['unread'] >= 100 ? '99+' : $card['news']['unread'] }}</span><span class="fb-sr-only">{{ __('feedback-board::feedback-board.kanban.unread', ['count' => $card['news']['unread']]) }}</span></span>
                            @endif
                            @if ($card['cover'])
                                {{-- Decorative (the title follows). A broken image is removed; x-init also catches one that failed before Alpine started. --}}
                                <img class="fb-card__cover" src="{{ $card['cover']->url() }}" alt="" loading="lazy" decoding="async" draggable="false"
                                     x-init="$el.complete && $el.naturalWidth === 0 && $el.remove()" x-on:error="$el.remove()">
                            @endif
                            <div class="fb-card__body">
                                <div class="fb-card__chips">
                                    @if ($item->priority)
                                        <span class="fb-badge fb-badge--{{ $item->priority->color() }} fb-card__prio">{{ $item->priority->label() }}</span>
                                    @endif
                                    <span class="fb-card__type"><x-feedback-board::icon :name="$item->type->icon()" />{{ $item->type->label() }}</span>
                                    @if ($card['answer'])
                                        <span class="fb-badge fb-badge--{{ $card['answer']->color() }} fb-card__prio">{{ $card['answer']->label() }}</span>
                                    @endif
                                    @if ($item->has_prepared_reply ?? false)
                                        <span class="fb-badge fb-badge--info fb-card__prio">{{ __('feedback-board::feedback-board.outcomes.ready') }}</span>
                                    @endif
                                </div>
                                @if ($plan['labels'] !== [])
                                    <div class="fb-tags">
                                        @foreach ($plan['labels'] as $id)
                                            @isset($labels[$id])
                                                <x-feedback-board::tag :label="$labels[$id]" />
                                            @endisset
                                        @endforeach
                                    </div>
                                @endif
                                <p class="fb-card__title" dir="auto">{{ $item->title }}</p>
                                <div class="fb-card__foot">
                                    <span class="fb-card__ref">#{{ $item->id }}</span>
                                    @if ($plan['due_on'] !== null)
                                        <x-feedback-board::due :item="$item" />
                                    @endif
                                    @if ($plan['tasks'] !== null)
                                        <span @class(['fb-card__stat', 'fb-card__stat--done' => $plan['tasks']['done'] === $plan['tasks']['total']])><x-feedback-board::icon name="check-circle" /><span aria-hidden="true" dir="ltr">{{ $plan['tasks']['done'] }}/{{ $plan['tasks']['total'] }}</span><span class="fb-sr-only">{{ __('feedback-board::feedback-board.plan.progress', $plan['tasks']) }}</span></span>
                                    @endif
                                    @if ($item->replies_count > 0)
                                        <span class="fb-card__stat"><x-feedback-board::icon name="chat-bubble-oval-left-ellipsis" /><span aria-hidden="true">{{ $item->replies_count }}</span><span class="fb-sr-only">{{ __('feedback-board::feedback-board.kanban.comments', ['count' => $item->replies_count]) }}</span></span>
                                    @endif
                                    @if ($item->attachments_count > 0)
                                        <span class="fb-card__stat"><x-feedback-board::icon name="paper-clip" /><span aria-hidden="true">{{ $item->attachments_count }}</span><span class="fb-sr-only">{{ __('feedback-board::feedback-board.kanban.attachments', ['count' => $item->attachments_count]) }}</span></span>
                                    @endif
                                    @if ($item->internal_count > 0)
                                        <span class="fb-card__stat fb-card__stat--internal"><x-feedback-board::icon name="lock-closed" /><span aria-hidden="true">{{ $item->internal_count }}</span><span class="fb-sr-only">{{ __('feedback-board::feedback-board.kanban.internal', ['count' => $item->internal_count]) }}</span></span>
                                    @endif
                                    <span class="fb-card__people">
                                        @if ($card['reporter'] !== null)
                                            <x-feedback-board::avatar :name="$card['reporter']" />
                                            <span class="fb-sr-only">{{ __('feedback-board::feedback-board.kanban.reporter', ['name' => $card['reporter']]) }}</span>
                                        @endif
                                        @if ($card['assignee'] !== null)
                                            <x-feedback-board::avatar :name="$card['assignee']" />
                                            <span class="fb-sr-only">{{ __('feedback-board::feedback-board.kanban.assignee', ['name' => $card['assignee']]) }}</span>
                                        @endif
                                        {{-- Without the assignee, who stands beside them. --}}
                                        @php($members = array_values(array_diff($plan['members'], [$card['assignee']])))
                                        @if ($members !== [])
                                            @foreach (array_slice($members, 0, 3) as $member)
                                                <x-feedback-board::avatar :name="$member" />
                                            @endforeach
                                            @if (count($members) > 3)
                                                <span class="fb-card__more" aria-hidden="true">+{{ count($members) - 3 }}</span>
                                            @endif
                                            <span class="fb-sr-only">{{ __('feedback-board::feedback-board.plan.members') }}: {{ implode(', ', $members) }}</span>
                                        @endif
                                    </span>
                                </div>
                            </div>
                        </div>
                    @empty
                        <p class="fb-col__empty">{{ __('feedback-board::feedback-board.board.empty_column') }}</p>
                    @endforelse
                </div>
            </section>
        @endforeach
    </div>

    @if ($selected)
        <div class="fb-dialog" x-data x-on:keydown.escape.window="$wire.close().catch(() => {})" x-on:fb-overlay-close.stop="$wire.close().catch(() => {})">
            <div class="fb-dialog__backdrop" wire:click="close"></div>
            <div class="fb-dialog__panel" role="dialog" aria-modal="true" aria-labelledby="fb-drawer-title" x-trap.noscroll="true">
                @livewire('feedback-board::feedback-detail', ['item' => $selected], key('detail-'.$selected->id))
            </div>
        </div>
    @endif
</div>

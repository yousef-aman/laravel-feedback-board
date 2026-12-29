{{-- What is left to do for a report. A task is put anywhere by dragging it, or by Alt and an arrow key; it moves at once and is saved behind. No double quotes in x-data. --}}
<div class="fb-checklists"
     x-data="{
         task: null,
         gap: null,
         pick(event) {
             if (! event.target.matches?.('.fb-task[draggable]')) return;
             event.dataTransfer.effectAllowed = 'move';
             event.dataTransfer.setData('task', event.target.dataset.task);
             this.task = event.target;
         },
         over(event) {
             if (! this.task) return;
             event.preventDefault();
             const tasks = event.target.closest?.('[data-checklist]')?.querySelector('.fb-tasks');
             if (! tasks) return;
             if (! this.gap) {
                 this.gap = Object.assign(document.createElement('li'), { className: 'fb-task-gap' });
                 this.gap.style.blockSize = this.task.offsetHeight + 'px';
             }
             const next = [...tasks.querySelectorAll('[data-task]')].find((task) => {
                 const { top, height } = task.getBoundingClientRect();
                 return task !== this.task && event.clientY < top + height / 2;
             }) ?? null;
             if (this.gap.parentElement !== tasks || this.gap.nextElementSibling !== next) tasks.insertBefore(this.gap, next);
             this.task.classList.add('fb-task--away');
         },
         leave(event) {
             const { left, right, top, bottom } = this.$root.getBoundingClientRect();
             if (event.clientX < left || event.clientX > right || event.clientY < top || event.clientY > bottom) this.back();
         },
         back() {
             this.gap?.remove();
             this.gap = null;
             this.task?.classList.remove('fb-task--away');
         },
         drop(event) {
             this.over(event);
             const { task, gap } = this;
             const moved = gap && gap.previousElementSibling !== task && gap.nextElementSibling !== task;
             if (moved) gap.after(task);
             this.back();
             this.task = null;
             if (moved) this.save(task);
         },
         save(task) {
             const beside = (side) => Number(task[side]?.dataset.task) || null;
             return $wire.moveTask(Number(task.dataset.task), Number(task.closest('[data-checklist]').dataset.checklist), beside('previousElementSibling'), beside('nextElementSibling')).catch(() => {});
         },
         async step(event, by) {
             const task = event.target.closest('.fb-task[draggable]');
             if (! task || event.repeat) return;
             const next = task[by < 0 ? 'previousElementSibling' : 'nextElementSibling'];
             const lists = [...this.$root.querySelectorAll('.fb-tasks')];
             const list = lists[lists.indexOf(task.parentElement) + by];
             if (! next && ! list) return;
             next ? next[by < 0 ? 'before' : 'after'](task) : list[by < 0 ? 'append' : 'prepend'](task);
             const grip = task.querySelector('.fb-task__grip');
             grip.focus();
             await this.save(task);
             {{-- The report is drawn again after the answer, and the browser drops the focus of an element that moves. --}}
             setTimeout(() => document.activeElement === document.body && grip.focus());
         },
     }"
     x-on:dragstart="pick($event)"
     x-on:dragenter="over($event)"
     x-on:dragover="over($event)"
     x-on:dragleave="leave($event)"
     x-on:drop="drop($event)"
     x-on:dragend="back(); task = null"
     x-on:keydown.alt.up.prevent="step($event, -1)"
     x-on:keydown.alt.down.prevent="step($event, 1)">
    @foreach ($plan['checklists'] as $list)
        @php($titleId = $uid.'-list-'.$list['id'])
        @php($total = count($list['tasks']))
        @php($done = count(array_filter($list['tasks'], fn (array $task) => $task['done'])))
        <section class="fb-section" data-checklist="{{ $list['id'] }}" wire:key="list-{{ $list['id'] }}" aria-labelledby="{{ $titleId }}">
            @if ($planForm === 'list-'.$list['id'])
                <x-feedback-board::plan-form save="$wire.saveChecklist({{ $list['id'] }}, $el.elements.text.value)" target="saveChecklist" delete="deleteChecklist({{ $list['id'] }})" :confirm="__('feedback-board::feedback-board.plan.delete_checklist')">
                    <x-feedback-board::plan-input :label="__('feedback-board::feedback-board.plan.title')" :value="$list['title']" max="120" />
                </x-feedback-board::plan-form>
            @else
                <div class="fb-section-head">
                    <h3 id="{{ $titleId }}" class="fb-section-title"><x-feedback-board::icon name="check-circle" /><bdi>{{ $list['title'] }}</bdi></h3>
                    @if ($total > 0)
                        <span class="fb-muted"><span aria-hidden="true" dir="ltr">{{ $done }}/{{ $total }}</span><span class="fb-sr-only">{{ __('feedback-board::feedback-board.plan.progress', ['done' => $done, 'total' => $total]) }}</span></span>
                    @endif
                    <x-feedback-board::plan-edit class="fb-text-btn" :form="'list-'.$list['id']" :closed="$planClosed" aria-describedby="{{ $titleId }}">{{ __('feedback-board::feedback-board.outcomes.edit') }}</x-feedback-board::plan-edit>
                </div>
                @if ($total > 0)
                    <progress class="fb-progress" aria-hidden="true" value="{{ $done }}" max="{{ $total }}"></progress>
                @endif
            @endif
            <ul class="fb-tasks">
                @foreach ($list['tasks'] as $task)
                    @if ($planForm === 'task-'.$task['id'])
                        <li class="fb-task fb-task--editing" wire:key="task-form-{{ $task['id'] }}" data-task="{{ $task['id'] }}">
                            <x-feedback-board::plan-form save="$wire.saveTask({{ $task['id'] }}, $el.elements.text.value)" target="saveTask" delete="deleteTask({{ $task['id'] }})">
                                <x-feedback-board::plan-input :label="__('feedback-board::feedback-board.plan.task')" :value="$task['text']" max="500" />
                            </x-feedback-board::plan-form>
                        </li>
                    @else
                        <li class="fb-task" wire:key="task-{{ $task['id'] }}" data-task="{{ $task['id'] }}" draggable="true">
                            <button type="button" class="fb-task__grip" title="{{ __('feedback-board::feedback-board.plan.move_task') }}" aria-describedby="{{ $uid }}-task-{{ $task['id'] }}" aria-keyshortcuts="Alt+ArrowUp Alt+ArrowDown"><x-feedback-board::icon name="grip" /><span class="fb-sr-only">{{ __('feedback-board::feedback-board.plan.move_task') }}</span></button>
                            <label class="fb-check" id="{{ $uid }}-task-{{ $task['id'] }}">
                                <input type="checkbox" x-bind:checked="{{ $task['done'] ? 'true' : 'false' }}" @checked($task['done']) x-on:change="$wire.checkTask({{ $task['id'] }}, $el.checked).catch(() => {})">
                                <span @class(['fb-task__done' => $task['done']]) dir="auto">{{ $task['text'] }}</span>
                            </label>
                            <x-feedback-board::plan-edit class="fb-pencil" :form="'task-'.$task['id']" :closed="$planClosed" aria-describedby="{{ $uid }}-task-{{ $task['id'] }}"><x-feedback-board::icon name="pencil" /><span class="fb-sr-only">{{ __('feedback-board::feedback-board.outcomes.edit') }}</span></x-feedback-board::plan-edit>
                        </li>
                    @endif
                @endforeach
            </ul>
            {{-- The cursor stays, for the next one. --}}
            <form class="fb-task-new" wire:key="task-new-{{ $list['id'] }}" x-data="{ text: '' }"
                  x-on:submit.prevent="if (text.trim() !== '') { const sent = text; $wire.addTask({{ $list['id'] }}, sent).then((added) => { if (added && text === sent) text = ''; }).catch(() => {}); }">
                <input class="fb-input" aria-label="{{ __('feedback-board::feedback-board.plan.task') }}" x-model="text" maxlength="500" dir="auto" autocomplete="off">
                <button type="submit" class="fb-btn fb-btn--sm" x-init="@include('feedback-board::partials.focus-back')" wire:loading.attr="disabled" wire:target="addTask">{{ __('feedback-board::feedback-board.plan.add_task') }}</button>
            </form>
        </section>
    @endforeach
    @error('tasks') <p class="fb-notice fb-notice--warning" role="alert">{{ $message }}</p> @enderror
    @if ($planForm === 'list-new')
        <div wire:key="list-form-new">
            <x-feedback-board::plan-form save="$wire.saveChecklist(null, $el.elements.text.value)" target="saveChecklist">
                <x-feedback-board::plan-input :label="__('feedback-board::feedback-board.plan.title')" :value="__('feedback-board::feedback-board.plan.checklist')" max="120" />
            </x-feedback-board::plan-form>
        </div>
    @else
        <div wire:key="list-new">
            <x-feedback-board::plan-edit class="fb-btn fb-btn--sm" form="list-new" :closed="$planClosed"><x-feedback-board::icon name="check-circle" />{{ __('feedback-board::feedback-board.plan.add_checklist') }}</x-feedback-board::plan-edit>
        </div>
    @endif
</div>

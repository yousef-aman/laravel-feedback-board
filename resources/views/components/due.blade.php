{{-- The day a report is due. Red says that it has passed, and a word does. --}}
@props(['item'])
<span @class(['fb-due', 'fb-due--late' => $item->isOverdue()])><x-feedback-board::icon name="calendar" /><span class="fb-sr-only">{{ __('feedback-board::feedback-board.plan.'.($item->isOverdue() ? 'overdue' : 'due')) }}: </span><time datetime="{{ $item->dueOn() }}">{{ \YousefAman\FeedbackBoard\Support\Time::day($item->dueOn()) }}</time></span>

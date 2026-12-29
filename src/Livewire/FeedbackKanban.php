<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Livewire;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\{On, Url};
use Livewire\Component;
use YousefAman\FeedbackBoard\Actions\TransitionStatus;
use YousefAman\FeedbackBoard\Api\PlanDocuments;
use YousefAman\FeedbackBoard\Enums\{FeedbackStatus, FeedbackType};
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Models\FeedbackItem;
use YousefAman\FeedbackBoard\Policies\FeedbackItemPolicy;
use YousefAman\FeedbackBoard\Support\Concerns\AuthorizesFeedbackUser;
use YousefAman\FeedbackBoard\Support\{BoardCards, BoardNumbers, BoardPlace, ReopenedByReporter};

class FeedbackKanban extends Component
{
    use AuthorizesFeedbackUser;

    public ?int $selectedId = null;

    /**
     * The open card (?report=), so a link (a notification's) can open one. Untyped for the same
     * reason as $type; mount() keeps it only when it names a report.
     */
    #[Url(as: 'report')]
    public $report = null;

    /**
     * The type filter (?type=). Untyped on purpose: Livewire 3 assigns query values without a
     * type guard, and #[Url] JSON-decodes "5" to an integer and "true" to a boolean; under
     * strict_types FeedbackType::tryFrom() would throw for those, so typeFilter() guards it.
     */
    #[Url(as: 'type')]
    public $type = null;

    /** The label filter (?label=). Untyped for the same reason; render() keeps it only when it names a label. */
    #[Url(as: 'label')]
    public $label = null;

    // Page access is enforced by the route's `can:viewAny` middleware (Step 4); each
    // write re-authorizes below. No mount() guard — that keeps the component mountable
    // in tests (Livewire re-throws auth exceptions raw on initial render) while the
    // real gate lives on the route + the per-action authorizeFeedback('transition').

    public function mount(): void
    {
        // #[Url] has already assigned the query values.
        $this->type = self::typeFilter($this->type)?->value;

        $id = self::idIn($this->report);
        $id !== null && FeedbackItem::whereKey($id)->exists() ? $this->open($id) : $this->close();
    }

    public function open(int $id): void
    {
        $this->selectedId = $id;
        $this->report = $id;
    }

    /** Closing an open card asks the panel to redraw its sidebar badge; a load with none open does not. */
    public function close(): void
    {
        $wasOpen = $this->selectedId !== null;
        $this->selectedId = null;
        $this->report = null;

        if ($wasOpen) {
            $this->dispatch('refresh-sidebar');
        }
    }

    /** "all", or anything that is not a type, clears the filter. */
    public function filterType(string $type): void
    {
        $this->type = FeedbackType::tryFrom($type)?->value;
    }

    public function filterLabel(string $label): void
    {
        $this->label = $label;
    }

    /** The card dialog changed a report: redraw its column, counts and cover. */
    #[On('feedback-updated'), On('feedback-text-edited')]
    public function refreshBoard(): void
    {
    }

    /**
     * Views published earlier send only the first two.
     *
     * @param  ?string  $shown  the column the card was dragged from
     * @param  ?int  $above  the card right above the place it was dropped at
     * @param  ?int  $below  the card right below it
     */
    public function moveTo(int $itemId, string $status, TransitionStatus $transition, ?string $shown = null, ?int $above = null, ?int $below = null): void
    {
        $item = FeedbackItem::findOrFail($itemId);
        $this->authorizeFeedback('transition', $item);
        $s = FeedbackStatus::tryFrom($status) ?? abort(422);

        try {
            $transition->handle($item, $s, FeedbackBoard::user(), shown: FeedbackStatus::tryFrom((string) $shown), place: BoardPlace::between($above, $below));
        } catch (ReopenedByReporter) {
            $this->addError('move', __('feedback-board::feedback-board.answer.move_refused', ['id' => $item->id]));
        } catch (LockTimeoutException) {
            $this->addError('move', __('feedback-board::feedback-board.agents.busy'));
        }
    }

    public function render(): View
    {
        // Defense-in-depth: if a non-developer somehow mounts this component outside the
        // gated route, return empty columns so item data does not leak. The per-action
        // authorizeFeedback('transition') in moveTo() remains the primary write guard.
        if (! FeedbackItemPolicy::isDeveloper(FeedbackBoard::user())) {
            return view('feedback-board::livewire.feedback-kanban', [
                'columns' => collect(), 'filters' => [], 'counts' => [], 'cards' => [], 'plans' => [], 'labels' => [], 'selected' => null, 'numbers' => null,
            ]);
        }

        $type = self::typeFilter($this->type);

        $cards = BoardCards::for(FeedbackBoard::user());
        $labels = array_column(PlanDocuments::labels(), null, 'id');
        $this->label = isset($labels[$id = self::idIn($this->label) ?? 0]) ? $id : null;
        $items = $this->label === null ? $cards->items : $cards->items->filter(fn (FeedbackItem $item) => $item->labels->contains($this->label));

        $counts = ['all' => $items->count()];

        foreach (FeedbackType::cases() as $case) {
            $counts[$case->value] = $items->filter(fn (FeedbackItem $item) => $item->type === $case)->count();
        }

        $shown = $type === null ? $items : $items->filter(fn (FeedbackItem $item) => $item->type === $type)->values();

        return view('feedback-board::livewire.feedback-kanban', [
            'columns' => collect(FeedbackStatus::cases())->mapWithKeys(fn (FeedbackStatus $status) => [
                $status->value => $shown->filter(fn (FeedbackItem $item) => $item->status === $status)->values(),
            ]),
            'filters' => array_map(fn (?FeedbackType $case) => [
                'value' => $case?->value ?? 'all',
                'type' => $case,
                'label' => $case?->label() ?? __('feedback-board::feedback-board.kanban.all'),
                'count' => $counts[$case?->value ?? 'all'],
                'active' => $case === $type,
            ], [null, ...FeedbackType::cases()]),
            'counts' => $counts,
            'cards' => $shown->mapWithKeys(fn (FeedbackItem $item) => [$item->id => $cards->card($item)])->all(),
            'plans' => $shown->mapWithKeys(fn (FeedbackItem $item) => [$item->id => PlanDocuments::card($item)])->all(),
            'labels' => $labels,
            'selected' => $this->selectedId ? FeedbackItem::find($this->selectedId) : null,
            'numbers' => BoardNumbers::of($cards->items),
        ]);
    }

    private static function typeFilter(mixed $value): ?FeedbackType
    {
        return is_string($value) ? FeedbackType::tryFrom($value) : null;
    }

    /** A positive id from the query (#[Url] may decode "5" to an integer), else null. */
    private static function idIn(mixed $value): ?int
    {
        $id = is_int($value) ? $value : (is_string($value) && ctype_digit($value) ? (int) $value : null);

        return $id !== null && $id > 0 ? $id : null;
    }
}

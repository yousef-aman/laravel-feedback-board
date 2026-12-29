<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Livewire;

use Illuminate\Contracts\View\View;
use Livewire\Attributes\{Locked, On, Url};
use Livewire\Component;
use YousefAman\FeedbackBoard\Api\ReporterDocuments;
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Models\FeedbackItem;
use YousefAman\FeedbackBoard\Support\Ui;

class MyReportsBoard extends Component
{
    /** @var list<string> */
    public const FILTERS = ['all', 'open', 'done'];

    /**
     * The open report (?report=). Untyped on purpose: Livewire 3 assigns query values without a
     * type guard, and #[Url] JSON-decodes "5" to an integer; reportId() normalises both.
     */
    #[Url(as: 'report')]
    public $report = null;

    #[Locked]
    public string $filter = 'all';

    /** Inside a Filament page, which owns the heading and the "New report" action. */
    #[Locked]
    public bool $inPanel = false;

    /** The read marker before this opening: replies after it are tagged "new". */
    #[Locked]
    public ?string $readBefore = null;

    public function mount(bool $inPanel = false): void
    {
        // Nothing here for a guest, or for a user who may not report and has no reports.
        abort_if(Ui::reporterAccess() === null, 403);

        $this->inPanel = $inPanel;

        if (($id = self::reportId($this->report)) !== null) {
            $this->open($id);
        }
    }

    #[On('feedback-submitted'), On('feedback-text-edited')]
    public function refreshList(): void
    {
        // Re-render: a new report joins the list, and an open form keeps its sent state.
    }

    public function open(int $id): void
    {
        // Scoped to the reporter: another user's id opens nothing.
        $item = FeedbackItem::query()->ownedBy(FeedbackBoard::user())->whereKey($id)->first();

        if ($item === null) {
            $this->close();

            return;
        }

        $this->readBefore = ReporterDocuments::read($item, FeedbackBoard::user());
        $this->report = $item->id;
    }

    public function close(): void
    {
        $this->report = null;
        $this->readBefore = null;
    }

    public function filterBy(string $filter): void
    {
        $this->filter = in_array($filter, self::FILTERS, true) ? $filter : 'all';
    }

    public function render(): View
    {
        $items = ReporterDocuments::reports(FeedbackBoard::user());
        $open = $items->filter(fn (FeedbackItem $item) => $item->status->isOpen());
        $id = self::reportId($this->report);

        return view('feedback-board::livewire.my-reports-board', [
            'uid' => 'fb-'.$this->getId(),
            // The "New report" button, the form and its open event are for users who may report only.
            'canReport' => Ui::reporterAccess() === 'form',
            'counts' => ['all' => $items->count(), 'open' => $open->count(), 'done' => $items->count() - $open->count()],
            'items' => match ($this->filter) {
                'open' => $open->values(),
                'done' => $items->reject(fn (FeedbackItem $item) => $item->status->isOpen())->values(),
                default => $items,
            },
            'emptyText' => __(match ($this->filter) {
                'open' => 'feedback-board::feedback-board.reports.empty_open',
                'done' => 'feedback-board::feedback-board.reports.empty_done',
                default => 'feedback-board::feedback-board.board.empty_reports',
            }),
            'selected' => $id === null ? null : $items->firstWhere('id', $id),
        ]);
    }

    /** ctype_digit() must never see an int: it reads -128..255 as ASCII codes. */
    private static function reportId(mixed $value): ?int
    {
        return is_int($value) ? $value : (is_string($value) && ctype_digit($value) ? (int) $value : null);
    }
}

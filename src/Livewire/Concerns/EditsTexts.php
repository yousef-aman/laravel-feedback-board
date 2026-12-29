<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Livewire\Concerns;

use Livewire\Attributes\{Locked, On};
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;

/** A screen where people change what they wrote. A text is named `report`, or by the id of its comment. */
trait EditsTexts
{
    /** @var list<string> the texts that a TextEdit stands in place of */
    #[Locked]
    public array $editing = [];

    /** The text whose form closed last: its button takes the focus back. */
    #[Locked]
    public ?string $editClosed = null;

    public function editText(string $text): void
    {
        $user = FeedbackBoard::user();
        $editable = $text === 'report'
            ? $this->item->isEditableBy($user)
            : $this->item->comments()->find((int) $text)?->isEditableBy($user, $this->item) === true;

        if ($editable && ! in_array($text, $this->editing, true)) {
            $this->editing[] = $text;
        }
    }

    public function stopEditing(string $text): void
    {
        $this->editing = array_values(array_diff($this->editing, [$text]));
        $this->editClosed = $text;
    }

    #[On('feedback-text-edited')]
    public function textEdited(int $report, string $text, bool $done): void
    {
        if ($report === (int) $this->item->getKey() && $done) {
            $this->stopEditing($text);
        }
    }
}

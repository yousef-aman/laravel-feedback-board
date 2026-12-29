<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Livewire;

use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Livewire\Attributes\Locked;
use Livewire\Component;
use YousefAman\FeedbackBoard\Actions\EditText;
use YousefAman\FeedbackBoard\Api\ReporterDocuments;
use YousefAman\FeedbackBoard\Enums\{AuthorRole, TextFormat};
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Livewire\Concerns\{LeadsToWrongField, WithStagedUploads};
use YousefAman\FeedbackBoard\Models\{FeedbackAttachment, FeedbackComment, FeedbackItem};
use YousefAman\FeedbackBoard\Services\AttachmentStorage;
use YousefAman\FeedbackBoard\Support\Concerns\AuthorizesFeedbackUser;
use YousefAman\FeedbackBoard\Support\{InlineImages, TextEditProblem};

/** Stands in place of a report's text or of a comment while its author changes it; see EditsTexts. */
class TextEdit extends Component
{
    use AuthorizesFeedbackUser;
    use LeadsToWrongField;
    use WithStagedUploads;

    public FeedbackItem $item;
    public ?FeedbackComment $comment = null;

    public string $title = '';
    public string $body = '';
    public string $bodyFormat = 'plain';

    /** The `edited_at` of the text that this one replaces. */
    #[Locked]
    public ?string $seen = null;

    #[Locked]
    public bool $imagesFailed = false;

    public function mount(FeedbackItem $item, string $text): void
    {
        $this->item = $item;
        $this->comment = $text === 'report' ? null : $item->comments()->findOrFail((int) $text);
        $this->authorizeEdit();

        $this->title = $item->title;
        $this->body = (string) ($this->comment === null ? $item->description : $this->comment->body);
        $this->bodyFormat = ($this->comment === null ? $item->descriptionFormat() : $this->comment->bodyFormat())->value;
        $this->seen = ReporterDocuments::editedAt($this->comment ?? $item);
    }

    public function save(EditText $edit, AttachmentStorage $storage): void
    {
        $this->authorizeEdit();
        $this->imagesFailed = false;
        $this->resetErrorBag('edit');
        $this->dropImagesOutOfText();

        $this->validate([
            ...$this->composerRules($storage),
            // Images beside the text can stand alone, as in a new comment.
            'body' => [$this->comment === null || $this->attachments()->whereNull('inline_key')->exists() ? 'nullable' : 'required', 'string'],
            ...($this->comment === null ? ['title' => ['required', 'string', 'max:255']] : []),
        ], ['body.required' => __('feedback-board::feedback-board.composer.empty')]);

        $format = TextFormat::from($this->bodyFormat);

        try {
            $stored = $this->comment === null
                ? $edit->report($this->item, $this->title, $this->body === '' ? null : $this->body, $format, $this->seen)
                : $edit->comment($this->comment, $this->body, $format, $this->seen);
        } catch (TextEditProblem $problem) {
            $this->seen = ReporterDocuments::editedAt(($this->comment ?? $this->item)->refresh());
            $this->addError('edit', $problem->getMessage());

            return;
        }

        $this->seen = ReporterDocuments::editedAt($stored);
        $this->imagesFailed = ! $this->addStagedFiles($storage);
        $this->dispatch('feedback-text-edited', report: $this->item->getKey(), text: $this->name(), done: ! $this->imagesFailed);
    }

    public function render(): View
    {
        return view('feedback-board::livewire.text-edit', [
            'uid' => 'fb-'.$this->getId(),
            'text' => $this->name(),
            'images' => array_map(fn (FeedbackAttachment $image) => $image->url(), InlineImages::of($this->attachments()->orderBy('id')->get())),
            'canAttach' => app(AttachmentStorage::class)->imageMimes() !== [],
        ]);
    }

    protected function uploadRules(): array
    {
        return app(AttachmentStorage::class)->imageRules();
    }

    protected function filesThere(): int
    {
        return $this->attachments()
            ->where(fn ($file) => $file->whereNull('inline_key')->orWhereIn('inline_key', InlineImages::mentioned($this->body)))
            ->count();
    }

    /** Whether the text may still change is up to EditText, which says so in the form. */
    private function authorizeEdit(): void
    {
        $user = FeedbackBoard::user();

        if ($this->comment === null) {
            abort_unless($this->item->isReportedBy($user), 403);
            $this->authorizeFeedback('reply', $this->item);

            return;
        }

        abort_unless($this->comment->author_role !== AuthorRole::Ai && $this->comment->isWrittenBy($user), 403);
        $this->authorizeComment($this->comment);
    }

    private function name(): string
    {
        return $this->comment === null ? 'report' : (string) $this->comment->getKey();
    }

    /** @return HasMany<FeedbackAttachment, FeedbackItem|FeedbackComment> the files of this text alone */
    private function attachments(): HasMany
    {
        return $this->comment?->attachments() ?? $this->item->attachments()->whereNull('feedback_comment_id');
    }

    /** What could not be stored stays, and goes up when the text is saved again. */
    private function addStagedFiles(AttachmentStorage $storage): bool
    {
        $stored = [];

        foreach ($this->files as $index => $file) {
            try {
                $storage->add($file, $this->item, $this->comment, $this->fileKeys[$index] ?? null);
                $stored[] = $index;
            } catch (\Throwable $e) {
                report($e);
            }
        }

        $this->dropFiles($stored);

        return $this->files === [];
    }
}

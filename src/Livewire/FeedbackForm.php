<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Livewire;

use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;
use YousefAman\FeedbackBoard\Actions\CreateFeedbackItem;
use YousefAman\FeedbackBoard\Context\ReportContext;
use YousefAman\FeedbackBoard\Enums\{FeedbackType, TextFormat};
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Livewire\Concerns\{LeadsToWrongField, WithStagedUploads};
use YousefAman\FeedbackBoard\Models\FeedbackItem;
use YousefAman\FeedbackBoard\Services\AttachmentStorage;
use YousefAman\FeedbackBoard\Support\Concerns\AuthorizesFeedbackUser;
use YousefAman\FeedbackBoard\Support\Ui;

class FeedbackForm extends Component
{
    use AuthorizesFeedbackUser;
    use LeadsToWrongField;
    use WithStagedUploads;

    public string $title = '';
    public string $description = '';
    public string $descriptionFormat = 'plain';
    public string $type = 'bug';
    public bool $sent = false;

    /** The reference shown once the report exists. */
    #[Locked]
    public ?int $sentId = null;

    /** "My reports" (in the current Filament panel when there is one), fixed at mount. */
    #[Locked]
    public string $reportsUrl = '';

    /** The page the form was opened on, for the context notice. */
    #[Locked]
    public string $pageUrl = '';

    #[Locked]
    public bool $attachmentsFailed = false;

    /** The heading id the surrounding dialog is labelled by; empty derives it from the component id. */
    #[Locked]
    public string $titleId = '';

    public function mount(string $titleId = ''): void
    {
        $this->titleId = $titleId;
        $this->reportsUrl = Ui::reportsUrl();
        $this->pageUrl = url()->current();
    }

    public function submit(CreateFeedbackItem $create, AttachmentStorage $storage): void
    {
        $this->authorizeFeedback('create', FeedbackItem::class);
        $this->sent = false;
        $this->dropImagesOutOfText();

        $data = $this->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'descriptionFormat' => ['in:plain,markdown'],
            'type' => ['required', 'in:bug,feature,question,other'],
            'files' => ['array', 'max:'.$storage->maxFiles()],
            'files.*' => $storage->allowedRules(),
        ]);

        $meta = [
            'url' => request()->headers->get('referer'),
            'user_agent' => request()->userAgent(),
            'locale' => app()->getLocale(),
        ];

        // A failure here must never cost the reporter their report.
        try {
            $context = app(ReportContext::class)->collect(request()->headers->get('referer'), FeedbackBoard::user(), request());
        } catch (\Throwable $e) {
            try {
                report($e);
            } catch (\Throwable) {
            }
            $context = null;
        }

        if ($context !== null) {
            $meta['context'] = $context;
        }

        $item = $create->handle([
            'title' => $data['title'],
            'description' => $data['description'] ?? null,
            'format' => TextFormat::from($data['descriptionFormat']),
            'type' => FeedbackType::from($data['type']),
            'meta' => $meta,
        ], FeedbackBoard::user());

        $this->attachmentsFailed = ! $this->storeStagedFiles($storage, $item);

        $this->reset('title', 'description', 'descriptionFormat', 'type');
        $this->resetErrorBag();
        $this->sentId = $item->id;
        $this->sent = true;
        $this->dispatch('feedback-submitted', id: $item->id);
    }

    protected function uploadRules(): array
    {
        return app(AttachmentStorage::class)->allowedRules();
    }

    protected function writtenText(): string
    {
        return $this->description;
    }

    public function render(): View
    {
        $storage = app(AttachmentStorage::class);
        $limits = $storage->limits();

        return view('feedback-board::livewire.feedback-form', [
            'uid' => 'fb-'.$this->getId(),
            'titleId' => $this->titleId !== '' ? $this->titleId : 'fb-'.$this->getId().'-title',
            'types' => FeedbackType::cases(),
            'attachmentTypes' => $limits['types'],
            'attachmentSize' => $limits['size'],
            'maxFiles' => $storage->maxFiles(),
            'canAttach' => $storage->imageMimes() !== [],
            'contextNote' => __('feedback-board::feedback-board.form.'.(
                config('feedback-board.context.enabled', true) && config('feedback-board.context.errors.enabled', false)
                    ? 'context_with_errors' : 'context'
            )),
            'followUrl' => $this->sentId === null ? $this->reportsUrl : Ui::reportLink($this->reportsUrl, $this->sentId),
        ]);
    }
}

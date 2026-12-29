<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Livewire;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Component;
use YousefAman\FeedbackBoard\Actions\{AnswerResolvedReport, ReplyToFeedback};
use YousefAman\FeedbackBoard\Api\ReporterDocuments;
use YousefAman\FeedbackBoard\Enums\{AuthorRole, FeedbackStatus, ReporterAnswer, TextFormat};
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Livewire\Concerns\{EditsTexts, LeadsToWrongField, WithStagedUploads};
use YousefAman\FeedbackBoard\Models\{FeedbackAttachment, FeedbackComment, FeedbackItem};
use YousefAman\FeedbackBoard\Services\AttachmentStorage;
use YousefAman\FeedbackBoard\Support\Concerns\AuthorizesFeedbackUser;
use YousefAman\FeedbackBoard\Support\{InlineImages, PlainText};

class FeedbackItemModal extends Component
{
    use AuthorizesFeedbackUser;
    use EditsTexts;
    use LeadsToWrongField;
    use WithStagedUploads;

    public FeedbackItem $item;
    public string $body = '';
    public string $bodyFormat = 'plain';
    public string $note = '';

    /** Replies after this moment are tagged "new"; MyReportsBoard sets it before marking the report read. */
    #[Locked]
    public ?string $readBefore = null;

    #[Locked]
    public string $titleId = '';

    #[Locked]
    public bool $imagesFailed = false;

    /** The `resolved_at` of the resolution the window asks about; null when it does not ask. */
    #[Locked]
    public ?string $askedAt = null;

    /** What became of this visit's answer: `fixed`, `not_fixed` or `late`. */
    #[Locked]
    public ?string $answerResult = null;

    /** Keys the late line: focus moves to it again only when it is a new element. */
    #[Locked]
    public int $lateAnswers = 0;

    public function mount(FeedbackItem $item, ?string $readBefore = null, ?string $titleId = null): void
    {
        $this->item = $item;
        $this->readBefore = $readBefore;
        $this->titleId = $titleId ?? 'fb-'.$this->getId().'-title';
    }

    public function reply(ReplyToFeedback $reply, AttachmentStorage $storage): void
    {
        $this->authorizeFeedback('reply', $this->item);
        $this->dropImagesOutOfText();
        $data = $this->validate($this->composerRules($storage), $this->composerMessages());
        $user = FeedbackBoard::user();

        $comment = $reply->handle($this->item, (string) ($data['body'] ?? ''), $user, AuthorRole::Reporter, format: TextFormat::from($data['bodyFormat']));
        $this->imagesFailed = ! $this->storeStagedFiles($storage, $this->item, $comment);
        $this->reset('body', 'bodyFormat');

        // Replies that arrived while the reporter was reading are read now; readBefore stays, so
        // the "new" tags already shown remain.
        $this->item->markReadBy($user);
        $this->item->refresh();
    }

    public function confirmFixed(): void
    {
        $this->answer(ReporterAnswer::Fixed);
    }

    public function notYet(): void
    {
        $this->answer(ReporterAnswer::NotFixed);
    }

    private function answer(ReporterAnswer $answer): void
    {
        $this->authorizeFeedback('answer', $this->item);

        if ($answer === ReporterAnswer::NotFixed) {
            $this->validate(['note' => ['nullable', 'string']]);
        }

        $user = FeedbackBoard::user();
        $recorded = $this->askedAt !== null
            && app(AnswerResolvedReport::class)->handle($this->item, $answer, $user, CarbonImmutable::parse($this->askedAt), $this->note);
        $this->answerResult = $recorded ? $answer->value : 'late';

        if (! $recorded) {
            $this->lateAnswers++;
            $this->moveNoteToReply();
        }

        $this->item->markReadBy($user);
        $this->item->refresh();
        $this->reset('note');
    }

    /** What the reporter typed is kept, unsent, in the ordinary reply box. */
    private function moveNoteToReply(): void
    {
        if (Str::trim($this->note) === '') {
            return;
        }

        if (Str::trim($this->body) === '') {
            $this->body = $this->note;
            $this->bodyFormat = TextFormat::Plain->value;

            return;
        }

        $this->body .= "\n\n".($this->bodyFormat === TextFormat::Markdown->value ? PlainText::toMarkdown($this->note) : $this->note);
    }

    protected function uploadRules(): array
    {
        return app(AttachmentStorage::class)->imageRules();
    }

    public function render(): View
    {
        $user = FeedbackBoard::user();
        $readBefore = $this->readBefore !== null ? CarbonImmutable::parse($this->readBefore) : null;
        $own = ReporterDocuments::files($this->item);
        $beside = InlineImages::beside($own, (string) $this->item->description, $this->item->descriptionFormat());
        $this->askedAt = ReporterDocuments::askedAt($this->item, $user);

        return view('feedback-board::livewire.feedback-item-modal', [
            'uid' => 'fb-'.$this->getId(),
            'comments' => ReporterDocuments::comments($this->item),
            'own' => $own,
            'images' => $beside->filter(fn (FeedbackAttachment $a) => $a->isImage())->values(),
            'documents' => $beside->reject(fn (FeedbackAttachment $a) => $a->isImage())->values(),
            'steps' => $this->steps(),
            'terminal' => ReporterDocuments::isClosed($this->item),
            'terminalAt' => ReporterDocuments::closedAt($this->item),
            'asking' => $this->askedAt !== null,
            'thanking' => ReporterDocuments::isConfirmed($this->item, $user),
            'viewer' => $user,
            'formats' => FeedbackItem::storesFormats(),
            'canAttach' => app(AttachmentStorage::class)->imageMimes() !== [],
            'isMine' => fn (FeedbackComment $comment): bool => ReporterDocuments::isMine($comment, $user),
            'isNew' => fn (FeedbackComment $comment): bool => $readBefore !== null
                && $comment->author_role !== AuthorRole::Reporter
                && $comment->created_at !== null
                && $comment->created_at->gt($readBefore),
        ]);
    }

    /** @return list<array{status: FeedbackStatus, done: bool, current: bool}> */
    private function steps(): array
    {
        $order = [FeedbackStatus::New, FeedbackStatus::InReview, FeedbackStatus::InProgress, FeedbackStatus::Resolved];
        $at = array_search($this->item->status, $order, true);

        return array_map(fn (FeedbackStatus $status, int $index) => [
            'status' => $status,
            'current' => $index === $at,
            'done' => $at !== false && ($index < $at || ($index === $at && $status === FeedbackStatus::Resolved)),
        ], $order, array_keys($order));
    }
}

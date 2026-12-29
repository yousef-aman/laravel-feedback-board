<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Livewire\Concerns;

use Illuminate\Support\Facades\Validator;
use Livewire\Attributes\Locked;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use YousefAman\FeedbackBoard\Models\{FeedbackComment, FeedbackItem};
use YousefAman\FeedbackBoard\Services\AttachmentStorage;
use YousefAman\FeedbackBoard\Support\{Images, InlineImages};

/**
 * One upload path for the picker, drop and paste: the browser sends each file on its own to the
 * `upload` slot ($wire.upload('upload', file)), and updatedUpload() validates it and moves it into
 * the locked `files` list. The client can never set `files` directly. The same JavaScript runs on
 * Livewire 3 and 4, with no uploadMultiple() (its S3 restriction and single large POST).
 */
trait WithStagedUploads
{
    use WithFileUploads;

    /** The staging slot for one finished upload; always empty between requests. */
    public $upload = null;

    /** The browser sets it for every file of a pick but the first, so the messages about one pick stand together. */
    public bool $samePick = false;

    /** The browser sets it for an image between the lines: the key that the text names it by. */
    public ?string $fileKey = null;

    /** @var list<TemporaryUploadedFile> */
    #[Locked]
    public array $files = [];

    /** @var list<string|null> the key of each of the `files`; null for one beside the text */
    #[Locked]
    public array $fileKeys = [];

    /** The validation rules for one staged file. */
    abstract protected function uploadRules(): array;

    /** The text the staged images can stand in. */
    protected function writtenText(): string
    {
        return $this->body;
    }

    /** How many files the text has on the server already. */
    protected function filesThere(): int
    {
        return 0;
    }

    public function updatedUpload(mixed $value): void
    {
        try {
            if (! $value instanceof TemporaryUploadedFile) {
                return;
            }

            if (! $this->samePick) {
                $this->resetErrorBag('upload');
            }

            $validator = Validator::make(
                ['upload' => $value],
                ['upload' => $this->uploadRules()],
                [],
                ['upload' => $value->getClientOriginalName()],
            );

            if ($validator->fails()) {
                $value->delete();
                $this->addError('upload', $validator->errors()->first('upload'));

                return;
            }

            $max = app(AttachmentStorage::class)->maxFiles();

            if (count($this->files) + $this->filesThere() >= $max) {
                $this->dropImagesOutOfText();
            }

            if (count($this->files) + $this->filesThere() >= $max) {
                $value->delete();
                $this->addError('upload', __('feedback-board::feedback-board.form.max_files_reached', ['count' => $max]));

                return;
            }

            // Padded, because a page from before 1.6 can still hold files without keys.
            $this->fileKeys = [...array_pad($this->fileKeys, count($this->files), null), $this->keyFor($value)];
            $this->files[] = $value;
        } finally {
            $this->upload = null;
            $this->fileKey = null;
        }
    }

    public function removeFile(int $index): void
    {
        $this->dropFiles([$index]);
    }

    /** @return array<int, TemporaryUploadedFile> the staged files that do not stand in the text, by their index */
    public function stagedBeside(): array
    {
        return array_filter($this->files, fn (int $index) => ($this->fileKeys[$index] ?? null) === null, ARRAY_FILTER_USE_KEY);
    }

    /** A comment composer posts text, images, or both. */
    protected function composerRules(AttachmentStorage $storage): array
    {
        return [
            'body' => ['nullable', 'string', 'required_without:files'],
            'bodyFormat' => ['in:plain,markdown'],
            'files' => ['array', 'max:'.$storage->maxFiles()],
            'files.*' => $storage->imageRules(),
        ];
    }

    /** @return array<string, string> */
    protected function composerMessages(): array
    {
        return ['body.required_without' => __('feedback-board::feedback-board.composer.empty')];
    }

    /** An image that was taken out of the text again does not count, and is not stored. */
    protected function dropImagesOutOfText(): void
    {
        $drawn = InlineImages::mentioned($this->writtenText());

        $this->dropFiles(array_keys(array_filter($this->fileKeys, fn (?string $key) => $key !== null && ! in_array($key, $drawn, true))));
    }

    /**
     * Stores the staged files once their record exists (after its transaction: disk writes cannot
     * roll back) and empties the list. A failing file is reported and skipped; false tells the
     * view to say so.
     */
    protected function storeStagedFiles(AttachmentStorage $storage, FeedbackItem $item, ?FeedbackComment $comment = null): bool
    {
        $stored = true;

        foreach ($this->files as $index => $file) {
            try {
                $storage->store($file, $item, $comment, $this->fileKeys[$index] ?? null);
            } catch (\Throwable $e) {
                report($e);
                $stored = false;
            }
        }

        $this->files = [];
        $this->fileKeys = [];

        return $stored;
    }

    /** The key the browser gave this image; null for a file that no text can draw. */
    private function keyFor(TemporaryUploadedFile $file): ?string
    {
        return InlineImages::isKey($this->fileKey)
            && ! in_array($this->fileKey, $this->fileKeys, true)
            && FeedbackItem::storesFormats()
            && Images::matches($file->getMimeType(), $file->getClientOriginalName())
                ? $this->fileKey
                : null;
    }

    /** @param  list<int>  $indexes */
    private function dropFiles(array $indexes): void
    {
        foreach ($indexes as $index) {
            ($this->files[$index] ?? null)?->delete();
            unset($this->files[$index], $this->fileKeys[$index]);
        }

        $this->files = array_values($this->files);
        $this->fileKeys = array_values($this->fileKeys);
    }
}

<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Services;

use Closure;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use YousefAman\FeedbackBoard\Support\FeedbackDatabase;
use Illuminate\Validation\ValidationException;
use YousefAman\FeedbackBoard\Models\FeedbackAttachment;
use YousefAman\FeedbackBoard\Models\FeedbackComment;
use YousefAman\FeedbackBoard\Models\FeedbackItem;
use YousefAman\FeedbackBoard\Support\ImageMetadata;
use YousefAman\FeedbackBoard\Support\Images;
use YousefAman\FeedbackBoard\Support\Utf8;

class AttachmentStorage
{
    public function allowedRules(): array
    {
        $mimes = implode(',', config('feedback-board.attachments.allowed_mimes', []));
        $max = (int) config('feedback-board.attachments.max_kb', 10240);
        return ['file', 'mimes:'.$mimes, 'max:'.$max];
    }

    /**
     * The configured extensions that are allow-listed images: what comment composers accept.
     *
     * @return list<string>
     */
    public function imageMimes(): array
    {
        $configured = array_map(
            fn ($mime) => strtolower(trim((string) $mime)),
            (array) config('feedback-board.attachments.allowed_mimes', []),
        );

        return array_values(array_intersect(Images::extensions(), $configured));
    }

    public function imageRules(): array
    {
        $max = (int) config('feedback-board.attachments.max_kb', 10240);

        return ['file', 'mimes:'.implode(',', $this->imageMimes()), 'max:'.$max];
    }

    public function maxFiles(): int
    {
        return max(1, (int) config('feedback-board.attachments.max_files', 10));
    }

    /**
     * Human-readable upload limits for the form hint. The size never exceeds PHP's own
     * upload_max_filesize (which rejects larger files before validation runs) nor the
     * `max:` rule of Livewire's temporary-upload validation.
     *
     * @return array{types: string, size: string}
     */
    public function limits(): array
    {
        $mimes = (array) config('feedback-board.attachments.allowed_mimes', []);
        $kb = (int) config('feedback-board.attachments.max_kb', 10240);
        $php = self::iniSizeToKb((string) ini_get('upload_max_filesize'));
        $livewire = self::livewireUploadLimitKb();

        return [
            'types' => implode(', ', array_map(fn ($mime) => strtoupper((string) $mime), $mimes)),
            'size' => self::megabytes(min(array_filter([$kb, $php, $livewire]))),
        ];
    }

    /** The largest file the API can take, in KB: the smallest of max_kb, upload_max_filesize and post_max_size. */
    public function directLimitKb(?string $uploadMax = null, ?string $postMax = null): int
    {
        $kb = (int) config('feedback-board.attachments.max_kb', 10240);
        $upload = self::iniSizeToKb($uploadMax ?? (string) ini_get('upload_max_filesize'));
        $post = self::iniSizeToKb($postMax ?? (string) ini_get('post_max_size'));

        return min(array_filter([$kb, $upload, $post]) ?: [10240]);
    }

    /** The `max:` kilobytes of Livewire's temporary-upload rules, if any. */
    private static function livewireUploadLimitKb(): ?int
    {
        foreach (\Livewire\Features\SupportFileUploads\FileUploadConfiguration::rules() as $rule) {
            if (is_string($rule) && preg_match('/^max:(\d+)$/', $rule, $m) && (int) $m[1] > 0) {
                return (int) $m[1];
            }
        }

        return null;
    }

    /** "2M" → 2048, "512K" → 512, "1G" → 1048576, bytes → KB; null when unparsable or not positive. */
    public static function iniSizeToKb(string $value): ?int
    {
        if (! preg_match('/^\s*(\d+)\s*([kmg]?)\s*$/i', $value, $m)) {
            return null;
        }

        $kb = match (strtolower($m[2])) {
            'g' => (int) $m[1] * 1024 * 1024,
            'm' => (int) $m[1] * 1024,
            'k' => (int) $m[1],
            default => intdiv((int) $m[1], 1024),
        };

        return $kb > 0 ? $kb : null;
    }

    /** 10240 → "10", 512 → "0.5", 1536 → "1.5". */
    public static function megabytes(int $kb): string
    {
        $mb = number_format($kb / 1024, 1, '.', '');

        return str_ends_with($mb, '.0') ? substr($mb, 0, -2) : $mb;
    }

    /** 245760 → "240 KB", 1572864 → "1.5 MB" (at least 1 KB). */
    public static function humanSize(int $bytes): string
    {
        $kb = max(1, (int) round($bytes / 1024));

        return $kb < 1024
            ? __('feedback-board::feedback-board.files.kb', ['size' => $kb])
            : __('feedback-board::feedback-board.files.mb', ['size' => self::megabytes($kb)]);
    }

    /** @param  string|null  $key  of an image that stands inside the text */
    public function store(UploadedFile $file, FeedbackItem $item, ?FeedbackComment $comment = null, ?string $key = null): FeedbackAttachment
    {
        return $this->storeWith($file, $item, fn (array $columns) => $item->attachments()->create([...$columns, 'feedback_comment_id' => $comment?->getKey()]), $key);
    }

    /** As store(), until the report or the comment has as many files as it may have. */
    public function add(UploadedFile $file, FeedbackItem $item, ?FeedbackComment $comment = null, ?string $key = null): FeedbackAttachment
    {
        return $this->storeWith($file, $item, function (array $columns) use ($item, $comment): FeedbackAttachment {
            $item->lockStored(); // one upload at a time, so the count cannot go stale

            if ($item->attachments()->where('feedback_comment_id', $comment?->getKey())->count() >= $this->maxFiles()) {
                throw ValidationException::withMessages([
                    'file' => __('feedback-board::feedback-board.form.max_files_reached', ['count' => $this->maxFiles()]),
                ]);
            }

            return $item->attachments()->create([...$columns, 'feedback_comment_id' => $comment?->getKey()]);
        }, $key);
    }

    /**
     * Writes the file, then runs $save in a transaction with the columns of its row. The disk comes first, as a slow
     * one would keep rows locked; when nothing was saved, the file goes again.
     *
     * @template T
     *
     * @param  Closure(array<string, mixed>|null): T  $save  null without a file
     * @return T
     */
    public function storeWith(?UploadedFile $file, FeedbackItem $item, Closure $save, ?string $key = null): mixed
    {
        $columns = $file === null ? null : $this->write($file, $item, $key);

        try {
            return FeedbackDatabase::transaction(fn () => $save($columns));
        } catch (\Throwable $e) {
            // A listener of the host can fail after the commit: the row is there then, and needs its file.
            $columns === null || rescue(fn () => $item->attachments()->useWritePdo()->where('path', $columns['path'])->exists()
                || Storage::disk($columns['disk'])->delete($columns['path']), report: false);

            throw $e;
        }
    }

    /** @return array{disk: string, path: string, original_name: string, mime: ?string, size: int, inline_key?: string} */
    private function write(UploadedFile $file, FeedbackItem $item, ?string $key): array
    {
        Validator::make(['file' => $file], ['file' => $this->allowedRules()])->validate();

        $disk = config('feedback-board.attachments.disk', 'local');
        $dir = config('feedback-board.attachments.directory', 'feedback-board').'/'.$item->getKey();

        $name = self::storedName($file->getClientOriginalName());
        $mime = $file->getMimeType();

        return [
            ...$this->put($file, $dir, $disk),
            'disk' => $disk,
            'original_name' => $name,
            'mime' => $mime,
            // Only an image is drawn in a text; any other file is one beside it.
            ...($key !== null && Images::matches($mime, $name) && FeedbackItem::storesFormats() ? ['inline_key' => $key] : []),
        ];
    }

    /** As the column takes it. A shortened name keeps its extension, by which an image is known. */
    private static function storedName(string $name): string
    {
        $name = Utf8::clean($name);
        $extension = mb_substr((string) strrchr($name, '.'), 0, 20);

        return mb_strlen($name) <= 255 ? $name : mb_substr($name, 0, 255 - mb_strlen($extension)).$extension;
    }

    /**
     * Writes an upload to the disk, an image without its metadata.
     *
     * @return array{path: string, size: int}
     */
    public function put(UploadedFile $file, string $directory, string $disk): array
    {
        $clean = $this->withoutMetadata($file);

        if ($clean === null) {
            $path = $file->store($directory, $disk);
        } else {
            $path = $directory.'/'.$file->hashName();
            $path = Storage::disk($disk)->put($path, $clean) ? $path : false;
        }

        throw_unless($path !== false, \RuntimeException::class, 'Attachment storage failed.');

        return ['path' => $path, 'size' => $clean === null ? (int) $file->getSize() : strlen($clean)];
    }

    /** The image's bytes without EXIF, GPS and the like; null when there is nothing to remove. */
    private function withoutMetadata(UploadedFile $file): ?string
    {
        if (! config('feedback-board.attachments.strip_metadata', true) || ! in_array($file->getMimeType(), ImageMetadata::MIMES, true)) {
            return null;
        }

        $bytes = $file->get();
        $clean = is_string($bytes) ? ImageMetadata::strip($bytes) : $bytes;

        return $clean === $bytes ? null : $clean;
    }
}

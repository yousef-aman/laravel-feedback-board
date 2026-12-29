<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Actions;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use YousefAman\FeedbackBoard\Enums\TextFormat;
use YousefAman\FeedbackBoard\Models\{FeedbackAttachment, FeedbackComment, FeedbackItem};
use YousefAman\FeedbackBoard\Support\{InlineImages, StoredFiles, TextEditProblem};

/** Changes a text its author has sent already. Nobody is notified, and the screens say that it was edited. */
class EditText
{
    /**
     * @param  string|null  $seen  the `edited_at` of the text the author started from
     *
     * @throws TextEditProblem
     */
    public function report(FeedbackItem $item, string $title, ?string $description, TextFormat $format, ?string $seen): FeedbackItem
    {
        return DB::transaction(function () use ($item, $title, $description, $format, $seen): FeedbackItem {
            $stored = $item->lockStored();
            self::check($stored, $stored, $seen);

            $this->save($stored, ['title' => $title, ...self::columns('description', $description, $format)]);
            $this->dropImages($stored->attachments()->whereNull('feedback_comment_id'), (string) $description);

            return $stored;
        });
    }

    /**
     * @param  string|null  $seen  the `edited_at` of the text the author started from
     *
     * @throws TextEditProblem
     */
    public function comment(FeedbackComment $comment, string $body, TextFormat $format, ?string $seen): FeedbackComment
    {
        return DB::transaction(function () use ($comment, $body, $format, $seen): FeedbackComment {
            $item = $comment->item->lockStored();
            $stored = $item->comments()->findOrFail($comment->getKey());
            self::check($item, $stored, $seen);

            $this->save($stored, self::columns('body', $body, $format));
            $this->dropImages($stored->attachments(), $body);

            return $stored;
        });
    }

    private static function check(FeedbackItem $item, FeedbackItem|FeedbackComment $text, ?string $seen): void
    {
        if (! $item->takesEdits()) {
            throw TextEditProblem::closed();
        }

        if ($text->edited_at?->toIso8601String() !== $seen) {
            throw TextEditProblem::changed();
        }
    }

    /** @return array<string, mixed> */
    private static function columns(string $column, ?string $text, TextFormat $format): array
    {
        return [$column.'_format' => null, ...$format->columns($column, $text)];
    }

    /** @param  array<string, mixed>  $columns */
    private function save(FeedbackItem|FeedbackComment $text, array $columns): void
    {
        $text->forceFill($columns);

        if ($text->isDirty()) {
            $text->forceFill(['edited_at' => $text->freshTimestamp()])->save();
        }
    }

    /**
     * An image that was taken out of the text is deleted with it; a file beside the text stays.
     *
     * @param  HasMany<FeedbackAttachment, FeedbackItem|FeedbackComment>|Builder<FeedbackAttachment>  $files
     */
    private function dropImages(HasMany|Builder $files, string $text): void
    {
        $gone = $files->whereNotNull('inline_key')->whereNotIn('inline_key', InlineImages::mentioned($text))->get(['id', 'disk', 'path']);

        FeedbackAttachment::query()->whereKey($gone->modelKeys())->delete();
        StoredFiles::deleteAfterCommit($gone->map(fn (FeedbackAttachment $file) => [$file->disk, $file->path])->all());
    }
}

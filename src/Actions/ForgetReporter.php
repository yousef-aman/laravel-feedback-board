<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Actions;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use YousefAman\FeedbackBoard\Support\FeedbackDatabase;
use YousefAman\FeedbackBoard\Enums\AuthorRole;
use YousefAman\FeedbackBoard\Models\{FeedbackAttachment, FeedbackItem};
use YousefAman\FeedbackBoard\Support\StoredFiles;

final class ForgetReporter
{
    /** What the report recorded about the person or quotes from them; the code behind the page stays. */
    private const META = ['url', 'user_agent', 'context.errors', 'context.page.path'];

    /** @return int how many reports the reporter was removed from */
    public function handle(Model $reporter): int
    {
        return FeedbackDatabase::transaction(function () use ($reporter): int {
            $reports = 0;

            FeedbackItem::query()->ownedBy($reporter)->chunkById(100, function (iterable $items) use ($reporter, &$reports): void {
                foreach ($items as $item) {
                    $this->strip($item, $reporter);
                    $reports++;
                }
            });

            return $reports;
        });
    }

    private function strip(FeedbackItem $item, Model $reporter): void
    {
        $theirComments = $item->comments()->where('author_role', AuthorRole::Reporter->value)->pluck('id');

        $files = $item->attachments()
            ->where(fn (Builder $query) => $query->whereNull('feedback_comment_id')->orWhereIn('feedback_comment_id', $theirComments))
            ->get(['id', 'disk', 'path']);

        FeedbackAttachment::query()->whereKey($files->modelKeys())->delete();
        StoredFiles::deleteAfterCommit($files->map(fn (FeedbackAttachment $file) => [$file->disk, $file->path])->all());

        // Straight to the table: forgetting someone is not activity on the report, so no timestamp moves.
        $item->comments()->whereKey($theirComments->all())->toBase()->update(['author_type' => null, 'author_id' => null]);
        $item->activities()->where('actor_type', $reporter->getMorphClass())->where('actor_id', $reporter->getKey())
            ->toBase()->update(['actor_type' => null, 'actor_id' => null]);

        $item->timestamps = false;
        $item->forceFill([
            'reporter_type' => null, 'reporter_id' => null, 'reporter_name' => null, 'reporter_email' => null,
            'meta' => $item->meta === null ? null : Arr::except($item->meta, self::META),
        ])->saveQuietly();
    }
}

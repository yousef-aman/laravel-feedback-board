<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use YousefAman\FeedbackBoard\Models\{FeedbackAttachment, FeedbackComment, FeedbackPreparedReply};
use YousefAman\FeedbackBoard\Support\{FeedbackDatabase, OutcomeReplyLock, OutcomeReplyProblem, StoredFiles};

final class PendingFixImage
{
    public const TOKEN_MINUTES = 10;

    public static function issueToken(FeedbackPreparedReply $reply): string
    {
        $token = Str::random(40);

        OutcomeReplyLock::run((int) $reply->feedback_item_id, function () use ($reply, $token): void {
            $reply->refresh();
            if (! $reply->state->isActive()) {
                throw OutcomeReplyProblem::notActive();
            }

            $reply->resetToDraft();
            $reply->forceFill([
                'upload_token_hash' => hash('sha256', $token),
                'upload_expires_at' => now()->addMinutes(self::TOKEN_MINUTES),
            ])->save();
        });

        return $token;
    }

    // The caller holds the report's prepared-reply lock and has checked the token and the draft state.
    public static function store(FeedbackPreparedReply $reply, UploadedFile $file): void
    {
        $extension = $file->guessExtension();
        throw_unless(is_string($extension) && $extension !== '', \InvalidArgumentException::class, 'The image type could not be recognised.');

        $disk = config('feedback-board.attachments.disk', 'local');
        $dir = config('feedback-board.attachments.directory', 'feedback-board').'/'.$reply->feedback_item_id;
        ['path' => $path, 'size' => $size] = app(AttachmentStorage::class)->put($file, $dir, $disk);

        $old = [$reply->image_disk, $reply->image_path];

        try {
            FeedbackDatabase::transaction(function () use ($reply, $disk, $path, $size, $file, $extension, $old): void {
                // A slow disk outlasts the lock, and nobody may have approved an image they did not see.
                $now = FeedbackPreparedReply::lockForUpdate()->find($reply->getKey());
                if ($now === null || $now->state !== $reply->state || $now->upload_token_hash !== $reply->upload_token_hash) {
                    throw OutcomeReplyProblem::notActive();
                }

                $reply->forceFill([
                    'image_disk' => $disk,
                    'image_path' => $path,
                    // The reporter downloads it under this name: never one the agent chose.
                    'image_name' => 'after.'.$extension,
                    'image_mime' => $file->getMimeType(),
                    'image_size' => $size,
                    'upload_token_hash' => null,
                    'upload_expires_at' => null,
                ])->save();

                StoredFiles::deleteAfterCommit([$old]);
            });
        } catch (\Throwable $e) {
            Storage::disk($disk)->delete($path);

            throw $e;
        }
    }

    public static function delete(FeedbackPreparedReply $reply): void
    {
        $old = [$reply->image_disk, $reply->image_path];

        $reply->forceFill([
            'image_disk' => null, 'image_path' => null, 'image_name' => null, 'image_mime' => null, 'image_size' => null,
            'upload_token_hash' => null, 'upload_expires_at' => null,
        ])->save();

        StoredFiles::deleteAfterCommit([$old]);
    }

    public static function toAttachment(FeedbackPreparedReply $reply, FeedbackComment $comment): ?FeedbackAttachment
    {
        if (! $reply->hasImage()) {
            return null;
        }

        $attachment = $reply->item()->firstOrFail()->attachments()->create([
            'feedback_comment_id' => $comment->getKey(),
            'disk' => $reply->image_disk,
            'path' => $reply->image_path,
            'original_name' => $reply->image_name,
            'mime' => $reply->image_mime,
            'size' => $reply->image_size,
        ]);

        $reply->forceFill(['image_disk' => null, 'image_path' => null, 'image_name' => null, 'image_mime' => null, 'image_size' => null])->save();

        return $attachment;
    }
}

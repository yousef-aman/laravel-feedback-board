<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Support;

use Illuminate\Support\Facades\Storage;

final class StoredFiles
{
    /**
     * Disk deletes cannot roll back, so they wait for the commit, and a failed one must not undo it.
     *
     * @param  iterable<array{0: string|null, 1: string|null}>  $files  disk and path
     */
    public static function deleteAfterCommit(iterable $files): void
    {
        FeedbackDatabase::afterCommit(function () use ($files): void {
            foreach ($files as [$disk, $path]) {
                if ($disk !== null && $path !== null) {
                    rescue(fn () => Storage::disk($disk)->delete($path), report: true);
                }
            }
        });
    }
}

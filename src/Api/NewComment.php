<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Api;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use YousefAman\FeedbackBoard\Actions\ReplyToFeedback;
use YousefAman\FeedbackBoard\Enums\AuthorRole;
use YousefAman\FeedbackBoard\Enums\TextFormat;
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Models\FeedbackComment;
use YousefAman\FeedbackBoard\Models\FeedbackItem;
use YousefAman\FeedbackBoard\Services\AttachmentStorage;
use YousefAman\FeedbackBoard\Support\InlineImages;
use YousefAman\FeedbackBoard\Support\Utf8;

/** The comment of a request: a text, an image, or both. */
final class NewComment
{
    public function __construct(private readonly ReplyToFeedback $reply, private readonly AttachmentStorage $storage) {}

    /** Made once per Idempotency-Key, and never without its image. */
    public function store(Request $request, FeedbackItem $item, AuthorRole $role): FeedbackComment
    {
        $byDeveloper = $role === AuthorRole::Developer;

        // The file is first: a refused one also leaves an image-only comment without its content.
        $data = $request->validate([
            'file' => ['nullable', ...$this->storage->imageRules()],
            'body' => ['nullable', 'string', Utf8::RULE, 'max:16000', 'required_without:file'],
            'format' => ['nullable', Rule::enum(TextFormat::class)],
            'key' => InlineImages::RULES,
            ...($byDeveloper ? ['internal' => ['required', 'boolean']] : []),
        ], ['body.required_without' => __('feedback-board::feedback-board.composer.empty')]);

        return Once::create(
            $request,
            ($byDeveloper ? 'comment:' : 'reply:').$item->id,
            FeedbackComment::class,
            fn (Closure $remember) => $this->storage->storeWith($data['file'] ?? null, $item, function (?array $file) use ($data, $item, $role, $remember): FeedbackComment {
                $comment = $this->reply->handle($item, (string) ($data['body'] ?? ''), FeedbackBoard::user(), $role, isInternal: (bool) ($data['internal'] ?? false), format: TextFormat::from($data['format'] ?? 'plain'));
                $file === null || $item->attachments()->create([...$file, 'feedback_comment_id' => $comment->id]);

                return $remember($comment);
            }, $data['key'] ?? null),
        );
    }
}

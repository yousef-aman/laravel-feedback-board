<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use YousefAman\FeedbackBoard\Actions\EditText;
use YousefAman\FeedbackBoard\Api\Answer;
use YousefAman\FeedbackBoard\Api\Refusal;
use YousefAman\FeedbackBoard\Api\TextDocument;
use YousefAman\FeedbackBoard\Enums\AuthorRole;
use YousefAman\FeedbackBoard\Enums\TextFormat;
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Models\FeedbackComment;
use YousefAman\FeedbackBoard\Models\FeedbackItem;
use YousefAman\FeedbackBoard\Support\Concerns\AuthorizesFeedbackUser;
use YousefAman\FeedbackBoard\Support\TextEditProblem;
use YousefAman\FeedbackBoard\Support\Utf8;

/** People edit what they wrote themselves: a reporter the report and their replies, a developer their comments. */
final class EditController
{
    use AuthorizesFeedbackUser;

    public function report(Request $request, FeedbackItem $feedbackReport, EditText $edit): JsonResponse
    {
        abort_unless($feedbackReport->isReportedBy(FeedbackBoard::user()), 403);
        $this->authorizeFeedback('reply', $feedbackReport);

        $data = $request->validate([
            'title' => ['required', 'string', Utf8::RULE, 'max:255'],
            'description' => ['nullable', 'string', Utf8::RULE, 'max:16000'],
            ...self::rules(),
        ]);

        try {
            $stored = $edit->report($feedbackReport, $data['title'], $data['description'] ?? null, TextFormat::from($data['format']), $data['edited_at']);
        } catch (TextEditProblem $problem) {
            throw Refusal::because($problem->reason, $problem->getMessage(), TextDocument::report($feedbackReport->refresh()));
        }

        return Answer::of(TextDocument::report($stored));
    }

    public function comment(Request $request, FeedbackComment $feedbackComment, EditText $edit): JsonResponse
    {
        abort_unless($feedbackComment->author_role !== AuthorRole::Ai && $feedbackComment->isWrittenBy(FeedbackBoard::user()), 403);
        $this->authorizeComment($feedbackComment);

        $data = $request->validate([
            // Images beside the text can stand alone, as in a new comment.
            'body' => [$feedbackComment->attachments()->whereNull('inline_key')->exists() ? 'nullable' : 'required', 'string', Utf8::RULE, 'max:16000'],
            ...self::rules(),
        ], ['body.required' => __('feedback-board::feedback-board.composer.empty')]);

        try {
            $stored = $edit->comment($feedbackComment, (string) ($data['body'] ?? ''), TextFormat::from($data['format']), $data['edited_at']);
        } catch (TextEditProblem $problem) {
            throw Refusal::because($problem->reason, $problem->getMessage(), TextDocument::comment($feedbackComment->refresh()));
        }

        return Answer::of(TextDocument::comment($stored));
    }

    /** @return array<string, list<mixed>> */
    private static function rules(): array
    {
        return [
            'format' => ['required', Rule::enum(TextFormat::class)],
            'edited_at' => ['present', 'nullable', 'string'],
        ];
    }
}

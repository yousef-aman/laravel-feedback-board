<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Http\Controllers;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\{JsonResponse, Request, Response, UploadedFile};
use Illuminate\Support\Facades\{Storage, Validator};
use Symfony\Component\HttpFoundation\StreamedResponse;
use YousefAman\FeedbackBoard\Enums\PreparedReplyState;
use YousefAman\FeedbackBoard\FeedbackBoard;
use YousefAman\FeedbackBoard\Mcp\AgentAccess;
use YousefAman\FeedbackBoard\Models\FeedbackPreparedReply;
use YousefAman\FeedbackBoard\Policies\FeedbackItemPolicy;
use YousefAman\FeedbackBoard\Services\{AttachmentStorage, PendingFixImage};
use YousefAman\FeedbackBoard\Support\{Images, OutcomeReplyLock, OutcomeReplyProblem};

class FixImageController
{
    // No session and no key: the token is the only permission, so every refusal but a bad file is an empty 404.
    public function store(Request $request, string $preparedReply, AttachmentStorage $storage): Response|JsonResponse
    {
        if (! AgentAccess::outcomesOn()) {
            return self::refused();
        }

        $token = $request->query('token');
        $row = ctype_digit($preparedReply) ? FeedbackPreparedReply::find((int) $preparedReply) : null;

        if ($row === null || ! is_string($token) || $token === '' || ! self::allows($row, $token)) {
            return self::refused();
        }

        $validator = Validator::make($request->all(), ['image' => ['required', ...$storage->imageRules()]]);
        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()->get('image')], 422);
        }

        $file = $request->file('image');
        if (! $file instanceof UploadedFile) {
            return self::refused();
        }

        if (($file->guessExtension() ?? '') === '') {
            return response()->json(['errors' => [__('feedback-board::feedback-board.outcomes.image_type_unknown')]], 422);
        }

        try {
            $stored = OutcomeReplyLock::run((int) $row->feedback_item_id, function () use ($row, $token, $file): bool {
                $fresh = FeedbackPreparedReply::find($row->getKey());
                if ($fresh === null || ! self::allows($fresh, $token)) {
                    return false;
                }

                PendingFixImage::store($fresh, $file);

                return true;
            });
        } catch (LockTimeoutException) {
            return response('', 503);
        } catch (OutcomeReplyProblem) {
            return self::refused();
        }

        return $stored ? response()->json(['stored' => true]) : self::refused();
    }

    public function show(string $preparedReply): StreamedResponse
    {
        abort_unless(AgentAccess::outcomesOn(), 404);
        // Like an attachment: the browser may also hold a reporter's session.
        abort_unless(collect(app(FeedbackBoard::class)->recognisedUsers())->contains(
            fn (array $entry): bool => FeedbackItemPolicy::isDeveloper($entry['user']),
        ), 403);
        $reply = ctype_digit($preparedReply) ? FeedbackPreparedReply::find((int) $preparedReply) : null;
        abort_unless($reply !== null && $reply->hasImage() && Images::matches($reply->image_mime, $reply->image_name), 404);

        $disk = Storage::disk($reply->image_disk);
        abort_unless($disk->exists($reply->image_path), 404);

        return $disk->response($reply->image_path, $reply->image_name, [
            ...AttachmentController::IMAGE_HEADERS,
            'Content-Type' => strtolower((string) $reply->image_mime),
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private static function allows(FeedbackPreparedReply $row, string $token): bool
    {
        return $row->state === PreparedReplyState::Draft
            && $row->upload_token_hash !== null
            && $row->upload_expires_at !== null
            && $row->upload_expires_at->isFuture()
            && hash_equals($row->upload_token_hash, hash('sha256', $token));
    }

    private static function refused(): Response
    {
        return response('', 404);
    }
}

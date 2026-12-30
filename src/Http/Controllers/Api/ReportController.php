<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Http\Controllers\Api;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use YousefAman\FeedbackBoard\Support\FeedbackDatabase;
use Illuminate\Validation\Rule;
use YousefAman\FeedbackBoard\Actions\CreateFeedbackItem;
use YousefAman\FeedbackBoard\Api\Answer;
use YousefAman\FeedbackBoard\Api\Once;
use YousefAman\FeedbackBoard\Api\ReportPin;
use YousefAman\FeedbackBoard\Context\ReportContext;
use YousefAman\FeedbackBoard\Enums\FeedbackType;
use YousefAman\FeedbackBoard\Enums\TextFormat;
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Models\FeedbackItem;
use YousefAman\FeedbackBoard\Services\AttachmentStorage;
use YousefAman\FeedbackBoard\Support\Concerns\AuthorizesFeedbackUser;
use YousefAman\FeedbackBoard\Support\Ui;
use YousefAman\FeedbackBoard\Support\Utf8;

final class ReportController
{
    use AuthorizesFeedbackUser;

    public function store(Request $request, CreateFeedbackItem $create, AttachmentStorage $storage): JsonResponse
    {
        $this->authorizeFeedback('create', FeedbackItem::class);

        $data = $request->validate([
            'type' => ['required', Rule::enum(FeedbackType::class)],
            'title' => ['required', 'string', Utf8::RULE, 'max:255'],
            'description' => ['nullable', 'string', Utf8::RULE, 'max:16000'],
            'format' => ['nullable', Rule::enum(TextFormat::class)],
        ]);

        // The page is context, never input to validate: a malformed value falls back to the Referer.
        $pageUrl = $request->input('page.url');
        $url = is_string($pageUrl) && $pageUrl !== '' && mb_strlen($pageUrl) <= 2048
            ? $pageUrl
            : $request->headers->get('referer');

        $meta = [
            'url' => $url,
            'user_agent' => $request->userAgent(),
            'locale' => app()->getLocale(),
        ];

        $component = $request->input('page.inertia.component');

        // A failure here must never cost the reporter their report.
        try {
            $context = app(ReportContext::class)->collect($url, FeedbackBoard::user(), $request, is_string($component) ? $component : null);
        } catch (\Throwable $e) {
            try {
                report($e);
            } catch (\Throwable) {
            }
            $context = null;
        }

        if ($context !== null) {
            $meta['context'] = $context;
        }

        $item = Once::create($request, 'report', FeedbackItem::class, fn (Closure $remember) => FeedbackDatabase::transaction(fn () => $remember($create->handle([
            'title' => $data['title'],
            'description' => $data['description'] ?? null,
            'format' => TextFormat::from($data['format'] ?? 'plain'),
            'type' => FeedbackType::from($data['type']),
            'meta' => $meta,
        ], FeedbackBoard::user()))));

        return Answer::of([
            'id' => $item->id,
            'url' => Ui::reportsUrl($item->id),
            'attachments' => [
                'url' => route('feedback-board.api.v1.reports.attachments.store', [$item, ...ReportPin::carry($request)]),
                'max_files' => $storage->maxFiles(),
                'open_until' => $item->created_at->addMinutes(ReportAttachmentController::WINDOW_MINUTES)->toIso8601String(),
            ],
        ], 201);
    }
}

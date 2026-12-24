<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Support;

use Illuminate\Support\{Arr, Collection};
use YousefAman\FeedbackBoard\Enums\{ActivityAction, AuthorRole};
use YousefAman\FeedbackBoard\Models\{FeedbackActivity, FeedbackComment, FeedbackItem};

/** What a developer sees of one report besides its own fields. */
final class ReportDetails
{
    /**
     * Comments and activity lines, newest first. "Replied" lines are left out: the comment itself
     * is the record. Ties (same second) put comments first, then the higher id. A name is null when
     * nobody is known; a comment then shows its role.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public static function feed(FeedbackItem $item): Collection
    {
        $comments = $item->comments()->with(['attachments', 'author'])->get();
        $activities = $item->activities()->with('actor')->where('action', '!=', ActivityAction::Replied->value)->get();
        $assignees = FeedbackActivity::assigneeNames($activities);

        return $comments
            ->map(fn (FeedbackComment $comment) => [
                'kind' => 'comment',
                'model' => $comment,
                'name' => self::commentName($item, $comment),
                'at' => $comment->created_at?->getTimestamp() ?? 0,
                'rank' => 1,
                'id' => $comment->id,
            ])
            ->concat($activities->map(fn (FeedbackActivity $activity) => [
                'kind' => 'activity',
                'model' => $activity,
                'actor' => Person::name($activity->actor, $activity->actor_id),
                'assignee' => $assignees[$activity->id] ?? null,
                'at' => $activity->created_at?->getTimestamp() ?? 0,
                'rank' => 0,
                'id' => $activity->id,
            ]))
            ->sortBy([['at', 'desc'], ['rank', 'desc'], ['id', 'desc']])
            ->values();
    }

    /**
     * Captured request context (page URL, browser, locale), then the technical details. The URL
     * comes from the Referer header of the reporter's request, so it only becomes a link when it is
     * http(s).
     *
     * @return list<array{field: string, value: string, href: ?string}>
     */
    public static function context(FeedbackItem $item): array
    {
        $meta = is_array($item->meta) ? $item->meta : [];
        $rows = [];

        foreach (['url' => 'page_url', 'user_agent' => 'browser', 'locale' => 'locale'] as $key => $field) {
            $value = $meta[$key] ?? null;

            if (is_string($value) && trim($value) !== '') {
                $rows[] = ['field' => $field, 'value' => $value, 'href' => $key === 'url' ? Ui::safeUrl($value) : null];
            }
        }

        $context = $item->context() ?? [];
        $route = Arr::get($context, 'page.route.name');
        $route = is_string($route) && $route !== '' ? $route : Arr::get($context, 'page.route.uri');
        $handler = Arr::get($context, 'page.handler');

        $extra = [
            'route' => $route,
            'code' => is_array($handler) ? self::codeLocation($handler) : null,
            'frontend_file' => Arr::get($context, 'page.inertia.file'),
            'app_version' => Arr::get($context, 'app.version'),
        ];

        foreach ($extra as $field => $value) {
            if (is_string($value) && trim($value) !== '') {
                $rows[] = ['field' => $field, 'value' => $value, 'href' => null];
            }
        }

        return $rows;
    }

    /** The linked pull request, when its stored address is http(s). */
    public static function pullRequest(FeedbackItem $item): ?string
    {
        return Ui::safeUrl(($item->external_refs ?? [])['pr_url'] ?? null);
    }

    /** The author's name; a guest reporter's comment uses the report's reporter. */
    private static function commentName(FeedbackItem $item, FeedbackComment $comment): ?string
    {
        return Person::name($comment->author, $comment->author_id)
            ?? ($comment->author_role === AuthorRole::Reporter ? $item->reporterLabel() : null);
    }

    private static function codeLocation(array $handler): ?string
    {
        $file = $handler['file'] ?? null;

        if (is_string($file) && $file !== '') {
            return $file.(is_int($handler['line'] ?? null) ? ':'.$handler['line'] : '');
        }

        $class = $handler['class'] ?? null;

        if (! is_string($class) || $class === '') {
            return null;
        }

        $method = $handler['method'] ?? null;

        return $class.(is_string($method) && $method !== '' ? '@'.$method : '');
    }
}

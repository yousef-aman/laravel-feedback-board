<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Support;

use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use YousefAman\FeedbackBoard\Enums\{ActivityAction, FeedbackStatus, ReporterAnswer};
use YousefAman\FeedbackBoard\Mcp\AgentAccess;
use YousefAman\FeedbackBoard\Models\{FeedbackActivity, FeedbackItem, FeedbackPreparedReply};

/** The board's last 30 days in five numbers, from the reports it already loaded and at most two queries. */
final class BoardNumbers
{
    public const DAYS = 30;

    /**
     * @param  Collection<int, FeedbackItem>  $items  every report the board loaded, before the type filter
     * @return array{median: ?int, resolved: int, by_agent: ?int, confirmed: int, not_yet: int}  the median in seconds; by_agent is null while outcomes are off
     */
    public static function of(Collection $items): array
    {
        $since = now()->startOfSecond()->subDays(self::DAYS);
        $resolved = $items->filter(fn (FeedbackItem $item) => in_array($item->status, [FeedbackStatus::Resolved, FeedbackStatus::Closed], true)
            && $item->resolved_at?->gte($since) === true);
        $median = $resolved->map(self::lifetime(...))->median();

        return [
            'median' => $median === null ? null : (int) $median,
            'resolved' => $resolved->count(),
            'by_agent' => AgentAccess::outcomesOn() ? self::byAgent($resolved, $since) : null,
            'confirmed' => $resolved->filter(fn (FeedbackItem $item) => $item->reporterAnswer() === ReporterAnswer::Fixed)->count(),
            // whereHas applies the global scopes a host puts on the report model.
            'not_yet' => FeedbackActivity::query()
                ->where('action', ActivityAction::ReporterReopened->value)
                ->where('created_at', '>=', $since)
                ->whereHas('item')
                ->count(),
        ];
    }

    /** Seconds from creation to resolution; a report without a creation date has none. */
    private static function lifetime(FeedbackItem $item): ?int
    {
        return $item->created_at === null ? null : max(0, $item->resolved_at->getTimestamp() - $item->created_at->getTimestamp());
    }

    /** A sent reply carries the time of the resolution it made, so a later resolution by hand does not match it. */
    private static function byAgent(Collection $resolved, CarbonInterface $since): int
    {
        // Not limited to the reports' ids: a board may hold more of them than a database takes bindings.
        $replies = FeedbackPreparedReply::query()
            ->where('outcome', FeedbackStatus::Resolved->value)
            ->where('sent_at', '>=', $since)
            ->get(['feedback_item_id', 'sent_at']);
        $sent = [];

        foreach ($replies as $reply) {
            $sent[$reply->feedback_item_id][$reply->sent_at->getTimestamp()] = true;
        }

        return $resolved->filter(fn (FeedbackItem $item) => isset($sent[$item->id][$item->resolved_at->getTimestamp()]))->count();
    }
}

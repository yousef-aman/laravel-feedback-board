<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use YousefAman\FeedbackBoard\Models\FeedbackItem;

/** An app that has not run the migration has no labels, dates, members and checklists. */
final class StoresPlans
{
    public function handle(Request $request, Closure $next): mixed
    {
        abort_unless(FeedbackItem::storesPlans(), 404);

        return $next($request);
    }
}

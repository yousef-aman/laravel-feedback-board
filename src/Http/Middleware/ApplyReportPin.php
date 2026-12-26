<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use YousefAman\FeedbackBoard\Api\ReportPin;

/** Runs before authentication on the API routes, so the pinned guard decides who is signed in. */
final class ApplyReportPin
{
    public function handle(Request $request, Closure $next): mixed
    {
        $pin = ReportPin::verify($request);

        if ($pin === null) {
            return $next($request);
        }

        $previous = app()->getLocale();
        $request->attributes->set(ReportPin::ATTRIBUTE, $pin['guard']);
        $request->attributes->set(ReportPin::USER_ATTRIBUTE, $pin['user']);
        app()->setLocale($pin['locale']);

        try {
            return $next($request);
        } finally {
            app()->setLocale($previous);
        }
    }
}

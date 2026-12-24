<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use YousefAman\FeedbackBoard\Api\ReportPin;
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;

/** For whoever is signed in now, so its address carries no pin; `lang` is the language of the page that asks. */
final class ConfigController
{
    public function __invoke(Request $request): JsonResponse
    {
        $locale = app()->getLocale();
        $lang = $request->query('lang');

        if (is_string($lang) && ReportPin::isLocale($lang)) {
            app()->setLocale($lang);
        }

        try {
            return response()->json(['data' => FeedbackBoard::reportConfig()])->header('Cache-Control', 'no-store');
        } finally {
            app()->setLocale($locale);
        }
    }
}

<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Api;

use Illuminate\Http\JsonResponse;

/** Builds every answer of the API: a text stored with broken UTF-8 loses the broken characters, not the whole answer. */
final class Answer
{
    public static function of(mixed $data, int $status = 200): JsonResponse
    {
        return self::json(['data' => $data], $status);
    }

    /** @param  array<string, mixed>  $body */
    public static function json(array $body, int $status): JsonResponse
    {
        return response()->json($body, $status, [], JSON_INVALID_UTF8_SUBSTITUTE);
    }
}

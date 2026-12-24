<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Api;

use Illuminate\Contracts\Debug\ShouldntReport;
use Illuminate\Http\JsonResponse;
use RuntimeException;

/** A 409 that the screen words itself, by its code. */
final class Refusal extends RuntimeException implements ShouldntReport
{
    /** @param  array<mixed>|null  $data */
    private function __construct(private readonly string $refusal, string $message, private readonly ?array $data)
    {
        parent::__construct($message);
    }

    /** @param  array<mixed>|null  $data  the resource as it stands now */
    public static function because(string $code, string $message, ?array $data = null): self
    {
        return new self($code, $message, $data);
    }

    public function render(): JsonResponse
    {
        return response()->json([
            'message' => $this->getMessage(),
            'code' => $this->refusal,
            ...($this->data === null ? [] : ['data' => $this->data]),
        ], 409)->header('Cache-Control', 'no-store');
    }
}

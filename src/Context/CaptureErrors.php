<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Context;

use Throwable;
use YousefAman\FeedbackBoard\FeedbackBoard;

final class CaptureErrors
{
    public function __construct(private readonly ErrorBuffer $buffer, private readonly string $root) {}

    public function __invoke(Throwable $e): void
    {
        // Runs inside the host's error handling: nothing here may throw, report or log.
        try {
            if (! config('feedback-board.context.enabled', true) || ! config('feedback-board.context.errors.enabled', false)) {
                return;
            }

            $request = request();

            // Commands and queue workers have no route.
            if ($request->route() === null) {
                return;
            }

            $user = app(FeedbackBoard::class)->loadedUser();

            if ($user === null) {
                return;
            }

            $this->buffer->push($user, CapturedError::from($e, $request, $this->root));
        } catch (Throwable) {
        }
    }
}

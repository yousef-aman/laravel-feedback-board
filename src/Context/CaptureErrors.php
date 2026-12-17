<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Context;

use Illuminate\Http\Request;
use Symfony\Component\ErrorHandler\Error\FatalError;
use Throwable;
use YousefAman\FeedbackBoard\FeedbackBoard;

final class CaptureErrors
{
    private const PENDING = 'feedback-board.pending-errors';

    public function __construct(private readonly ErrorBuffer $buffer, private readonly string $root) {}

    public function __invoke(Throwable $e): void
    {
        // Terminate never runs after a fatal error, and the host's logger needs all the headroom left.
        if ($e instanceof FatalError) {
            return;
        }

        // Runs inside the host's error handling: in-memory work only, and nothing here may throw, report or log.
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

            $error = CapturedError::from($e, $request, $this->root);
            $pending = $request->attributes->get(self::PENDING);

            if (! is_array($pending)) {
                $pending = [];
                app()->terminating(fn () => $this->flush($request));
            }

            $pending[] = ['user' => $user, 'error' => $error];
            $request->attributes->set(self::PENDING, array_slice($pending, -ErrorBuffer::KEEP));
        } catch (Throwable) {
        }
    }

    private function flush(Request $request): void
    {
        try {
            $pending = $request->attributes->get(self::PENDING);
            // Laravel keeps terminating callbacks, so a later request in the same process runs this one again.
            $request->attributes->remove(self::PENDING);

            foreach (is_array($pending) ? $pending : [] as $entry) {
                $this->buffer->push($entry['user'], $entry['error']);
            }
        } catch (Throwable) {
        }
    }
}

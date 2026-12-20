<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Context;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Throwable;
use YousefAman\FeedbackBoard\FeedbackBoard;

final class ReportContext
{
    public const MAX_BYTES = 16384;

    private bool $reported = false;

    /** @return array<string, mixed>|null */
    public function collect(?string $url, ?Model $user, Request $current, ?string $inertiaComponent = null): ?array
    {
        $this->reported = false;

        try {
            if (! config('feedback-board.context.enabled', true)) {
                return null;
            }
        } catch (Throwable $e) {
            $this->fail($e);

            return null;
        }

        $context = ['v' => 1];

        $this->part($context, 'page', fn () => app(PageResolver::class)->resolve($url, $current));

        if ($inertiaComponent !== null) {
            $found = [];
            $this->part($found, 'inertia', fn () => app(InertiaPage::class)->resolve($inertiaComponent));

            if (isset($found['inertia'])) {
                $context['page'] = [...($context['page'] ?? []), 'inertia' => $found['inertia']];
            }
        }

        $this->part($context, 'app', fn () => app(AppInfo::class)->collect());

        if ($user !== null) {
            $this->part($context, 'errors', fn () => $this->errors($user));
        }

        return $this->fit($context);
    }

    /** @param array<string, mixed> $context */
    private function part(array &$context, string $key, callable $make): void
    {
        try {
            $value = $make();
        } catch (Throwable $e) {
            $this->fail($e);

            return;
        }

        if ($value !== null && $value !== []) {
            $context[$key] = $value;
        }
    }

    /** @return list<array<string, mixed>> */
    private function errors(Model $user): array
    {
        if (! config('feedback-board.context.errors.enabled', false)) {
            return [];
        }

        $recent = app(ErrorBuffer::class)->recent(
            $user,
            (int) config('feedback-board.context.errors.window', 15),
            (int) config('feedback-board.context.errors.max', 3),
        );
        $board = app(FeedbackBoard::class);
        $errors = [];

        foreach ($recent as $error) {
            $kept = $board->filterCapturedError($error);

            if ($kept !== null) {
                $errors[] = $kept;
            }
        }

        return $errors;
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function fit(array $context): array
    {
        if (! $this->tooBig($context)) {
            return $context;
        }

        if (isset($context['errors'])) {
            foreach ($context['errors'] as $i => $error) {
                unset($context['errors'][$i]['frames']);
            }
        }

        while ($this->tooBig($context) && isset($context['errors'])) {
            array_pop($context['errors']);

            if ($context['errors'] === []) {
                unset($context['errors']);
            }
        }

        return $context;
    }

    /** @param array<string, mixed> $context */
    private function tooBig(array $context): bool
    {
        $json = json_encode($context);

        return $json === false || strlen($json) >= self::MAX_BYTES;
    }

    private function fail(Throwable $e): void
    {
        if ($this->reported) {
            return;
        }

        $this->reported = true;
        try {
            report($e);
        } catch (Throwable) {
        }
    }
}

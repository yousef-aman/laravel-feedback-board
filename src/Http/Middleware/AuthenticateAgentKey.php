<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Http\Middleware;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;
use Throwable;
use YousefAman\FeedbackBoard\FeedbackBoard;
use YousefAman\FeedbackBoard\Models\FeedbackAgentKey;

class AuthenticateAgentKey
{
    public const ATTRIBUTE = 'feedback-board.agent_key';

    public function handle(Request $request, Closure $next): Response
    {
        try {
            if (! $this->authenticate($request)) {
                return $this->denied();
            }
        } catch (Throwable $e) {
            report($e);

            return $this->denied();
        }

        return $next($request);
    }

    private function authenticate(Request $request): bool
    {
        if (! preg_match('/^\s*Bearer\s+(\S+)\s*$/i', (string) $request->headers->get('Authorization'), $match)) {
            return false;
        }

        $key = FeedbackAgentKey::findByPlain($match[1]);
        $owner = $key?->owner;

        if ($key === null || ! $owner instanceof Authenticatable || ! Gate::forUser($owner)->allows('feedback-board.manage')) {
            return false;
        }

        $guard = app(FeedbackBoard::class)->agentGuardFor($owner);

        if ($guard === null) {
            return false;
        }

        Auth::shouldUse($guard);
        Auth::guard($guard)->setUser($owner);
        $request->attributes->set(self::ATTRIBUTE, $key);
        $key->touchUsed();

        return true;
    }

    private function denied(): Response
    {
        return response()->json(['message' => 'Unauthenticated.'], 401);
    }
}

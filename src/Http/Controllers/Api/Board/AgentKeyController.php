<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Http\Controllers\Api\Board;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use YousefAman\FeedbackBoard\Api\BoardDocuments;
use YousefAman\FeedbackBoard\Api\Refusal;
use YousefAman\FeedbackBoard\Enums\AgentLevel;
use YousefAman\FeedbackBoard\Models\FeedbackAgentKey;
use YousefAman\FeedbackBoard\Support\OwnAgentKeys;

final class AgentKeyController
{
    public function index(): JsonResponse
    {
        return $this->keys(OwnAgentKeys::owner());
    }

    public function store(Request $request): JsonResponse
    {
        $owner = OwnAgentKeys::owner();
        $data = $request->validate(OwnAgentKeys::rules());

        try {
            ['key' => $key, 'plain' => $plain] = FeedbackAgentKey::issue($owner, $data['name'], AgentLevel::from($data['level']));
        } catch (\LengthException) {
            throw Refusal::because('limit', __('feedback-board::feedback-board.agents.limit'));
        } catch (LockTimeoutException) {
            throw Refusal::because('busy', __('feedback-board::feedback-board.agents.busy'));
        }

        return response()->json(['data' => [
            'key' => BoardDocuments::agentKey($key),
            'plain' => $plain,
            ...OwnAgentKeys::connection($plain),
        ]], 201)->header('Cache-Control', 'no-store');
    }

    /** A string: a number too large for an integer names no key. */
    public function revoke(string $id): JsonResponse
    {
        $owner = OwnAgentKeys::owner();
        OwnAgentKeys::revoke($owner, (int) $id);

        return $this->keys($owner);
    }

    private function keys(Model $owner): JsonResponse
    {
        return response()->json(['data' => FeedbackAgentKey::ownedBy($owner)->get()->map(BoardDocuments::agentKey(...))->all()]);
    }
}

<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Livewire;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use YousefAman\FeedbackBoard\Enums\AgentLevel;
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Models\FeedbackAgentKey;
use YousefAman\FeedbackBoard\Support\{AgentKeyAccess, OwnAgentKeys};

class AgentKeys extends Component
{
    public bool $showing = false;

    public string $name = '';

    public string $level = 'notes';

    // Not public: it must stay out of the Livewire snapshot, so only the create() response carries it.
    private ?string $plain = null;

    public function open(): void
    {
        OwnAgentKeys::owner();
        $this->showing = true;
    }

    public function close(): void
    {
        $this->showing = false;
        $this->name = '';
        $this->level = 'notes';
    }

    public function create(): void
    {
        $owner = OwnAgentKeys::owner();
        $this->validate(OwnAgentKeys::rules());

        try {
            ['plain' => $plain] = FeedbackAgentKey::issue($owner, $this->name, AgentLevel::from($this->level));
        } catch (\LengthException) {
            throw ValidationException::withMessages(['name' => __('feedback-board::feedback-board.agents.limit')]);
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages(['name' => __('feedback-board::feedback-board.agents.busy')]);
        }

        $this->plain = $plain;
        $this->name = '';
        $this->level = 'notes';
    }

    public function revoke(int $id): void
    {
        OwnAgentKeys::revoke(OwnAgentKeys::owner(), $id);
    }

    public function render(): View
    {
        $user = FeedbackBoard::user();
        $allowed = AgentKeyAccess::allows($user);
        $connection = $this->plain === null ? null : OwnAgentKeys::connection($this->plain);

        return view('feedback-board::livewire.agent-keys', [
            'allowed' => $allowed,
            'keys' => $allowed && $this->showing ? FeedbackAgentKey::ownedBy($user)->get() : collect(),
            'plain' => $this->plain,
            'levels' => AgentKeyAccess::levels(),
            'command' => $connection['command'] ?? null,
            'json' => $connection['json'] ?? null,
        ]);
    }
}

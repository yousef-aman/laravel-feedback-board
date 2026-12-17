<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Livewire;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Mcp\AgentAccess;
use YousefAman\FeedbackBoard\Models\FeedbackAgentKey;

class AgentKeys extends Component
{
    public bool $showing = false;

    public string $name = '';

    // Not public: it must stay out of the Livewire snapshot, so only the create() response carries it.
    private ?string $plain = null;

    public function open(): void
    {
        $this->owner();
        $this->showing = true;
    }

    public function close(): void
    {
        $this->showing = false;
        $this->name = '';
    }

    public function create(): void
    {
        $owner = $this->owner();
        $this->validate(['name' => 'required|string|max:60']);

        try {
            ['plain' => $plain] = FeedbackAgentKey::issue($owner, $this->name);
        } catch (\LengthException) {
            throw ValidationException::withMessages(['name' => __('feedback-board::feedback-board.agents.limit')]);
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages(['name' => __('feedback-board::feedback-board.agents.busy')]);
        }

        $this->plain = $plain;
        $this->name = '';
    }

    public function revoke(int $id): void
    {
        FeedbackAgentKey::ownedBy($this->owner())->whereKey($id)->delete();
    }

    public function render(): View
    {
        $user = FeedbackBoard::user();
        $allowed = $user !== null && $this->allowed($user);
        $connection = AgentAccess::connectionName();
        $url = $allowed && $this->showing ? AgentAccess::url() : '';

        $command = $json = null;
        if ($this->plain !== null) {
            $command = AgentAccess::claudeCommand($url, $this->plain);
            $json = json_encode(
                ['mcpServers' => [$connection => ['type' => 'http', 'url' => $url, 'headers' => ['Authorization' => 'Bearer '.$this->plain]]]],
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            );
        }

        return view('feedback-board::livewire.agent-keys', [
            'allowed' => $allowed,
            'keys' => $allowed && $this->showing ? FeedbackAgentKey::ownedBy($user)->get() : collect(),
            'plain' => $this->plain,
            'command' => $command,
            'json' => $json,
        ]);
    }

    private function owner(): Model
    {
        abort_unless(AgentAccess::available(), 404);
        $user = FeedbackBoard::user();
        abort_unless($user instanceof Model && $this->allowed($user), 403);

        return $user;
    }

    // A developer on no agent guard could never authenticate with a key.
    private function allowed(\Illuminate\Contracts\Auth\Authenticatable $user): bool
    {
        return AgentAccess::available()
            && FeedbackBoard::isDeveloper($user)
            && FeedbackBoard::agentGuardFor($user) !== null;
    }
}

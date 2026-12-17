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
    public bool $open = false;

    public string $name = '';

    // The plain key lives only here, until close() or the next create(); it is never stored.
    public ?string $plain = null;

    public function open(): void
    {
        $this->owner();
        $this->open = true;
    }

    public function close(): void
    {
        $this->open = false;
        $this->plain = null;
        $this->name = '';
    }

    public function create(): void
    {
        $owner = $this->owner();
        $this->validate(['name' => 'required|string|max:60']);
        $this->plain = null;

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
        $url = $allowed && $this->open ? AgentAccess::url() : '';

        $command = $json = null;
        if ($this->plain !== null) {
            $command = "claude mcp add --transport http {$connection} {$url} --header \"Authorization: Bearer {$this->plain}\"";
            $json = json_encode(
                ['mcpServers' => [$connection => ['type' => 'http', 'url' => $url, 'headers' => ['Authorization' => 'Bearer '.$this->plain]]]],
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            );
        }

        return view('feedback-board::livewire.agent-keys', [
            'allowed' => $allowed,
            'keys' => $allowed && $this->open ? FeedbackAgentKey::ownedBy($user)->get() : collect(),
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

<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Livewire;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use YousefAman\FeedbackBoard\Enums\AgentLevel;
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Mcp\AgentAccess;
use YousefAman\FeedbackBoard\Models\{FeedbackAgentKey, FeedbackPreparedReply};

class AgentKeys extends Component
{
    public bool $showing = false;

    public string $name = '';

    public string $level = 'notes';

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
        $this->level = 'notes';
    }

    public function create(): void
    {
        $owner = $this->owner();
        $this->validate([
            'name' => 'required|string|max:60',
            'level' => ['required', Rule::in(array_map(fn (AgentLevel $l) => $l->value, $this->levels()))],
        ]);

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
        $owned = FeedbackAgentKey::ownedBy($this->owner())->whereKey($id);
        if ($owned->delete() > 0 && Schema::hasTable('feedback_prepared_replies')) {
            FeedbackPreparedReply::returnKeyApprovalsToDraft($id);
        }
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
            'levels' => $this->levels(),
            'command' => $command,
            'json' => $json,
        ]);
    }

    /** @return list<AgentLevel> */
    private function levels(): array
    {
        $ceiling = AgentAccess::ceiling();

        return array_values(array_filter(
            AgentLevel::cases(),
            fn (AgentLevel $l) => $ceiling === null ? $l === AgentLevel::Notes : $ceiling->atLeast($l),
        ));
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

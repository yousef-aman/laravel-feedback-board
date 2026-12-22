<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use LengthException;
use YousefAman\FeedbackBoard\Enums\AgentLevel;
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Mcp\AgentAccess;
use YousefAman\FeedbackBoard\Models\FeedbackAgentKey;

class AgentKeyCommand extends Command
{
    protected $signature = 'feedback-board:agent-key
        {user : The developer\'s id}
        {--guard= : A developer guard; default the first one}
        {--name=Artisan : The key\'s name}
        {--level=notes : notes, drafts or send}';

    protected $description = 'Create an agent key for a developer';

    public function handle(): int
    {
        if (! AgentAccess::available()) {
            $this->error('The MCP server needs laravel/mcp ^1.4 (composer require laravel/mcp) and FEEDBACK_BOARD_MCP=true.');

            return self::FAILURE;
        }

        $name = (string) $this->option('name');

        if ($name === '' || mb_strlen($name) > 60) {
            $this->error('The name is required and at most 60 characters.');

            return self::FAILURE;
        }

        $level = AgentLevel::tryFrom((string) $this->option('level'));

        if ($level === null) {
            $this->error('The level must be notes, drafts or send.');

            return self::FAILURE;
        }

        $ceiling = AgentAccess::ceiling() ?? AgentLevel::Notes;

        if (! $ceiling->atLeast($level)) {
            $this->error("The level \"{$level->value}\" is above this app's ceiling ({$ceiling->value}). Set FEEDBACK_BOARD_MCP_OUTCOMES to raise it.");

            return self::FAILURE;
        }

        $guards = FeedbackBoard::agentGuards();
        $guard = (string) ($this->option('guard') ?: ($guards[0] ?? ''));

        if (! in_array($guard, $guards, true)) {
            $this->error("The guard \"{$guard}\" is not a developer guard.");

            return self::FAILURE;
        }

        $id = (string) $this->argument('user');
        $user = Auth::createUserProvider(config("auth.guards.{$guard}.provider"))?->retrieveById($id);

        if (! $user instanceof Model) {
            $this->error("User {$id} was not found.");

            return self::FAILURE;
        }

        if (! $this->isDeveloper($user)) {
            $this->error("User {$id} is not a developer.");

            return self::FAILURE;
        }

        try {
            ['plain' => $plain] = FeedbackAgentKey::issue($user, $name, $level);
        } catch (LengthException) {
            $this->error("User {$id} has 10 keys. Revoke one on the board first.");

            return self::FAILURE;
        } catch (LockTimeoutException) {
            $this->error('Try again in a moment.');

            return self::FAILURE;
        }

        $this->line($plain);
        $this->line('');
        $this->line(AgentAccess::claudeCommand(AgentAccess::url(), $plain));

        return self::SUCCESS;
    }

    private function isDeveloper(Authenticatable $user): bool
    {
        return FeedbackBoard::isDeveloper($user) && FeedbackBoard::agentGuardFor($user) !== null;
    }
}

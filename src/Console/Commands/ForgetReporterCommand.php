<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Str;
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Models\FeedbackItem;

class ForgetReporterCommand extends Command
{
    protected $signature = 'feedback-board:forget-reporter
        {user : The reporter\'s id, also after the account is deleted}
        {--guard= : The guard the reporter signs in with; needed when the package has several}
        {--force : Do not ask first}';

    protected $description = 'Remove a person from the reports they sent and delete the files they attached';

    public function handle(): int
    {
        $guards = FeedbackBoard::reporterGuards();
        $guard = (string) $this->option('guard');

        if ($guard === '' && count($guards) > 1) {
            $this->error('Name the guard the user signs in with: '.implode(' or ', array_map(fn (string $name) => "--guard={$name}", $guards)).'.');

            return self::FAILURE;
        }

        $guard = $guard === '' ? ($guards[0] ?? '') : $guard;
        $id = (string) $this->argument('user');
        $reporter = FeedbackBoard::reporterOn($guard, $id);

        if ($reporter === null) {
            $this->error("The guard \"{$guard}\" is not one this package recognises.");

            return self::FAILURE;
        }

        $count = FeedbackItem::query()->ownedBy($reporter)->count();

        if ($count === 0) {
            $this->info("User {$id} has no reports.");

            return self::SUCCESS;
        }

        $reports = $count.' '.Str::plural('report', $count);

        if (! $this->option('force') && ! $this->confirm("Remove user {$id} from {$reports} and delete the files they sent? This cannot be undone.")) {
            $this->line('Nothing was changed.');

            return self::FAILURE;
        }

        $count = FeedbackBoard::forgetReporter($reporter);
        $this->info("Removed user {$id} from {$count} ".Str::plural('report', $count).'.');

        return self::SUCCESS;
    }
}

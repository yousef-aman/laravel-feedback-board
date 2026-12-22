<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Console\Commands;

use Illuminate\Console\Command;
use Throwable;
use YousefAman\FeedbackBoard\Actions\SendOutcomeReply;
use YousefAman\FeedbackBoard\Enums\{AgentLevel, FeedbackStatus, PreparedReplyState};
use YousefAman\FeedbackBoard\Mcp\AgentAccess;
use YousefAman\FeedbackBoard\Models\{FeedbackItem, FeedbackPreparedReply};
use YousefAman\FeedbackBoard\Services\FixLiveness;
use YousefAman\FeedbackBoard\Support\OutcomeReplyProblem;

class ReleaseRepliesCommand extends Command
{
    protected $signature = 'feedback-board:release-replies
        {ids?* : Report ids to send without the live check}
        {--branch= : The branch that is deployed}
        {--dry-run : Show what would be sent}';

    protected $description = 'Send approved replies whose fix is live';

    public function handle(SendOutcomeReply $send, FixLiveness $liveness): int
    {
        $ceiling = AgentAccess::ceiling();

        if ($ceiling === null) {
            $this->info('Agent outcomes are off, so nothing was sent.');

            return self::SUCCESS;
        }

        try {
            $ids = array_values(array_filter((array) $this->argument('ids'), fn ($id) => $id !== null && $id !== ''));

            if ($ids !== []) {
                foreach ($ids as $id) {
                    $this->forId((string) $id, $ceiling, $send);
                }

                return self::SUCCESS;
            }

            $query = FeedbackPreparedReply::query()
                ->where('state', PreparedReplyState::Approved->value)
                ->where('outcome', FeedbackStatus::Resolved->value)
                ->orderBy('id');
            if (! $ceiling->atLeast(AgentLevel::Send)) {
                $query->where('approved_via', 'board');
            }
            $replies = $query->get();
        } catch (Throwable $e) {
            $this->error('Could not read the prepared replies: '.class_basename($e).'.');

            return self::FAILURE;
        }

        $branch = (string) $this->option('branch');

        foreach ($replies as $reply) {
            $id = $reply->feedback_item_id;

            try {
                [$status, $reason] = $liveness->check($reply, $branch === '' ? null : $branch);
            } catch (Throwable $e) {
                $this->line("Report {$id}: failed to check ({$this->safe($e)}).");

                continue;
            }

            match ($status) {
                'live' => $this->release($reply, $send, $reason),
                'not_live' => $this->line("Report {$id}: not live yet, {$reason}."),
                default => $this->line("Report {$id}: cannot tell, {$reason}."),
            };
        }

        return self::SUCCESS;
    }

    private function forId(string $id, AgentLevel $ceiling, SendOutcomeReply $send): void
    {
        if (! ctype_digit($id) || ! FeedbackItem::query()->whereKey((int) $id)->exists()) {
            $this->line("Report {$id}: not found.");

            return;
        }

        $reply = FeedbackPreparedReply::active()->where('feedback_item_id', (int) $id)->first();

        if ($reply === null) {
            $this->line("Report {$id}: no prepared reply is waiting.");
        } elseif ($reply->state !== PreparedReplyState::Approved) {
            $this->line("Report {$id}: the reply is a draft; a person has to approve it first.");
        } elseif ($reply->approved_via === 'terminal' && ! $ceiling->atLeast(AgentLevel::Send)) {
            $this->line("Report {$id}: waiting, a terminal approval is not sent at this ceiling.");
        } else {
            $this->release($reply, $send, 'sent on request without the live check');
        }
    }

    private function release(FeedbackPreparedReply $reply, SendOutcomeReply $send, string $reason): void
    {
        $id = $reply->feedback_item_id;

        if ($this->option('dry-run')) {
            $this->line("Report {$id}: live, would send ({$reason}).");

            return;
        }

        try {
            $send->handle($reply, 'command');
            $this->line("Report {$id}: sent ({$reason}).");
        } catch (OutcomeReplyProblem $e) {
            $this->line("Report {$id}: ".match ($e->reason) {
                'not_active' => 'already sent or discarded.',
                'not_open' => 'the report is closed, so the reply was discarded.',
                'approver_gone' => 'the approver is no longer a developer, so the reply went back to draft.',
                'only_draft' => 'the reply is a draft; a person has to approve it first.',
                default => 'not sent, '.$e->reason.'.',
            });
        } catch (Throwable $e) {
            $this->line("Report {$id}: failed to send ({$this->safe($e)}).");
        }
    }

    private function safe(Throwable $e): string
    {
        return class_basename($e);
    }
}

<?php

declare(strict_types=1);

namespace YousefAman\FeedbackBoard\Livewire;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\View\View;
use Illuminate\Support\{Arr, Carbon, Collection};
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use YousefAman\FeedbackBoard\Actions\{ApplyTriageSuggestion, ApproveOutcomeReply, AssignFeedback, DiscardOutcomeReply, DispatchToRunner, EditOutcomeReply, ReplyToFeedback, RequestTriage, SendItemToGithub, SendOutcomeReply, SetPriority, TransitionStatus};
use YousefAman\FeedbackBoard\Destinations\Support\DeliveryError;
use YousefAman\FeedbackBoard\Enums\{ActivityAction, AuthorRole, FeedbackPriority, FeedbackStatus, PreparedReplyState};
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Livewire\Concerns\WithStagedUploads;
use YousefAman\FeedbackBoard\Mcp\AgentAccess;
use YousefAman\FeedbackBoard\Models\{FeedbackActivity, FeedbackComment, FeedbackItem, FeedbackPreparedReply};
use YousefAman\FeedbackBoard\Policies\FeedbackItemPolicy;
use YousefAman\FeedbackBoard\Runner\Support\RunnerGate;
use YousefAman\FeedbackBoard\Services\AttachmentStorage;
use YousefAman\FeedbackBoard\Support\{DeveloperReads, OutcomeReplyProblem, Person, ReopenedByReporter, Time, Ui};

class FeedbackDetail extends Component
{
    use WithStagedUploads;

    public FeedbackItem $item;

    /** Shared by reply() and internalNote(): the composer's mode decides which one the form calls. */
    public string $body = '';

    public string $preparedBody = '';

    public bool $editingPrepared = false;

    /** The prepared reply as this card last showed it; the buttons act on that reply only. */
    #[Locked]
    public ?string $preparedFingerprint = null;

    #[Locked]
    public bool $imagesFailed = false;

    /** When "Send to GitHub" was pressed here: the board waits for the issue, or a newer failure. */
    #[Locked]
    public ?string $githubQueuedAt = null;

    /** The status this card last drew; the status list says itself what it showed, except in views published earlier. */
    #[Locked]
    public ?string $shownStatus = null;

    /** Keys the status list: a browser keeps the option a person picked, so a status set elsewhere needs a new list. */
    #[Locked]
    public int $statusListVersion = 0;

    /** State rather than an error: Livewire drops an error like this one on the next poll. */
    #[Locked]
    public bool $moveRefused = false;

    public function mount(FeedbackItem $item): void
    {
        abort_unless(FeedbackItemPolicy::isDeveloper(FeedbackBoard::user()), 403); // hard enforcement
        $this->item = $item;
    }

    protected function guard(): void
    {
        abort_unless(FeedbackItemPolicy::isDeveloper(FeedbackBoard::user()), 403);
    }

    /** A reply the reporter sees and is notified about. */
    public function reply(ReplyToFeedback $reply, AttachmentStorage $storage): void
    {
        $this->comment($reply, $storage, internal: false);
    }

    /** A note only developers see; nobody is notified. */
    public function internalNote(ReplyToFeedback $reply, AttachmentStorage $storage): void
    {
        $this->comment($reply, $storage, internal: true);
    }

    public function assignToMe(AssignFeedback $assign): void
    {
        $this->guard();
        $assign->handle($this->item, FeedbackBoard::user(), FeedbackBoard::user());
        $this->changed();
    }

    public function unassign(AssignFeedback $assign): void
    {
        $this->guard();
        $assign->handle($this->item, null, FeedbackBoard::user());
        $this->changed();
    }

    public function setPriority(string $priority, SetPriority $action): void
    {
        $this->guard();
        $p = $priority === '' ? null : (FeedbackPriority::tryFrom($priority) ?? abort(422));
        $action->handle($this->item, $p, FeedbackBoard::user());
        $this->changed();
    }

    /** @param  ?string  $shown  the status the list showed when the developer chose; views published earlier do not send it */
    public function changeStatus(string $status, TransitionStatus $transition, ?string $shown = null): void
    {
        $this->guard();
        $s = FeedbackStatus::tryFrom($status) ?? abort(422);
        $seen = FeedbackStatus::tryFrom((string) $shown) ?? FeedbackStatus::tryFrom((string) $this->shownStatus);
        $this->moveRefused = false;
        $this->resetErrorBag('prepared');

        try {
            $transition->handle($this->item, $s, FeedbackBoard::user(), shown: $seen);
            $this->shownStatus = $this->item->status->value;
        } catch (ReopenedByReporter) {
            $this->moveRefused = true;
            $this->shownStatus = $seen?->value; // no longer the report's status, so render() draws a new list
        } catch (LockTimeoutException) {
            $this->addError('prepared', __('feedback-board::feedback-board.outcomes.busy'));
            $this->shownStatus = $s->value; // the list shows the choice, so render() draws a new list
        }

        $this->changed();
    }

    public function sendToGithub(SendItemToGithub $action): void
    {
        $this->guard();
        $action->handle($this->item, FeedbackBoard::user());
        $this->githubQueuedAt = now()->toIso8601String();
        $this->dispatch('feedback-sent-to-github'); // optimistic UI hook
    }

    public function requestTriage(RequestTriage $action): void
    {
        $this->guard();
        $action->handle($this->item, FeedbackBoard::user());
        $this->item->refresh();
        $this->dispatch('feedback-triage-requested');
    }

    public function applyTriage(string $field, ApplyTriageSuggestion $action): void
    {
        $this->guard();
        $action->handle($this->item, FeedbackBoard::user(), [$field]);
        $this->changed();
    }

    public function dispatchToRunner(DispatchToRunner $action): void
    {
        $this->guard();
        $action->handle($this->item, FeedbackBoard::user());
        $this->item->refresh();
        $this->dispatch('feedback-runner-dispatched');
    }

    public function sendPrepared(SendOutcomeReply $action): void
    {
        $this->withPrepared(fn (FeedbackPreparedReply $reply, string $seen) => $action->handle($reply, 'board', FeedbackBoard::user(), $seen));
    }

    public function approvePrepared(ApproveOutcomeReply $action): void
    {
        $this->withPrepared(fn (FeedbackPreparedReply $reply, string $seen) => $action->handle($reply, FeedbackBoard::user(), 'board', $seen));
    }

    public function editPrepared(): void
    {
        $this->guard();
        $reply = $this->currentPrepared();

        if ($reply === null) {
            $this->addError('prepared', __('feedback-board::feedback-board.outcomes.gone'));

            return;
        }

        if ($this->preparedFingerprint === null || ! hash_equals($this->preparedFingerprint, $reply->fingerprint())) {
            $this->addError('prepared', __('feedback-board::feedback-board.outcomes.changed'));

            return;
        }

        $this->resetErrorBag();
        $this->preparedBody = (string) $reply->body;
        $this->editingPrepared = true;
    }

    public function savePrepared(EditOutcomeReply $action): void
    {
        $this->withPrepared(function (FeedbackPreparedReply $reply, string $seen) use ($action): void {
            try {
                $action->handle($reply, $this->preparedBody, FeedbackBoard::user(), $seen);
            } catch (ValidationException $e) {
                $this->addError('preparedBody', (string) $e->validator->errors()->first());

                return;
            }

            $this->stopEditingPrepared();
        });
    }

    public function cancelPreparedEdit(): void
    {
        $this->guard();
        $this->stopEditingPrepared();
    }

    public function discardPrepared(DiscardOutcomeReply $action): void
    {
        $this->withPrepared(fn (FeedbackPreparedReply $reply, string $seen) => $action->handle($reply, $seen));
    }

    protected function uploadRules(): array
    {
        return app(AttachmentStorage::class)->imageRules();
    }

    public function render(): View
    {
        // Read first, then load the feed: a comment that lands in between counts as unread later.
        $user = FeedbackBoard::user();
        FeedbackItemPolicy::isDeveloper($user) && DeveloperReads::markRead($this->item, $user);

        if ($this->shownStatus !== null && $this->shownStatus !== $this->item->status->value) {
            $this->statusListVersion++;
        }

        $this->shownStatus = $this->item->status->value;
        $cover = $this->item->coverAttachment;
        $prepared = $this->currentPrepared(['preparedBy', 'approvedBy']);
        // The edit field hides the stored text and image, so an edit keeps the reply it began on.
        if (! $this->editingPrepared) {
            $this->preparedFingerprint = $prepared?->fingerprint();
        }

        return view('feedback-board::livewire.feedback-detail', [
            'uid' => 'fb-'.$this->getId(),
            // The relation filters by MIME type; isImage() also checks the extension, as on the board.
            'cover' => $cover?->isImage() ? $cover : null,
            // Every attachment, comments' and internal notes' included: this view is developer-only.
            'gallery' => $this->item->attachments()->orderBy('id')->get(),
            'feed' => $this->feed(),
            'statuses' => FeedbackStatus::cases(),
            'answer' => $this->item->reporterAnswer(),
            'priorities' => FeedbackPriority::cases(),
            'reporterName' => $this->item->reporterLabel(),
            'assigneeName' => $this->item->assignee_id !== null ? Person::name($this->item->assignee, $this->item->assignee_id) : null,
            'context' => $this->context(),
            'contextErrors' => $this->contextErrors(),
            'canAttach' => app(AttachmentStorage::class)->imageMimes() !== [],
            'canGithub' => $this->canSendToGithub(),
            'githubIssue' => $this->githubIssue(),
            'pullRequest' => $this->pullRequest(),
            'runnerPrUrl' => $this->runnerPrUrl(),
            'githubPending' => $pending = $this->githubPending(),
            'githubQueued' => $pending, // the name a card view published from a pre-release reads
            'deliveryProblems' => $this->deliveryProblems(skipGithub: $pending),
            'prepared' => $prepared,
            'preparedApprover' => $prepared?->approvedBy !== null ? Person::name($prepared->approvedBy, $prepared->approved_by_id) : null,
            'preparedAuthor' => $prepared !== null ? Person::name($prepared->preparedBy, $prepared->prepared_by_id) : null,
            'sentReplies' => $this->sentReplies(),
        ]);
    }

    private function comment(ReplyToFeedback $reply, AttachmentStorage $storage, bool $internal): void
    {
        $this->guard();
        $data = $this->validate($this->composerRules($storage), $this->composerMessages());

        $comment = $reply->handle($this->item, (string) ($data['body'] ?? ''), FeedbackBoard::user(), AuthorRole::Developer, isInternal: $internal);
        $this->imagesFailed = ! $this->storeStagedFiles($storage, $this->item, $comment);
        $this->reset('body');
        $this->changed();
    }

    /** The reply a developer may act on: none when the ceiling is off or the report is no longer open. */
    private function currentPrepared(array $with = []): ?FeedbackPreparedReply
    {
        if (! AgentAccess::outcomesOn() || ! $this->item->status->isOpen()) {
            return null;
        }

        return $this->item->preparedReply()->with($with)->first();
    }

    private function withPrepared(callable $do): void
    {
        $this->guard();
        $this->resetErrorBag('prepared');

        try {
            $reply = $this->currentPrepared() ?? throw OutcomeReplyProblem::notActive();
            $do($reply, $this->preparedFingerprint ?? throw OutcomeReplyProblem::changed());
        } catch (OutcomeReplyProblem $problem) {
            $this->addError('prepared', __('feedback-board::feedback-board.outcomes.'.(in_array($problem->reason, ['approver_gone', 'changed'], true) ? $problem->reason : 'gone')));
            $this->stopEditingPrepared();
        } catch (LockTimeoutException) {
            $this->addError('prepared', __('feedback-board::feedback-board.outcomes.busy'));
        }

        $this->changed();
    }

    private function stopEditingPrepared(): void
    {
        $this->reset('preparedBody', 'editingPrepared');
        $this->resetErrorBag('preparedBody');
    }

    /** @return Collection<int, FeedbackPreparedReply> the replies sent into this report's thread, by comment id */
    private function sentReplies(): Collection
    {
        if (! AgentAccess::outcomesOn()) {
            return collect();
        }

        return FeedbackPreparedReply::query()
            ->where('feedback_item_id', $this->item->id)
            ->where('state', PreparedReplyState::Sent->value)
            ->whereNotNull('feedback_comment_id')
            ->with('preparedBy')
            ->get()
            ->keyBy('feedback_comment_id');
    }

    /** Reloads the report and tells the board, which redraws its card. */
    private function changed(): void
    {
        $this->item->refresh();
        $this->dispatch('feedback-updated');
    }

    /**
     * Comments and activity lines, newest first. "Replied" lines are left out: the comment itself
     * is the record. Ties (same second) put comments first, then the higher id.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function feed(): Collection
    {
        $comments = $this->item->comments()->with(['attachments', 'author'])->get();
        $activities = $this->item->activities()->with('actor')->where('action', '!=', ActivityAction::Replied->value)->get();
        $assignees = FeedbackActivity::assigneeNames($activities);

        return $comments
            ->map(fn (FeedbackComment $comment) => [
                'kind' => 'comment',
                'model' => $comment,
                'name' => $this->commentName($comment),
                'at' => $comment->created_at?->getTimestamp() ?? 0,
                'rank' => 1,
                'id' => $comment->id,
            ])
            ->concat($activities->map(fn (FeedbackActivity $activity) => [
                'kind' => 'activity',
                'model' => $activity,
                'sentence' => $activity->sentence(self::isolate(Person::name($activity->actor, $activity->actor_id)), self::isolate($assignees[$activity->id] ?? null)),
                'at' => $activity->created_at?->getTimestamp() ?? 0,
                'rank' => 0,
                'id' => $activity->id,
            ]))
            ->sortBy([['at', 'desc'], ['rank', 'desc'], ['id', 'desc']])
            ->values();
    }

    /** The author's name; a guest reporter's comment uses the report's reporter, an AI comment its role. */
    private function commentName(FeedbackComment $comment): string
    {
        return Person::name($comment->author, $comment->author_id)
            ?? ($comment->author_role === AuthorRole::Reporter ? $this->item->reporterLabel() : null)
            ?? $comment->author_role->label();
    }

    /** Unicode isolates (FSI … PDI), the text form of <bdi>: a Latin name keeps its order inside an Arabic sentence. */
    private static function isolate(?string $name): ?string
    {
        return $name === null ? null : "\u{2068}{$name}\u{2069}";
    }

    /** @return array{number: int|string, url: string}|null the GitHub issue, when its stored address is http(s) */
    private function githubIssue(): ?array
    {
        $ref = ($this->item->external_refs ?? [])['github'] ?? null;
        $url = Ui::safeUrl($ref['html_url'] ?? null);
        $number = $ref['issue_number'] ?? null;

        return $url !== null && (is_int($number) || is_string($number)) ? ['number' => $number, 'url' => $url] : null;
    }

    /** The pull request address the runner block prints, or null when that block shows none. */
    private function runnerPrUrl(): ?string
    {
        $runner = ($this->item->ai_state ?? [])['runner'] ?? null;

        if (! RunnerGate::configured() || ! config('feedback-board.ingest.enabled') || ($runner['status'] ?? null) === null) {
            return null;
        }

        return $runner['pr_url'] ?? null;
    }

    /** The linked pull request, unless the runner block already shows the same address. */
    private function pullRequest(): ?string
    {
        $url = Ui::safeUrl(($this->item->external_refs ?? [])['pr_url'] ?? null);

        return $url !== null && $url === $this->runnerPrUrl() ? null : $url;
    }

    /** Sent to GitHub from here, and neither the issue nor a failure recorded since has come back. */
    private function githubPending(): bool
    {
        $queuedAt = Time::parse($this->githubQueuedAt);

        if ($queuedAt === null || isset(($this->item->external_refs ?? [])['github'])) {
            return false;
        }

        $failedAt = Time::parse(($this->item->external_refs ?? [])['github_last_error']['at'] ?? null);

        return $failedAt === null || $failedAt->lt($queuedAt);
    }

    /**
     * The destinations whose last delivery failed, as DeliveryError::describe() words them. While a
     * GitHub send is pending, GitHub's earlier failure is left out: the new attempt may succeed.
     *
     * @return list<array{text: string, when: string, at: ?string}>
     */
    private function deliveryProblems(bool $skipGithub): array
    {
        $problems = [];

        foreach ($this->item->external_refs ?? [] as $key => $record) {
            if (! is_string($key) || ! str_ends_with($key, '_last_error')) {
                continue;
            }

            $driver = substr($key, 0, -strlen('_last_error'));

            if (($driver !== 'github' || ! $skipGithub) && ($problem = DeliveryError::describe($driver, $record)) !== null) {
                $problems[] = $problem;
            }
        }

        return $problems;
    }

    /** The resource action's conditions: configured, and no issue yet. */
    private function canSendToGithub(): bool
    {
        return FeedbackItemPolicy::isDeveloper(FeedbackBoard::user())
            && (bool) config('feedback-board.destinations.github.token')
            && (bool) config('feedback-board.destinations.github.repo')
            && ! isset(($this->item->external_refs ?? [])['github']);
    }

    /**
     * Captured request context (page URL, browser, locale). The URL comes from the Referer header
     * of the reporter's request, so it only becomes a link when it is http(s).
     *
     * @return list<array{label: string, value: string, href: ?string}>
     */
    private function context(): array
    {
        $meta = is_array($this->item->meta) ? $this->item->meta : [];
        $rows = [];

        foreach (['url' => 'page_url', 'user_agent' => 'browser', 'locale' => 'locale'] as $key => $label) {
            $value = $meta[$key] ?? null;

            if (! is_string($value) || trim($value) === '') {
                continue;
            }

            $rows[] = [
                'label' => __('feedback-board::feedback-board.board.'.$label),
                'value' => $value,
                'href' => $key === 'url' ? Ui::safeUrl($value) : null,
            ];
        }

        $context = $this->item->context() ?? [];
        $route = Arr::get($context, 'page.route.name');
        $route = is_string($route) && $route !== '' ? $route : Arr::get($context, 'page.route.uri');
        $handler = Arr::get($context, 'page.handler');

        $extra = [
            'route' => $route,
            'code' => is_array($handler) ? $this->codeLocation($handler) : null,
            'frontend_file' => Arr::get($context, 'page.inertia.file'),
            'app_version' => Arr::get($context, 'app.version'),
        ];

        foreach ($extra as $label => $value) {
            if (is_string($value) && trim($value) !== '') {
                $rows[] = ['label' => __('feedback-board::feedback-board.board.'.$label), 'value' => $value, 'href' => null];
            }
        }

        return $rows;
    }

    private function codeLocation(array $handler): ?string
    {
        $file = $handler['file'] ?? null;

        if (is_string($file) && $file !== '') {
            return $file.(is_int($handler['line'] ?? null) ? ':'.$handler['line'] : '');
        }

        $class = $handler['class'] ?? null;

        if (! is_string($class) || $class === '') {
            return null;
        }

        $method = $handler['method'] ?? null;

        return $class.(is_string($method) && $method !== '' ? '@'.$method : '');
    }

    /** @return list<array{class: string, message: string, location: ?string, when: ?string, frames: list<string>}> */
    private function contextErrors(): array
    {
        $errors = $this->item->context()['errors'] ?? [];
        $out = [];

        foreach (is_array($errors) ? $errors : [] as $error) {
            if (! is_array($error) || ! is_string($error['class'] ?? null)) {
                continue;
            }

            $out[] = [
                'class' => $error['class'],
                'message' => is_string($error['message'] ?? null) ? $error['message'] : '',
                'location' => $this->fileAndLine($error),
                'when' => $this->errorTime($error['at'] ?? null),
                'frames' => $this->frameLines($error['frames'] ?? null),
            ];
        }

        return $out;
    }

    private function fileAndLine(array $entry): ?string
    {
        $file = $entry['file'] ?? null;

        if (! is_string($file) || $file === '') {
            return null;
        }

        return $file.(is_int($entry['line'] ?? null) ? ':'.$entry['line'] : '');
    }

    private function errorTime(mixed $at): ?string
    {
        if (! is_string($at) || $at === '') {
            return null;
        }

        try {
            return Carbon::parse($at)->diffForHumans($this->item->created_at);
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return list<string> */
    private function frameLines(mixed $frames): array
    {
        $lines = [];

        foreach (is_array($frames) ? $frames : [] as $frame) {
            if (! is_array($frame)) {
                continue;
            }

            $line = trim(($this->fileAndLine($frame) ?? '').'  '.(is_string($frame['call'] ?? null) ? $frame['call'] : ''));

            if ($line !== '') {
                $lines[] = $line;
            }
        }

        return $lines;
    }
}

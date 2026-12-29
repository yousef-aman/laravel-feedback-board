<?php

namespace YousefAman\FeedbackBoard\Tests\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\{Schema, Storage};
use Illuminate\Testing\TestResponse;
use Laravel\Mcp\Server;
use PHPUnit\Framework\Assert;
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Models\{FeedbackActivity, FeedbackAgentKey, FeedbackAttachment, FeedbackChecklist, FeedbackComment, FeedbackItem, FeedbackLabel, FeedbackMember, FeedbackPreparedReply, FeedbackRead, FeedbackTask};
use YousefAman\FeedbackBoard\Tests\Guards\TestClient;
use YousefAman\FeedbackBoard\Tests\TestUser;

/** Seeds tests/contract/scenario.json, and compares answers with the ones recorded next to it. */
final class ContractScenario
{
    private const FOLDER = __DIR__.'/../contract/';

    /** Lines the package writes and no answer shows, after the scenario's own ids. */
    private const REPLIED_FROM = 1000;

    /** @var array<string, Model> */
    private array $people = [];

    private function __construct(private readonly array $data) {}

    public static function seed(): self
    {
        $scenario = new self(json_decode((string) file_get_contents(self::FOLDER.'scenario.json'), true, flags: JSON_THROW_ON_ERROR));
        $scenario->configure();
        $scenario->insert();

        return $scenario;
    }

    /** For answers that show agents' work: without laravel/mcp the package keeps agents off. */
    public function needsAgents(): self
    {
        if (! class_exists(Server::class)) {
            test()->markTestSkipped('laravel/mcp is not installed.');
        }

        return $this;
    }

    /** Sign in with the person's guard: 'web' for omar and dana, 'client' for lena and yara. */
    public function person(string $key): Model
    {
        return $this->people[$key];
    }

    public function report(string $key): FeedbackItem
    {
        return FeedbackItem::findOrFail(collect($this->data['reports'])->firstWhere('key', $key)['id']);
    }

    /** Compares an answer with tests/contract/{$name}.json; UPDATE_CONTRACT=1 records it instead. */
    public static function assertRecorded(string $name, TestResponse|array|null $answer): void
    {
        $file = self::FOLDER.$name.'.json';
        $json = self::fixed($answer instanceof TestResponse ? (string) $answer->getContent() : json_encode($answer, JSON_THROW_ON_ERROR));

        if (getenv('UPDATE_CONTRACT') === '1') {
            file_put_contents($file, $json);
        }

        Assert::assertFileExists($file, 'Record the answer first: UPDATE_CONTRACT=1 vendor/bin/pest …');
        Assert::assertStringEqualsFile($file, $json);
    }

    private function configure(): void
    {
        ['app' => $app, 'settings' => $settings] = $this->data;

        Carbon::setTestNow($this->data['now']);
        app()->setLocale($app['locale']);

        config()->set([
            'app.name' => $app['name'],
            'auth.providers.users.model' => TestUser::class,
            'auth.providers.clients' => ['driver' => 'eloquent', 'model' => TestClient::class],
            'auth.guards.client' => ['driver' => 'session', 'provider' => 'clients'],
            'feedback-board.auth.guards' => $settings['guards'],
            'feedback-board.auth.developer_guards' => $settings['developer_guards'],
            'feedback-board.attachments.max_files' => $settings['attachments']['max_files'],
            'feedback-board.attachments.max_kb' => $settings['attachments']['max_kb'],
            'feedback-board.attachments.allowed_mimes' => $settings['attachments']['extensions'],
            'feedback-board.mcp.enabled' => true,
            'feedback-board.mcp.outcomes' => $settings['agents']['highest_level'],
        ]);

        $developers = collect($this->data['people'])->where('developer', true)->pluck('email')->all();
        FeedbackBoard::resolveDevelopersUsing(fn ($user) => in_array($user->email, $developers, true));

        if (! Schema::hasTable('clients')) {
            Schema::create('clients', function ($t) {
                $t->id(); $t->string('name')->nullable(); $t->string('email')->nullable();
            });
        }

        Storage::fake($this->disk());
    }

    private function insert(): void
    {
        foreach ($this->data['people'] as $row) {
            $class = $row['guard'] === 'web' ? TestUser::class : TestClient::class;
            $this->people[$row['key']] = $class::create(['id' => $row['id'], 'name' => $row['name'], 'email' => $row['email']]);
        }

        array_map($this->insertReport(...), $this->data['reports']);
        array_map($this->insertComment(...), $this->data['comments']);
        array_map($this->insertAttachment(...), $this->data['attachments']);
        array_map($this->insertActivity(...), $this->data['activities']);
        array_map($this->insertAgentKey(...), $this->data['agent_keys']);
        array_map($this->insertPreparedReply(...), $this->data['prepared_replies']);
        array_map($this->insertRead(...), $this->data['reads']);
        array_map($this->insertLabel(...), $this->data['labels']);
        array_map($this->insertMember(...), $this->data['members']);
        array_map($this->insertChecklist(...), $this->data['checklists']);
    }

    private function insertReport(array $row): void
    {
        $reporter = $row['reporter'] === null ? null : $this->people[$row['reporter']];

        $this->store(new FeedbackItem, [
            'id' => $row['id'],
            'type' => $row['type'],
            'status' => $row['status'],
            'priority' => $row['priority'],
            'title' => $row['title'],
            'description' => $row['description'],
            'description_format' => $row['description_format'] ?? null,
            'edited_at' => $row['edited_at'] ?? null,
            'due_on' => $row['due_on'] ?? null,
            ...$this->morph('reporter', $row['reporter']),
            'reporter_name' => $reporter?->name,
            'reporter_email' => $reporter?->email,
            ...$this->morph('assignee', $row['assignee']),
            'meta' => $this->meta($row['context'] ?? []),
            'external_refs' => $row['pull_request'] === null ? null : ['pr_url' => $row['pull_request']],
            'resolved_at' => $row['resolved_at'],
            'reporter_activity_at' => $row['activity_at'],
            'reporter_read_at' => $row['read_at'],
            'reporter_answer' => $row['answer'],
            'reporter_answered_at' => $row['answered_at'],
            'created_at' => $row['created_at'],
            'updated_at' => $row['activity_at'],
        ]);
    }

    /** What the package stores of the page a report came from. */
    private function meta(array $context): array
    {
        $at = strrpos($context['code'] ?? '', ':');
        $file = $context['frontend_file'] ?? null;

        $page = array_filter([
            'route' => isset($context['route']) ? ['name' => $context['route']] : null,
            'handler' => $at === false ? null : ['kind' => 'controller', 'file' => substr($context['code'], 0, $at), 'line' => (int) substr($context['code'], $at + 1)],
            'inertia' => $file === null ? null : ['component' => pathinfo($file, PATHINFO_FILENAME), 'file' => $file],
        ]);
        $technical = array_filter([
            'page' => $page,
            'app' => isset($context['app_version']) ? ['version' => $context['app_version']] : null,
        ]);

        return array_filter([
            'url' => $context['page_url'] ?? null,
            'user_agent' => $context['browser'] ?? null,
            'locale' => $context['locale'] ?? null,
            'context' => $technical === [] ? null : ['v' => 1, ...$technical],
        ]);
    }

    private function insertComment(array $row): void
    {
        $this->store(new FeedbackComment, [
            'id' => $row['id'],
            'feedback_item_id' => $row['report'],
            ...$this->morph('author', $row['author']),
            'author_role' => $row['role'],
            'body' => $row['body'],
            'body_format' => $row['body_format'] ?? null,
            'edited_at' => $row['edited_at'] ?? null,
            'is_internal' => $row['internal'],
            'created_at' => $row['created_at'],
            'updated_at' => $row['created_at'],
        ]);

        $this->store(new FeedbackActivity, [
            'id' => self::REPLIED_FROM + $row['id'],
            'feedback_item_id' => $row['report'],
            ...$this->morph('actor', $row['author']),
            'action' => 'replied',
            'properties' => ['is_internal' => $row['internal']],
            'created_at' => $row['created_at'],
        ]);
    }

    private function insertAttachment(array $row): void
    {
        $this->store(new FeedbackAttachment, [
            'id' => $row['id'],
            'feedback_item_id' => $row['report'],
            'feedback_comment_id' => $row['comment'],
            'disk' => $this->disk(),
            'path' => $this->file($row['report'], 'attachment-'.$row['id'], $row['name']),
            'original_name' => $row['name'],
            'mime' => $row['mime'],
            'size' => $row['size'],
            'inline_key' => $row['inline_key'] ?? null,
            'created_at' => $row['created_at'],
            'updated_at' => $row['created_at'],
        ]);
    }

    private function insertActivity(array $row): void
    {
        $byStatus = in_array($row['action'], ['created', 'status_changed'], true);
        $assignee = $this->morph('assignee', $row['assignee'] ?? $row['member'] ?? null);

        $this->store(new FeedbackActivity, [
            'id' => $row['id'],
            'feedback_item_id' => $row['report'],
            ...$this->morph('actor', $row['actor']),
            'action' => $row['action'] === 'unassigned' ? 'assigned' : $row['action'],
            'from_status' => $byStatus ? $row['from'] : null,
            'to_status' => $byStatus ? $row['to'] : null,
            'properties' => match ($row['action']) {
                'assigned', 'unassigned', 'member_added', 'member_removed' => $assignee,
                'priority_changed', 'type_changed', 'due_changed' => ['from' => $row['from'], 'to' => $row['to']],
                'reporter_reopened' => ['comment_id' => $row['comment']],
                default => null,
            },
            'created_at' => $row['created_at'],
        ]);
    }

    private function insertAgentKey(array $row): void
    {
        $this->store(new FeedbackAgentKey, [
            'id' => $row['id'],
            ...$this->morph('owner', $row['owner']),
            'name' => $row['name'],
            'level' => $row['level'],
            'key_hash' => hash('sha256', 'contract key '.$row['id']),
            'last_used_at' => $row['last_used_at'],
            'created_at' => $row['created_at'],
            'updated_at' => $row['last_used_at'] ?? $row['created_at'],
        ]);
    }

    private function insertPreparedReply(array $row): void
    {
        $key = FeedbackAgentKey::findOrFail($row['key']);
        $image = $row['image'];

        $this->store(new FeedbackPreparedReply, [
            'id' => $row['id'],
            'feedback_item_id' => $row['report'],
            'state' => $row['state'],
            'outcome' => $row['outcome'],
            'body' => $row['body'],
            'agent_key_id' => $key->id,
            'agent_key_name' => $key->name,
            'prepared_by_type' => $key->owner_type,
            'prepared_by_id' => $key->owner_id,
            ...$this->morph('approved_by', $row['approved_by']),
            'approved_via' => $row['approved_by'] === null ? null : 'board',
            'approved_at' => $row['approved_at'],
            'sent_via' => $row['sent_at'] === null ? null : 'board',
            'sent_at' => $row['sent_at'],
            'feedback_comment_id' => $row['comment'],
            'image_disk' => $image === null ? null : $this->disk(),
            'image_path' => $image === null ? null : $this->file($row['report'], 'prepared-'.$row['id'], $image['name']),
            'image_name' => $image['name'] ?? null,
            'image_mime' => $image['mime'] ?? null,
            'image_size' => $image['size'] ?? null,
            'created_at' => $row['created_at'],
            'updated_at' => $row['approved_at'] ?? $row['created_at'],
        ]);
    }

    private function insertRead(array $row): void
    {
        $this->store(new FeedbackRead, [
            'feedback_item_id' => $row['report'],
            ...$this->morph('reader', $row['reader']),
            'read_at' => $row['read_at'],
        ]);
    }

    /** @return array<string, string|int|null> */
    private function insertLabel(array $row): void
    {
        $this->store($label = new FeedbackLabel, ['id' => $row['id'], 'name' => $row['name'], 'color' => $row['color']]);
        FeedbackItem::findMany($row['reports'])->each(fn (FeedbackItem $item) => $item->labels()->attach($label));
    }

    private function insertMember(array $row): void
    {
        $this->store(new FeedbackMember, ['feedback_item_id' => $row['report'], ...$this->morph('member', $row['person'])]);
    }

    private function insertChecklist(array $row): void
    {
        $this->store(new FeedbackChecklist, ['id' => $row['id'], 'feedback_item_id' => $row['report'], 'title' => $row['title']]);

        foreach ($row['tasks'] as $index => $task) {
            $this->store(new FeedbackTask, ['feedback_checklist_id' => $row['id'], 'position' => $index + 1, ...$task]);
        }
    }

    private function morph(string $relation, ?string $person): array
    {
        $model = $person === null ? null : $this->people[$person];

        return [$relation.'_type' => $model?->getMorphClass(), $relation.'_id' => $model?->getKey()];
    }

    private function disk(): string
    {
        return config('feedback-board.attachments.disk');
    }

    private function file(int $report, string $id, string $name): string
    {
        $path = config('feedback-board.attachments.directory')."/{$report}/{$id}.".pathinfo($name, PATHINFO_EXTENSION);
        Storage::disk($this->disk())->put($path, $id);

        return $path;
    }

    private function store(Model $model, array $columns): void
    {
        $model->forceFill($columns)->saveQuietly();
    }

    /** The answer as it is recorded: what the app's key, address or the package's version changes becomes a fixed word. */
    private static function fixed(string $json): string
    {
        $scenario = json_decode((string) file_get_contents(self::FOLDER.'scenario.json'));
        $words = [
            '/\buser=[0-9a-f]+/' => 'user=USER',
            '/\bsignature=[0-9a-f]{64}/' => 'signature=SIGNATURE',
            '/(\/assets\/(?:stylesheet|editor)\?id=)\w+/' => '$1VERSION',
            '/\b[0-9a-f]{64}\b/' => 'HASH',
            '/\bfbk_\w{48}\b/' => 'fbk_KEY',
        ];
        $fix = function (mixed $value) use (&$fix, $words, $scenario): mixed {
            if (is_string($value)) {
                return preg_replace(array_keys($words), $words, str_replace(url('/'), $scenario->app->url, $value));
            }

            if (is_object($value)) {
                return (object) array_map($fix, get_object_vars($value));
            }

            return is_array($value) ? array_map($fix, $value) : $value;
        };

        return json_encode($fix(json_decode($json, flags: JSON_THROW_ON_ERROR)), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
    }
}

<?php

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\{DB, Storage};
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Models\{FeedbackActivity, FeedbackAgentKey, FeedbackAttachment, FeedbackChecklist, FeedbackComment, FeedbackItem, FeedbackLabel, FeedbackMember, FeedbackPreparedReply, FeedbackTask};
use YousefAman\FeedbackBoard\Tests\TestUser;

/** Part of every value that only developers, or another reporter, may see. */
const HIDDEN_WORD = 'HIDDEN';

/** @return list<string> the columns that hold the word */
function hiddenColumns(): array
{
    $found = [];

    foreach (['users', 'feedback_items', 'feedback_comments', 'feedback_attachments', 'feedback_activities', 'feedback_agent_keys', 'feedback_prepared_replies', 'feedback_labels', 'feedback_checklists', 'feedback_tasks'] as $table) {
        foreach (DB::table($table)->get() as $row) {
            foreach (array_filter((array) $row, fn ($value) => str_contains((string) $value, HIDDEN_WORD)) as $column => $value) {
                $found["{$table}.{$column}"] = true;
            }
        }
    }

    ksort($found);

    return array_keys($found);
}

function plant(string $class, array $columns): object
{
    $model = (new $class)->forceFill($columns);
    $model->saveQuietly();

    return $model;
}

beforeEach(function () {
    Storage::fake('local');
    $this->travelTo('2026-10-31 12:00:00');
    FeedbackBoard::resolveDevelopersUsing(fn ($user) => str_contains($user->name, 'team'));

    $team = TestUser::create(['name' => 'HIDDEN team', 'email' => 'HIDDEN-team@x.com']);
    $yara = TestUser::create(['name' => 'HIDDEN reporter', 'email' => 'HIDDEN-reporter@x.com']);
    $this->lena = TestUser::create(['name' => 'Lena', 'email' => 'lena@x.com']);
    $by = fn (string $relation) => [$relation.'_type' => $team->getMorphClass(), $relation.'_id' => $team->getKey()];

    FeedbackItem::factory()->for($yara, 'reporter')->create(['title' => 'HIDDEN title', 'description' => 'HIDDEN description']);

    $this->item = FeedbackItem::factory()->for($this->lena, 'reporter')->create([
        'status' => 'resolved',
        'resolved_at' => '2026-10-31 09:00:00',
        'priority' => 'urgent',
        'project' => 'HIDDEN project',
        'due_on' => '2026-11-05',
        ...$by('assignee'),
        'meta' => [
            'url' => 'https://app.test/orders',
            'user_agent' => 'HIDDEN browser',
            'locale' => 'HIDDEN locale',
            'context' => [
                'v' => 1,
                'page' => [
                    'route' => ['name' => 'HIDDEN.route'],
                    'handler' => ['kind' => 'controller', 'file' => 'app/HIDDEN.php', 'line' => 12],
                    'inertia' => ['component' => 'HIDDEN', 'file' => 'resources/js/HIDDEN.vue'],
                ],
                'app' => ['version' => 'HIDDEN version'],
                'errors' => [['class' => 'HIDDEN\Exception', 'message' => 'HIDDEN error']],
            ],
        ],
    ]);
    $this->item->forceFill([
        'external_refs' => ['pr_url' => 'https://git.test/HIDDEN/pull/7', 'github' => ['url' => 'https://git.test/HIDDEN/issues/7']],
        'ai_state' => ['triage' => ['summary' => 'HIDDEN summary'], 'runner' => ['branch' => 'HIDDEN-branch']],
    ])->save();

    $comment = fn (array $columns) => plant(FeedbackComment::class, ['feedback_item_id' => $this->item->id, 'author_role' => 'developer', 'is_internal' => false, ...$by('author'), ...$columns]);
    $file = fn (?FeedbackComment $on, string $name) => plant(FeedbackAttachment::class, ['feedback_item_id' => $this->item->id, 'feedback_comment_id' => $on?->id, 'disk' => 'local', 'path' => "HIDDEN/{$name}", 'original_name' => $name, 'mime' => 'image/png', 'size' => 9]);

    $file($comment(['body' => 'Try it again now.']), 'after.png');
    $file($comment(['body' => 'HIDDEN note', 'is_internal' => true]), 'HIDDEN-file.png');
    $comment(['body' => 'HIDDEN agent note', 'is_internal' => true, 'author_role' => 'ai']);
    $this->mine = plant(FeedbackComment::class, ['feedback_item_id' => $this->item->id, 'author_role' => 'reporter', 'is_internal' => false, 'body' => 'Thanks', 'author_type' => $this->lena->getMorphClass(), 'author_id' => $this->lena->getKey()]);

    plant(FeedbackActivity::class, ['feedback_item_id' => $this->item->id, ...$by('actor'), 'action' => 'priority_changed', 'properties' => ['to' => 'HIDDEN']]);
    $key = plant(FeedbackAgentKey::class, [...$by('owner'), 'name' => 'HIDDEN laptop', 'level' => 'send', 'key_hash' => 'HIDDEN hash']);
    plant(FeedbackPreparedReply::class, [
        'feedback_item_id' => $this->item->id, 'state' => 'approved', 'outcome' => 'resolved', 'body' => 'HIDDEN prepared reply',
        'agent_key_id' => $key->id, 'agent_key_name' => $key->name, ...$by('prepared_by'), ...$by('approved_by'), 'approved_via' => 'board', 'approved_at' => now(),
        'image_disk' => 'local', 'image_path' => 'HIDDEN/fix.png', 'image_name' => 'HIDDEN-fix.png', 'image_mime' => 'image/png', 'image_size' => 9,
    ]);
    $this->item->labels()->attach(plant(FeedbackLabel::class, ['name' => 'HIDDEN label', 'color' => 'red']));
    plant(FeedbackMember::class, ['feedback_item_id' => $this->item->id, ...$by('member')]);
    $list = plant(FeedbackChecklist::class, ['feedback_item_id' => $this->item->id, 'title' => 'HIDDEN checklist']);
    plant(FeedbackTask::class, ['feedback_checklist_id' => $list->id, 'text' => 'HIDDEN task', 'position' => 1]);

    $this->actingAs($this->lena);
});

it('hides the word in every field that only developers see', function () {
    expect(hiddenColumns())->toBe([
        'feedback_activities.properties',
        'feedback_agent_keys.key_hash',
        'feedback_agent_keys.name',
        'feedback_attachments.original_name',
        'feedback_attachments.path',
        'feedback_checklists.title',
        'feedback_comments.body',
        'feedback_items.ai_state',
        'feedback_items.description',
        'feedback_items.external_refs',
        'feedback_items.meta',
        'feedback_items.project',
        'feedback_items.title',
        'feedback_labels.name',
        'feedback_prepared_replies.agent_key_name',
        'feedback_prepared_replies.body',
        'feedback_prepared_replies.image_name',
        'feedback_prepared_replies.image_path',
        'feedback_tasks.text',
        'users.email',
        'users.name',
    ]);
});

it('gives a reporter none of it', function (Closure $ask) {
    $answer = $ask->call($this);
    $json = is_array($answer) ? json_encode($answer) : $answer->getContent();
    $keys = array_filter(array_keys(Arr::dot(json_decode($json, true))), fn (string $key) => ! str_contains($key, 'strings.'));

    expect($json)->not->toContain(HIDDEN_WORD)->not->toContain('urgent')->not->toContain('2026-11-05')
        ->and($keys)->not->toBeEmpty()->each->not->toMatch('/priority|assignee|internal|reporter_|author|actor|context|external|prepared|agent|meta|labels|due_on|member|task|checklist/');
})->with([
    'the button\'s configuration' => [fn () => $this->getJson(route('feedback-board.api.v1.config'))->assertOk()],
    'the button\'s configuration in a page' => [fn () => FeedbackBoard::reportConfig()],
    'the screen\'s configuration in a page' => [fn () => FeedbackBoard::reportsConfig()],
    'a new report' => [fn () => $this->postJson(route('feedback-board.api.v1.reports.store'), ['type' => 'bug', 'title' => 'Save fails'])->assertCreated()],
    'the list' => [fn () => $this->getJson(route('feedback-board.api.v1.reports.index'))->assertOk()],
    'a report' => [fn () => $this->getJson(route('feedback-board.api.v1.reports.show', $this->item))->assertOk()],
    'a reply' => [fn () => $this->postJson(route('feedback-board.api.v1.reports.replies.store', $this->item), ['body' => 'Hello'])->assertCreated()],
    'an answer' => [fn () => $this->postJson(route('feedback-board.api.v1.reports.answer.store', $this->item), ['fixed' => false, 'note' => 'No', 'asked_at' => '2026-10-31T09:00:00Z'])->assertOk()],
    'a late answer' => [fn () => $this->postJson(route('feedback-board.api.v1.reports.answer.store', $this->item), ['fixed' => true, 'asked_at' => '2026-10-30T09:00:00Z'])->assertConflict()],
    'an image on a comment' => [fn () => $this->post(route('feedback-board.api.v1.comments.attachments.store', $this->mine), ['file' => UploadedFile::fake()->image('a.png')])->assertCreated()],
]);

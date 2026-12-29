<?php

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use YousefAman\FeedbackBoard\Actions\SendOutcomeReply;
use YousefAman\FeedbackBoard\Enums\{ActivityAction, AuthorRole, FeedbackPriority, FeedbackStatus, PreparedReplyState};
use YousefAman\FeedbackBoard\Models\{FeedbackActivity, FeedbackComment, FeedbackItem, FeedbackPreparedReply, FeedbackRead};
use YousefAman\FeedbackBoard\Tests\TestUser;

function openOnBoard(FeedbackItem $item): TestResponse
{
    return test()->getJson(route('feedback-board.api.v1.board.reports.show', $item))->assertOk();
}

function logged(FeedbackItem $item, ActivityAction $action, ?TestUser $actor = null, array $attributes = []): int
{
    return FeedbackActivity::create([
        'feedback_item_id' => $item->id, 'action' => $action, 'actor_type' => $actor?->getMorphClass(), 'actor_id' => $actor?->id, ...$attributes,
    ])->id;
}

beforeEach(function () {
    $this->travelTo('2026-10-31 12:00:00');
    config()->set('feedback-board.authorization.developer_resolver', fn ($user) => $user->email !== 'reporter@x.com');
    $this->dev = TestUser::create(['name' => 'Dana', 'email' => 'dana@x.com']);
    $this->actingAs($this->dev);
});

it('gives the whole report as values', function () {
    $item = FeedbackItem::factory()->create([
        'title' => 'Save does nothing', 'description' => "Twice.\nNothing.", 'status' => FeedbackStatus::InReview, 'priority' => FeedbackPriority::Urgent,
        'reporter_name' => null, 'reporter_email' => 'rania@x.com', 'reporter_answer' => 'not_fixed', 'reporter_answered_at' => now(),
        'assignee_type' => $this->dev->getMorphClass(), 'assignee_id' => $this->dev->id,
    ]);
    $note = FeedbackComment::factory()->for($item, 'item')->create([
        'author_role' => AuthorRole::Developer, 'author_type' => $this->dev->getMorphClass(), 'author_id' => $this->dev->id, 'is_internal' => true, 'body' => 'See the **log**.',
    ]);
    $files = [];
    foreach ([['screen.png', 'image/png', null], ['log.txt', 'text/plain', null], ['trace.png', 'image/png', $note->id]] as [$name, $mime, $comment]) {
        $id = $item->attachments()->create(['feedback_comment_id' => $comment, 'disk' => 'local', 'path' => $name, 'original_name' => $name, 'mime' => $mime, 'size' => 512])->id;
        $files[$name] = [
            'id' => $id, 'name' => $name, 'url' => route('feedback-board.attachments.show', $id), 'image' => $mime === 'image/png',
            'size' => 512, 'key' => null, 'created_at' => '2026-10-31T12:00:00+00:00',
        ];
    }

    openOnBoard($item)->assertHeader('Cache-Control', 'no-store, private')->assertExactJson(['data' => [
        'id' => $item->id, 'type' => 'bug', 'title' => 'Save does nothing', 'description' => "Twice.\nNothing.",
        'format' => 'plain', 'edited_at' => null, 'editable' => false,
        'status' => 'in_review', 'priority' => 'urgent', 'created_at' => '2026-10-31T12:00:00+00:00',
        'reporter' => 'rania@x.com', 'assignee' => 'Dana', 'answer' => 'not_fixed',
        'cover' => $files['screen.png'],
        'attachments' => array_values($files),
        'context' => [], 'pull_request' => null,
        'feed' => [[
            'kind' => 'comment', 'id' => $note->id, 'role' => 'developer', 'name' => 'Dana', 'internal' => true, 'body' => 'See the **log**.',
            'format' => 'plain', 'edited_at' => null, 'editable' => true,
            'created_at' => '2026-10-31T12:00:00+00:00', 'attachments' => [$files['trace.png']], 'written_by' => null,
        ]],
        'prepared' => null,
        'labels' => [], 'due_on' => null, 'members' => [], 'checklists' => [],
    ]]);
});

it('draws no cover of a file whose name is not an image\'s', function () {
    $item = FeedbackItem::factory()->create();
    $item->attachments()->create(['disk' => 'local', 'path' => 'a', 'original_name' => 'page.html', 'mime' => 'image/png', 'size' => 1]);

    openOnBoard($item)->assertJsonPath('data.cover', null)->assertJsonPath('data.attachments.0.image', false);
});

it('lists comments and activity newest first, comments before activity of the same second', function () {
    $item = FeedbackItem::factory()->create();
    $created = logged($item, ActivityAction::Created);
    $comments = FeedbackComment::factory()->for($item, 'item')->count(2)->create()->pluck('id')->all();
    logged($item, ActivityAction::Replied);
    $this->travel(1)->minutes();
    $later = logged($item, ActivityAction::PriorityChanged, attributes: ['properties' => ['from' => null, 'to' => 'low']]);

    $feed = openOnBoard($item)->json('data.feed');

    expect(array_map(fn (array $entry) => [$entry['kind'], $entry['id']], $feed))
        ->toBe([['activity', $later], ['comment', $comments[1]], ['comment', $comments[0]], ['activity', $created]]);
});

it('says what each activity did in values, not in words', function (ActivityAction $action, array $attributes, array $values) {
    $sara = TestUser::create(['name' => 'Sara', 'email' => 'sara@x.com']);
    $attributes = json_decode(str_replace('"sara"', (string) $sara->id, json_encode($attributes)), true);
    $item = FeedbackItem::factory()->create();
    $id = logged($item, $action, $this->dev, $attributes);

    openOnBoard($item)->assertJsonPath('data.feed', [[
        'kind' => 'activity', 'id' => $id, 'action' => $action->value, 'actor' => 'Dana', 'from' => null, 'to' => null, 'assignee' => null,
        'created_at' => '2026-10-31T12:00:00+00:00', ...$values,
    ]]);
})->with([
    'created' => [ActivityAction::Created, ['to_status' => 'new'], []],
    'a move' => [ActivityAction::StatusChanged, ['from_status' => 'new', 'to_status' => 'closed'], ['from' => 'new', 'to' => 'closed']],
    'a move from an unknown status' => [ActivityAction::StatusChanged, ['to_status' => 'closed'], ['to' => 'closed']],
    'assigned' => [ActivityAction::Assigned, ['properties' => ['assignee_id' => 'sara', 'assignee_type' => TestUser::class]], ['assignee' => 'Sara']],
    'assigned to someone who is gone' => [ActivityAction::Assigned, ['properties' => ['assignee_id' => 99, 'assignee_type' => TestUser::class]], ['assignee' => '#99']],
    'assigned, in an old entry' => [ActivityAction::Assigned, [], []],
    'unassigned' => [ActivityAction::Assigned, ['properties' => ['assignee_id' => null, 'assignee_type' => null]], ['action' => 'unassigned']],
    'a due date' => [ActivityAction::DueChanged, ['properties' => ['from' => null, 'to' => '2026-11-05']], ['to' => '2026-11-05']],
    'no due date' => [ActivityAction::DueChanged, ['properties' => ['from' => '2026-11-05', 'to' => null]], []],
    'a member' => [ActivityAction::MemberAdded, ['properties' => ['assignee_id' => 'sara', 'assignee_type' => TestUser::class]], ['assignee' => 'Sara']],
    'a member who is gone' => [ActivityAction::MemberRemoved, ['properties' => ['assignee_id' => 99, 'assignee_type' => TestUser::class]], ['assignee' => '#99']],
    'a priority' => [ActivityAction::PriorityChanged, ['properties' => ['from' => 'low', 'to' => 'high']], ['to' => 'high']],
    'no priority' => [ActivityAction::PriorityChanged, ['properties' => ['from' => 'low', 'to' => null]], []],
    'a type' => [ActivityAction::TypeChanged, ['properties' => ['from' => 'bug', 'to' => 'feature']], ['to' => 'feature']],
    'confirmed' => [ActivityAction::ReporterConfirmed, [], []],
    'reopened' => [ActivityAction::ReporterReopened, ['properties' => ['comment_id' => 4]], []],
]);

it('names nobody where nobody is known', function () {
    $item = FeedbackItem::factory()->create(['reporter_name' => 'Rania']);
    logged($item, ActivityAction::Created);
    foreach (AuthorRole::cases() as $role) {
        FeedbackComment::factory()->for($item, 'item')->create(['author_role' => $role]);
    }

    $feed = collect(openOnBoard($item)->json('data.feed'));

    // The reporter is known from the report itself.
    expect($feed->where('kind', 'comment')->pluck('name', 'role')->all())->toBe(['ai' => null, 'developer' => null, 'reporter' => 'Rania'])
        ->and($feed->firstWhere('kind', 'activity')['actor'])->toBeNull();
});

it('gives the captured context field by field, with a link only for a web address', function (string $url, ?string $href) {
    $item = FeedbackItem::factory()->create(['meta' => [
        'url' => $url, 'user_agent' => 'Mozilla/5.0', 'locale' => 'ar',
        'context' => [
            'page' => [
                'route' => ['name' => 'orders.show', 'uri' => 'orders/{order}'],
                'handler' => ['file' => 'app/Http/Controllers/OrderController.php', 'line' => 12],
                'inertia' => ['file' => 'resources/js/pages/orders/show.tsx'],
            ],
            'app' => ['version' => '4f2a9c1'],
        ],
    ]]);

    openOnBoard($item)->assertJsonPath('data.context', [
        ['field' => 'page_url', 'value' => $url, 'href' => $href],
        ['field' => 'browser', 'value' => 'Mozilla/5.0', 'href' => null],
        ['field' => 'locale', 'value' => 'ar', 'href' => null],
        ['field' => 'route', 'value' => 'orders.show', 'href' => null],
        ['field' => 'code', 'value' => 'app/Http/Controllers/OrderController.php:12', 'href' => null],
        ['field' => 'frontend_file', 'value' => 'resources/js/pages/orders/show.tsx', 'href' => null],
        ['field' => 'app_version', 'value' => '4f2a9c1', 'href' => null],
    ]);
})->with([
    'https' => ['https://app.test/orders/7', 'https://app.test/orders/7'],
    'a script' => ['javascript:alert(1)', null],
    'a path' => ['/orders/7', null],
]);

it('gives the pull request whenever the report has a safe one', function (?array $refs, ?array $runner, ?string $expected) {
    config()->set('feedback-board.runner', ['enabled' => true, 'endpoint' => 'https://runner.test', 'secret' => 's'] + config('feedback-board.runner'));
    config()->set('feedback-board.ingest.enabled', true);
    $item = FeedbackItem::factory()->create();
    $item->forceFill(['external_refs' => $refs, 'ai_state' => $runner === null ? null : ['runner' => $runner]])->save();

    openOnBoard($item)->assertJsonPath('data.pull_request', $expected);
})->with([
    'none' => [null, null, null],
    'linked' => [['pr_url' => 'https://github.com/a/b/pull/7'], null, 'https://github.com/a/b/pull/7'],
    'linked by the runner too' => [['pr_url' => 'https://github.com/a/b/pull/7'], ['status' => 'completed', 'pr_url' => 'https://github.com/a/b/pull/7'], 'https://github.com/a/b/pull/7'],
    'known to the runner only' => [null, ['status' => 'completed', 'pr_url' => 'https://github.com/a/b/pull/8'], 'https://github.com/a/b/pull/8'],
    'not a web address' => [['pr_url' => 'javascript:alert(1)'], ['status' => 'completed', 'pr_url' => 'data:text/html,x'], null],
]);

it('gives the prepared reply with who wrote and approved it', function () {
    onCeiling('drafts');
    $key = draftsKey(TestUser::create(['name' => 'Sara', 'email' => 'sara@x.com']), 'laptop');
    $reply = prepare($item = openReport(), 'Fixed in **2.1**.', $key);

    openOnBoard($item)->assertJsonPath('data.prepared', [
        'state' => 'draft', 'outcome' => 'resolved', 'body' => 'Fixed in **2.1**.', 'image_url' => null,
        'written_by' => ['name' => 'Sara', 'key' => 'laptop'], 'approved_by' => null, 'fingerprint' => $reply->fingerprint(),
    ]);

    approve($reply, $this->dev);

    $prepared = openOnBoard($item)->json('data.prepared');
    expect($prepared)->toMatchArray(['state' => 'approved', 'approved_by' => 'Dana'])
        ->and($prepared['fingerprint'])->toBe($reply->fresh()->fingerprint());
});

it('names no approver whose account is gone', function () {
    onCeiling('drafts');
    $reply = prepare($item = openReport(), 'Fixed.');
    approve($reply, $sara = TestUser::create(['name' => 'Sara', 'email' => 'sara@x.com']));
    $sara->delete();

    openOnBoard($item)->assertJsonPath('data.prepared.state', 'approved')->assertJsonPath('data.prepared.approved_by', null);
});

it('gives the address of the prepared reply\'s image', function () {
    $reply = replyWithImage();

    $url = openOnBoard($reply->item)->json('data.prepared.image_url');

    expect($url)->toStartWith(route('feedback-board.prepared-replies.image', $reply).'?v=');
    $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/png');
});

it('gives no prepared reply once the report has ended, or while agents may not end one', function () {
    onCeiling('drafts');
    $reply = prepare($item = openReport(), 'Fixed.');

    config()->set('feedback-board.mcp.outcomes', 'off');
    openOnBoard($item)->assertJsonPath('data.prepared', null);

    config()->set('feedback-board.mcp.outcomes', 'drafts');
    FeedbackItem::whereKey($item->id)->update(['status' => 'closed']);
    openOnBoard($item)->assertJsonPath('data.prepared', null);
    expect($reply->fresh()->state->isActive())->toBeTrue();
});

it('says which comment an agent wrote', function () {
    onCeiling('drafts');
    $key = draftsKey(TestUser::create(['name' => 'Sara', 'email' => 'sara@x.com']), 'laptop');
    $item = openReport();
    $own = FeedbackComment::factory()->for($item, 'item')->create(['author_role' => AuthorRole::Developer]);
    $sent = app(SendOutcomeReply::class)->handle(approve(prepare($item, 'Fixed.', $key), $this->dev), 'board');

    $comments = collect(openOnBoard($item)->json('data.feed'))->where('kind', 'comment')->keyBy('id');

    expect($comments[$sent->id])->toMatchArray(['name' => 'Dana', 'written_by' => ['name' => 'Sara', 'key' => 'laptop']])
        ->and($comments[$own->id]['written_by'])->toBeNull();
});

it('marks the report read for the developer who opened it, and no other report or person', function () {
    [$opened, $other] = FeedbackItem::factory()->count(2)->create(['created_at' => now()->subDay()])->all();
    $news = fn (TestUser $dev) => array_column($this->actingAs($dev)->getJson(route('feedback-board.api.v1.board.show'))->json('data.reports'), 'news', 'id');
    $sara = TestUser::create(['name' => 'Sara', 'email' => 'sara@x.com']);
    [$news($this->dev), $news($sara)]; // both have their baseline
    $this->travel(1)->minutes();
    foreach ([$opened, $other] as $item) {
        FeedbackComment::factory()->for($item, 'item')->create();
    }

    $this->actingAs($this->dev);
    openOnBoard($opened);

    expect(array_map(fn (array $card) => $card['unread'], $news($this->dev)))->toBe([$other->id => 1, $opened->id => 0])
        ->and(array_map(fn (array $card) => $card['unread'], $news($sara)))->toBe([$other->id => 1, $opened->id => 1])
        ->and(FeedbackRead::whereNotNull('feedback_item_id')->sole())->feedback_item_id->toBe($opened->id)->reader_id->toBe($this->dev->id);
});

it('leaves a comment unread that lands while the report is being read', function () {
    $item = FeedbackItem::factory()->create();
    $landed = false;
    DB::listen(function (QueryExecuted $query) use ($item, &$landed) {
        if (! $landed && preg_match('/ from .feedback_comments/', $query->sql) === 1) {
            $landed = true;
            $this->travel(2)->seconds();
            FeedbackComment::factory()->for($item, 'item')->create(['author_role' => 'reporter']);
        }
    });

    expect(openOnBoard($item)->json('data.feed'))->toBe([])
        ->and($this->getJson(route('feedback-board.api.v1.board.show'))->json('data.reports.0.news.unread'))->toBe(1);
});

it('runs the same number of queries for 3 comments and for 12', function () {
    onCeiling('drafts');
    $item = openReport();
    $add = function (int $count) use ($item): void {
        foreach (range(1, $count) as $n) {
            $comment = FeedbackComment::factory()->for($item, 'item')->create([
                'author_role' => AuthorRole::Developer, 'author_type' => $this->dev->getMorphClass(), 'author_id' => $this->dev->id,
            ]);
            $item->attachments()->create(['feedback_comment_id' => $comment->id, 'disk' => 'local', 'path' => 'a', 'original_name' => 'a.png', 'mime' => 'image/png', 'size' => 1]);
            FeedbackPreparedReply::create([
                'feedback_item_id' => $item->id, 'feedback_comment_id' => $comment->id, 'state' => PreparedReplyState::Sent, 'outcome' => 'resolved', 'body' => 'Fixed.',
                'agent_key_name' => 'laptop', 'prepared_by_type' => $this->dev->getMorphClass(), 'prepared_by_id' => $this->dev->id,
            ]);
            logged($item, ActivityAction::Assigned, $this->dev, ['properties' => ['assignee_id' => $this->dev->id, 'assignee_type' => $this->dev->getMorphClass()]]);
        }
    };
    $queries = function () use ($item): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        openOnBoard($item);
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    $add(3);
    $queries(); // the first one also looks at the table's columns
    $three = $queries();
    $add(9);

    expect($item->comments()->count())->toBe(12)->and($queries())->toBe($three);
});

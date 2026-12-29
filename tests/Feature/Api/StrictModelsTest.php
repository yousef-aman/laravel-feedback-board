<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\{Notification, Route, Storage};
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Models\{FeedbackAgentKey, FeedbackComment, FeedbackItem, FeedbackLabel};
use YousefAman\FeedbackBoard\Support\Team;
use YousefAman\FeedbackBoard\Tests\TestUser;

afterEach(fn () => Model::shouldBeStrict(false));

it('answers everywhere in an app with strict models', function (bool $agents) {
    Storage::fake('local');
    Notification::fake();
    $agents ? onCeiling('drafts') : config()->set('feedback-board.mcp.enabled', false);
    config()->set('auth.providers.users.model', TestUser::class);
    if (! Route::has('feedback-board.mcp')) {
        Route::post('feedback-board/mcp', fn () => null)->name('feedback-board.mcp');
        Route::getRoutes()->refreshNameLookups();
    }
    FeedbackBoard::resolveDevelopersUsing(fn ($user) => $user->name === 'Dana');
    $lena = TestUser::create(['name' => 'Lena']);
    $dana = TestUser::create(['name' => 'Dana']);
    $report = fn (array $attributes = []) => FeedbackItem::factory()->for($lena, 'reporter')->create($attributes)->id;
    $commentBy = fn (TestUser $author, string $role) => FeedbackComment::factory()->for(FeedbackItem::find($report()), 'item')->for($author, 'author')->create(['author_role' => $role])->id;
    $prepared = fn () => $agents ? prepare(FeedbackItem::find($report()), 'Fixed.', draftsKey($dana)) : null;
    $image = fn () => UploadedFile::fake()->image('a.png');
    $act = fn (?object $reply, array $body = []) => [$dana, [$reply?->feedback_item_id ?? $report()], ['fingerprint' => $reply?->fingerprint() ?? 'seen', ...$body]];
    $commentBy($lena, 'reporter');
    $planned = $report();
    $label = FeedbackLabel::create(['name' => 'Phones', 'color' => 'gray'])->id;
    $list = FeedbackItem::find($planned)->checklists()->create(['title' => 'Now']);
    $task = $list->tasks()->create(['text' => 'Ask', 'position' => 1]);

    $requests = [
        'config' => [$lena, [], []],
        'reports.index' => [$lena, [], []],
        'reports.show' => [$lena, [$report()], []],
        'reports.store' => [$lena, [], ['type' => 'bug', 'title' => 'Save fails']],
        'reports.attachments.store' => [$lena, [$report()], ['file' => $image()]],
        'reports.replies.store' => [$lena, [$report()], ['body' => 'Any news?', 'file' => $image()]],
        'reports.answer.store' => [$lena, [$report(['status' => 'resolved', 'resolved_at' => now()])], ['fixed' => '0', 'asked_at' => now()->toIso8601String(), 'note' => 'Not on my phone.']],
        'reports.edit' => [$lena, [$report()], ['title' => 'Save fails twice', 'description' => 'In **both** tabs.', 'format' => 'markdown', 'edited_at' => null]],
        'comments.edit' => [$dana, [$commentBy($dana, 'developer')], ['body' => 'Which *browser*?', 'format' => 'markdown', 'edited_at' => null]],
        'comments.attachments.store' => [$dana, [$commentBy($dana, 'developer')], ['file' => $image()]],
        'board.moves.store' => [$dana, [], ['report' => $report(), 'status' => 'in_review', 'shown' => 'new']],
        'board.reports.status' => [$dana, [$report()], ['status' => 'resolved', 'shown' => 'new']],
        'board.reports.priority' => [$dana, [$report()], ['priority' => 'high']],
        'board.reports.assignee' => [$dana, [$report()], ['assignee' => 'me']],
        'board.reports.comments.store' => [$dana, [$report()], ['body' => 'Which browser?', 'internal' => '0', 'file' => $image()]],
        'board.reports.prepared.send' => $act($prepared()),
        'board.reports.prepared.approve' => $act($prepared()),
        'board.reports.prepared.edit' => $act($prepared(), ['body' => 'Fixed in 2.1.']),
        'board.reports.prepared.discard' => $act($prepared()),
        'board.team' => [$dana, [], []],
        'board.labels.store' => [$dana, [], ['name' => 'Phones', 'color' => 'red']],
        'board.labels.update' => [$dana, [$label], ['name' => 'Tablets', 'color' => 'blue']],
        'board.reports.labels' => [$dana, [$planned], ['on' => '1', 'label' => $label]],
        'board.reports.due' => [$dana, [$planned], ['due_on' => '2026-10-31']],
        'board.reports.members' => [$dana, [$planned], ['member' => Team::key($dana->getMorphClass(), $dana->id), 'on' => '1']],
        'board.reports.checklists.store' => [$dana, [$planned], ['title' => 'Later']],
        'board.reports.checklists.update' => [$dana, [$planned, $list->id], ['title' => 'First']],
        'board.reports.tasks.store' => [$dana, [$planned, $list->id], ['text' => 'Ask Lena']],
        'board.reports.tasks.update' => [$dana, [$planned, $task->id], ['done' => '1', 'text' => 'Ask her']],
        'board.reports.tasks.move' => [$dana, [$planned, $task->id], ['checklist' => $list->id]],
        'board.reports.show' => [$dana, [$planned], []],
        'board.show' => [$dana, [], []],
        'board.reports.tasks.delete' => [$dana, [$planned, $task->id], []],
        'board.reports.checklists.delete' => [$dana, [$planned, $list->id], []],
        'board.labels.delete' => [$dana, [$label], []],
        'agent-keys.index' => [$dana, [], []],
        'agent-keys.store' => [$dana, [], ['name' => 'phone', 'level' => 'notes']],
        'agent-keys.revoke' => [$dana, [$agents ? FeedbackAgentKey::first()->id : 1], []],
    ];
    $routes = collect(Route::getRoutes()->getRoutesByName())->filter(fn ($route, string $name) => str_starts_with($name, 'feedback-board.api.v1.'));
    expect(array_keys($requests))->toEqualCanonicalizing($routes->keys()->map(fn (string $name) => substr($name, strlen('feedback-board.api.v1.')))->all());

    Model::shouldBeStrict();

    foreach ($requests as $name => [$person, $parameters, $body]) {
        $answer = $this->actingAs($person)->call($routes['feedback-board.api.v1.'.$name]->methods()[0], route('feedback-board.api.v1.'.$name, $parameters), $body);

        expect($answer->status())->toBe(match (true) {
            ! $agents && str_starts_with($name, 'agent-keys.') => 404,
            ! $agents && str_contains($name, '.prepared.') => 409,
            str_ends_with($name, '.store') && ! in_array($name, ['board.moves.store', 'reports.answer.store'], true) => 201,
            default => 200,
        }, $name.': '.$answer->exception?->getMessage());
    }
})->with(['with agents' => true, 'without agents' => false]);

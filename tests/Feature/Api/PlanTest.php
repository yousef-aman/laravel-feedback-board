<?php

use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\{DB, Notification, Schema};
use Illuminate\Testing\TestResponse;
use YousefAman\FeedbackBoard\Actions\{EditChecklists, EditLabels};
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Mcp\Support\ReportPresenter;
use YousefAman\FeedbackBoard\Models\{FeedbackActivity, FeedbackChecklist, FeedbackItem, FeedbackLabel, FeedbackMember, FeedbackTask};
use YousefAman\FeedbackBoard\Support\Team;
use YousefAman\FeedbackBoard\Tests\TestUser;

function plan(string $name, array $parameters = [], array $body = []): TestResponse
{
    return test()->postJson(route('feedback-board.api.v1.board.'.$name, $parameters), $body);
}

function memberKey(TestUser $user): string
{
    return Team::key($user->getMorphClass(), $user->id);
}

/** @return list<string> */
function feedActions(): array
{
    return FeedbackActivity::orderBy('id')->get()->map(fn (FeedbackActivity $activity) => $activity->action->value)->all();
}

beforeEach(function () {
    Schema::enableForeignKeyConstraints();
    // The migrations are rolled back in an order that fails while foreign keys are on.
    $this->beforeApplicationDestroyed(fn () => Schema::disableForeignKeyConstraints());
    Notification::fake();
    $this->travelTo('2026-10-31 12:00:00');
    FeedbackBoard::resolveDevelopersUsing(fn ($user) => $user->name !== 'Lena');
    $this->dana = TestUser::create(['name' => 'Dana', 'email' => 'dana@x.com']);
    $this->item = FeedbackItem::factory()->create()->fresh();
    $this->actingAs($this->dana);
});

describe('the due date', function () {
    it('is set, changed and removed, and each change is a line of the activity', function () {
        plan('reports.due', [$this->item], ['due_on' => '2026-11-05'])->assertOk()->assertJsonPath('data.due_on', '2026-11-05')
            ->assertJsonPath('data.feed.0.action', 'due_changed')->assertJsonPath('data.feed.0.to', '2026-11-05');
        plan('reports.due', [$this->item], ['due_on' => '2026-11-05'])->assertOk();
        plan('reports.due', [$this->item], ['due_on' => null])->assertOk()->assertJsonPath('data.due_on', null)->assertJsonPath('data.feed.0.to', null);

        expect(FeedbackActivity::orderBy('id')->pluck('properties')->all())->toEqual([['from' => null, 'to' => '2026-11-05'], ['from' => '2026-11-05', 'to' => null]]);
        Notification::assertNothingSent();
    });

    it('takes a day only', function (mixed $day) {
        plan('reports.due', [$this->item], ['due_on' => $day])->assertUnprocessable()->assertJsonValidationErrorFor('due_on');
    })->with(['tomorrow', '2026-02-30', '2026-11-05T10:00:00Z', '0026-11-05', '0000-00-00', [['2026-11-05']]]);

    it('asks for the field, so an empty body removes nothing', function () {
        plan('reports.due', [$this->item])->assertUnprocessable();
    });

    it('is overdue when the day has passed and the work has not ended', function (string $day, string $status, bool $overdue) {
        $this->item->forceFill(['due_on' => $day, 'status' => $status])->save();

        expect($this->item->fresh()->isOverdue())->toBe($overdue);
    })->with([
        'yesterday' => ['2026-10-30', 'new', true],
        'today' => ['2026-10-31', 'in_progress', false],
        'yesterday, resolved' => ['2026-10-30', 'resolved', false],
    ]);

    it('reads as a day in the app\'s language', function (string $locale, string $line) {
        app()->setLocale($locale);
        plan('reports.due', [$this->item], ['due_on' => '2026-11-05'])->assertOk();

        expect(FeedbackActivity::sole()->sentence('Dana'))->toBe($line);
    })->with([
        ['en', 'Dana set the due date to Nov 5, 2026'],
        ['ar', 'حدّد Dana تاريخ الاستحقاق: 5 نوفمبر 2026'],
    ]);
});

describe('labels', function () {
    it('belong to the board: one is made, changed and deleted for every report', function () {
        $id = plan('labels.store', body: ['name' => 'Phones', 'color' => 'red'])->assertCreated()->json('data.id');
        plan('reports.labels', [$this->item], ['label' => $id, 'on' => true])->assertOk()->assertJsonPath('data.labels', [$id]);
        plan('reports.labels', [$this->item], ['label' => $id, 'on' => true])->assertOk()->assertJsonPath('data.labels', [$id]);

        plan('labels.update', [$id], ['name' => 'Tablets', 'color' => 'blue'])->assertOk()->assertExactJson(['data' => [['id' => $id, 'name' => 'Tablets', 'color' => 'blue']]]);
        expect($this->getJson(route('feedback-board.api.v1.board.show'))->json('data'))
            ->labels->toBe([['id' => $id, 'name' => 'Tablets', 'color' => 'blue']])
            ->reports->{0}->labels->toBe([$id]);

        plan('labels.delete', [$id])->assertOk()->assertExactJson(['data' => []]);
        plan('labels.delete', [$id])->assertOk();
        expect($this->item->labels()->count())->toBe(0)->and(feedActions())->toBe([]);
    });

    it('come off one report and stay on the others', function () {
        $label = FeedbackLabel::create(['name' => 'Phones', 'color' => 'red']);
        $other = FeedbackItem::factory()->create();
        $this->item->labels()->attach($label);
        $other->labels()->attach($label);

        plan('reports.labels', [$this->item], ['label' => $label->id, 'on' => false])->assertOk()->assertJsonPath('data.labels', []);

        expect($other->labels()->count())->toBe(1);
    });

    it('need a name and one of the colours', function (array $body, string $field) {
        plan('labels.store', body: $body)->assertUnprocessable()->assertJsonValidationErrorFor($field);
        expect(FeedbackLabel::count())->toBe(0);
    })->with([
        [['color' => 'red'], 'name'],
        [['name' => ' ', 'color' => 'red'], 'name'],
        [['name' => str_repeat('a', 51), 'color' => 'red'], 'name'],
        [['name' => "\xFF", 'color' => 'red'], 'name'],
        [['name' => 'Phones', 'color' => '#ff0000'], 'color'],
    ]);

    it('refuse one that is gone, with the state as it is now', function () {
        plan('reports.labels', [$this->item], ['label' => 7, 'on' => true])->assertConflict()
            ->assertJsonPath('code', 'gone')->assertJsonPath('data.id', $this->item->id)->assertJsonPath('data.labels', []);
        plan('labels.update', [7], ['name' => 'Tablets', 'color' => 'blue'])->assertConflict()->assertJsonPath('data', []);
        plan('reports.labels', [$this->item], ['label' => 7, 'on' => false])->assertOk();
        $this->postJson(route('feedback-board.api.v1.board.labels.delete', '99999999999999999999'))->assertOk();
    });
});

describe('members', function () {
    it('are the developers the app notifies, those who opened the board, and the one who asks', function () {
        [$omar, $sara, $left, $lena, $unseen] = array_map(fn (string $name) => TestUser::create(['name' => $name]), ['Omar', 'sara', 'Left', 'Lena', 'Unseen']);
        FeedbackBoard::notifyDevelopersUsing(fn () => [$omar, (new AnonymousNotifiable)->route('mail', 'team@x.com'), $this->dana, $lena]);
        foreach ([$sara, $left] as $visitor) {
            $this->actingAs($visitor)->getJson(route('feedback-board.api.v1.board.show'))->assertOk();
        }
        $left->delete();

        $team = $this->actingAs($this->dana)->getJson(route('feedback-board.api.v1.board.team'))->assertOk()->json('data');

        expect($team)->toBe([
            ['key' => memberKey($this->dana), 'name' => 'Dana'],
            ['key' => memberKey($omar), 'name' => 'Omar'],
            ['key' => memberKey($sara), 'name' => 'sara'],
        ]);
    });

    it('are put on a report and taken off, once each, and nobody is written to', function () {
        $omar = TestUser::create(['name' => 'Omar']);
        FeedbackBoard::notifyDevelopersUsing(fn () => [$omar]);

        foreach ([1, 2] as $time) {
            plan('reports.members', [$this->item], ['member' => memberKey($omar), 'on' => true])->assertOk()
                ->assertJsonPath('data.members', [['key' => memberKey($omar), 'name' => 'Omar']]);
        }
        expect($this->item->activities()->sole()->sentence('Dana', 'Omar'))->toBe('Dana added Omar');

        foreach ([1, 2] as $time) {
            plan('reports.members', [$this->item], ['member' => memberKey($omar), 'on' => false])->assertOk()->assertJsonPath('data.members', []);
        }
        expect(feedActions())->toBe(['member_added', 'member_removed']);
        Notification::assertNothingSent();
    });

    it('can be taken off after they have left the team or the app', function () {
        $omar = TestUser::create(['name' => 'Omar']);
        FeedbackMember::create(['feedback_item_id' => $this->item->id, 'member_type' => $omar->getMorphClass(), 'member_id' => $omar->id]);
        $omar->delete();

        $this->getJson(route('feedback-board.api.v1.board.reports.show', $this->item))->assertJsonPath('data.members.0.name', '#'.$omar->id);
        plan('reports.members', [$this->item], ['member' => memberKey($omar), 'on' => false])->assertOk()->assertJsonPath('data.members', []);
    });

    it('are never a reporter, nor anybody the request names', function (Closure $key) {
        $lena = TestUser::create(['name' => 'Lena']);
        FeedbackBoard::notifyDevelopersUsing(fn () => [$lena]);

        plan('reports.members', [$this->item], ['member' => $key($lena), 'on' => true])->assertConflict()->assertJsonPath('code', 'gone');
        expect(FeedbackMember::count())->toBe(0);
    })->with([[fn (TestUser $lena) => memberKey($lena)], [fn (TestUser $lena) => TestUser::class.':'.$lena->id]]);
});

describe('checklists', function () {
    beforeEach(function () {
        $this->list = $this->item->checklists()->create(['title' => 'Now']);
        $this->tasks = array_map(fn (int $n) => $this->list->tasks()->create(['text' => 'Task '.$n, 'position' => $n])->id, [1, 2, 3]);
    });

    it('are added, named and deleted with their tasks', function () {
        plan('reports.checklists.store', [$this->item], ['title' => 'Later'])->assertCreated()->assertJsonPath('data.checklists.1', ['id' => 2, 'title' => 'Later', 'tasks' => []]);
        plan('reports.checklists.update', [$this->item, $this->list], ['title' => 'First'])->assertOk()->assertJsonPath('data.checklists.0.title', 'First');
        plan('reports.checklists.delete', [$this->item, $this->list])->assertOk()->assertJsonCount(1, 'data.checklists');
        plan('reports.checklists.delete', [$this->item, $this->list])->assertOk();

        expect(FeedbackTask::count())->toBe(0)->and(feedActions())->toBe([]);
    });

    it('take a task at the end, and its text and mark change one at a time', function () {
        $task = plan('reports.tasks.store', [$this->item, $this->list], ['text' => 'Ask <b>Lena</b>'])->assertCreated()->json('data.checklists.0.tasks.3');
        expect($task)->toBe(['id' => 4, 'text' => 'Ask <b>Lena</b>', 'done' => false]);

        plan('reports.tasks.update', [$this->item, 4], ['done' => true])->assertOk()->assertJsonPath('data.checklists.0.tasks.3', ['id' => 4, 'text' => 'Ask <b>Lena</b>', 'done' => true]);
        plan('reports.tasks.update', [$this->item, 4], ['text' => 'Ask her'])->assertOk()->assertJsonPath('data.checklists.0.tasks.3', ['id' => 4, 'text' => 'Ask her', 'done' => true]);
        plan('reports.tasks.delete', [$this->item, 4])->assertOk()->assertJsonCount(3, 'data.checklists.0.tasks');
        plan('reports.tasks.delete', [$this->item, 4])->assertOk();
    });

    it('order their tasks as they are dragged, also from one list to another', function (string $to, ?int $above, ?int $below, array $now, array $later) {
        $other = $this->item->checklists()->create(['title' => 'Later']);
        foreach ([1, 2] as $n) {
            $other->tasks()->create(['text' => 'Other '.$n, 'position' => $n]);
        }

        $lists = plan('reports.tasks.move', [$this->item, 1], ['checklist' => $to === 'now' ? $this->list->id : $other->id, 'above' => $above, 'below' => $below])->assertOk()->json('data.checklists');

        expect([array_column($lists[0]['tasks'], 'id'), array_column($lists[1]['tasks'], 'id')])->toBe([$now, $later]);
    })->with([
        'below one' => ['now', 2, 3, [2, 1, 3], [4, 5]],
        'to the end' => ['now', 3, null, [2, 3, 1], [4, 5]],
        'above one' => ['now', null, 2, [1, 2, 3], [4, 5]],
        'to the start of another list' => ['later', null, 4, [2, 3], [1, 4, 5]],
        'between two of another list' => ['later', 4, 5, [2, 3], [4, 1, 5]],
        'below one that is gone' => ['later', 99, 5, [2, 3], [4, 1, 5]],
        'with no neighbour left' => ['later', 99, 98, [2, 3], [4, 5, 1]],
        'next to itself' => ['now', 1, 1, [2, 3, 1], [4, 5]],
    ]);

    it('are found in their own report only', function (string $name, array $parameters, array $body) {
        $other = FeedbackItem::factory()->create();
        $theirs = $other->checklists()->create(['title' => 'Theirs']);
        $task = $theirs->tasks()->create(['text' => 'Their task', 'position' => 1]);
        $ids = ['list' => $theirs->id, 'task' => $task->id, 'mine' => $this->tasks[0]];
        $filled = fn (array $values) => array_map(fn ($value) => $ids[$value] ?? $value, $values);
        $before = FeedbackTask::orderBy('id')->get()->toArray();

        plan('reports.'.$name, [$this->item, ...$filled($parameters)], $filled($body))->assertStatus(str_ends_with($name, 'delete') ? 200 : 409);

        expect(FeedbackTask::orderBy('id')->get()->toArray())->toBe($before)->and($theirs->fresh()->title)->toBe('Theirs');
    })->with([
        ['checklists.update', ['list'], ['title' => 'Mine']],
        ['checklists.delete', ['list'], []],
        ['tasks.store', ['list'], ['text' => 'Mine']],
        ['tasks.update', ['task'], ['done' => true]],
        ['tasks.move', ['mine'], ['checklist' => 'list']],
        ['tasks.move', ['task'], ['checklist' => 1]],
        ['tasks.delete', ['task'], []],
    ]);

    it('need words', function (string $name, array $body, string $field) {
        plan('reports.'.$name, [$this->item, ...($name === 'checklists.store' ? [] : [$this->list])], $body)->assertUnprocessable()->assertJsonValidationErrorFor($field);
    })->with([
        ['checklists.store', ['title' => ''], 'title'],
        ['checklists.store', ['title' => str_repeat('a', 121)], 'title'],
        ['tasks.store', ['text' => ' '], 'text'],
        ['tasks.store', ['text' => str_repeat('a', 501)], 'text'],
        ['tasks.update', ['text' => null], 'text'],
        ['tasks.update', ['done' => 'maybe'], 'done'],
    ]);

    it('show how much is done on the card', function () {
        plan('reports.tasks.update', [$this->item, $this->tasks[1]], ['done' => true])->assertOk();

        expect($this->getJson(route('feedback-board.api.v1.board.show'))->json('data.reports.0.tasks'))->toBe(['done' => 1, 'total' => 3]);
    });
});

it('holds the report first, so that nothing goes while something is put in it', function (Closure $change) {
    $list = $this->item->checklists()->create(['title' => 'Fix']);
    $label = FeedbackLabel::create(['name' => 'Phones', 'color' => 'red']);
    DB::enableQueryLog();

    $change($this->item, $list->id, $label->id);

    expect(DB::getQueryLog()[0]['query'])->toStartWith('update '.DB::getQueryGrammar()->wrapTable('feedback_items').' set ');
})->with([
    'a label' => [fn (FeedbackItem $item, int $list, int $label) => app(EditLabels::class)->put($item, $label, true)],
    'a task' => [fn (FeedbackItem $item, int $list) => app(EditChecklists::class)->addTask($item, $list, 'Ask')],
    'a list that goes' => [fn (FeedbackItem $item, int $list) => app(EditChecklists::class)->delete($item, $list)],
]);

it('goes with its report', function () {
    $label = FeedbackLabel::create(['name' => 'Phones', 'color' => 'red']);
    $this->item->labels()->attach($label);
    $this->item->members()->create(['member_type' => $this->dana->getMorphClass(), 'member_id' => $this->dana->id]);
    $this->item->checklists()->create(['title' => 'Now'])->tasks()->create(['text' => 'Ask', 'position' => 1]);

    $this->item->delete();

    expect([FeedbackMember::count(), FeedbackChecklist::count(), FeedbackTask::count(), FeedbackLabel::count()])->toBe([0, 0, 0, 1]);
});

it('tells an agent the labels, the day and the checklists, and leaves out what is not set', function () {
    expect(ReportPresenter::present($this->item))->not->toHaveKeys(['labels', 'due_on', 'checklists']);

    $this->item->labels()->attach(FeedbackLabel::create(['name' => 'Phones', 'color' => 'red']));
    $this->item->forceFill(['due_on' => '2026-11-05'])->save();
    $this->item->checklists()->create(['title' => 'Now'])->tasks()->create(['text' => 'Ask', 'position' => 1]);

    expect(ReportPresenter::present($this->item->fresh()))
        ->labels->toBe(['Phones'])
        ->due_on->toBe('2026-11-05')
        ->checklists->toBe([['title' => 'Now', 'tasks' => [['text' => 'Ask', 'done' => false]]]]);
});

it('stays out of the way in an app that has not run the migration', function () {
    $migration = require __DIR__.'/../../../database/migrations/create_feedback_plan_tables.php';
    $migration->down();
    $migration->down();

    expect($this->getJson(route('feedback-board.api.v1.board.show'))->assertOk()->json('data'))
        ->labels->toBe([])->reports->{0}->toMatchArray(['labels' => [], 'due_on' => null, 'members' => [], 'tasks' => null])
        ->and(FeedbackBoard::boardConfig()['planning'])->toBeFalse()
        ->and(ReportPresenter::present($this->item->fresh()))->not->toHaveKey('due_on');
    $this->getJson(route('feedback-board.api.v1.board.reports.show', $this->item))->assertOk()->assertJsonPath('data.checklists', []);
    plan('reports.due', [$this->item], ['due_on' => '2026-11-05'])->assertNotFound();
    plan('labels.store', body: ['name' => 'Phones', 'color' => 'red'])->assertNotFound();
    $this->item->fresh()->delete();

    $migration->up();
    expect(Schema::hasColumn('feedback_items', 'due_on'))->toBeTrue()->and(FeedbackLabel::count())->toBe(0);
});

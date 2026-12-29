<?php

use Illuminate\Support\Facades\Schema;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;
use YousefAman\FeedbackBoard\Livewire\{FeedbackDetail, FeedbackKanban};
use YousefAman\FeedbackBoard\Models\{FeedbackActivity, FeedbackChecklist, FeedbackItem, FeedbackLabel};
use YousefAman\FeedbackBoard\Support\{DeveloperReads, Team};
use YousefAman\FeedbackBoard\Tests\TestUser;

beforeEach(function () {
    $this->travelTo('2026-10-31 12:00:00');
    FeedbackBoard::resolveDevelopersUsing(fn ($user) => $user->name !== 'Lena');
    $this->dana = TestUser::create(['name' => 'Dana', 'email' => 'dana@x.com']);
    $this->omar = TestUser::create(['name' => 'Omar', 'email' => 'omar@x.com']);
    $this->item = FeedbackItem::factory()->create()->fresh();
    $this->actingAs($this->dana);
});

function detail(): Testable
{
    return Livewire::test(FeedbackDetail::class, ['item' => test()->item]);
}

/** @return list<string> the text of every element of a class, in the order of the page */
function textsOf(Testable $screen, string $class, string $within = ''): array
{
    $document = new DOMDocument;
    @$document->loadHTML('<?xml encoding="utf-8"?>'.$screen->html());
    $has = fn (string $class) => '[contains(concat(" ", normalize-space(@class), " "), " '.$class.' ")]';
    $found = (new DOMXPath($document))->query(($within === '' ? '' : '//*'.$has($within)).'//*'.$has($class));

    return array_map(fn (DOMNode $node) => trim(preg_replace('/\s+/', ' ', $node->textContent)), iterator_to_array($found, false));
}

describe('the due date', function () {
    it('is set and removed in a panel that closes', function () {
        $detail = detail()->call('openPlan', 'due')->assertSet('planOpen', 'due')->assertSeeHtml('type="date"')->assertDontSee('Remove the date')
            ->call('saveDue', '2026-11-05')->assertDispatched('feedback-updated')
            ->assertSet('planOpen', null)->assertSet('planClosed', 'due');
        expect(textsOf($detail, 'fb-due'))->toBe(['Due date: Nov 5, 2026'])->and($this->item->fresh()->dueOn())->toBe('2026-11-05');

        $detail->call('openPlan', 'due')->assertSeeHtml('value="2026-11-05"')->assertSee('Remove the date')->call('saveDue', '');
        expect(textsOf($detail, 'fb-due'))->toBe([])->and(FeedbackActivity::count())->toBe(2);
    });

    it('says in the panel why a day is refused', function (string $day) {
        $detail = detail()->call('openPlan', 'due')->call('saveDue', $day)->assertSet('planOpen', 'due')->assertHasErrors('plan');

        expect(textsOf($detail, 'fb-notice', 'fb-plan')[0])->toContain('Due date')->and($this->item->fresh()->dueOn())->toBeNull();
    })->with(['tomorrow', '0026-11-05']);

    it('is red when it has passed', function () {
        $this->item->forceFill(['due_on' => '2026-10-30'])->save();

        expect(textsOf(detail(), 'fb-due--late'))->toBe(['Overdue: Oct 30, 2026']);
    });
});

describe('the members', function () {
    it('are the team, and those who left it', function () {
        DeveloperReads::begin($this->omar);
        $left = TestUser::create(['name' => 'Lena', 'email' => 'lena@x.com']);
        $this->item->members()->create(['member_type' => $left->getMorphClass(), 'member_id' => $left->id]);
        $this->item->forceFill(['assignee_type' => $this->omar->getMorphClass(), 'assignee_id' => $this->omar->id])->save();
        $detail = detail();
        expect(textsOf($detail, 'fb-member'))->toBe(['L Lena'])->and(textsOf($detail, 'fb-choice'))->toBe([]);

        $detail->call('openPlan', 'members')->assertDontSee('Other developers appear here');
        expect(textsOf($detail, 'fb-choice'))->toBe(['L Lena', 'D Dana', 'O Omar']);

        $detail->call('putMember', Team::key($this->omar->getMorphClass(), $this->omar->id), true)->call('putMember', Team::key($left->getMorphClass(), $left->id), false);
        expect(textsOf($detail, 'fb-member'))->toBe(['O Omar'])->and(textsOf($detail, 'fb-choice'))->toBe(['D Dana', 'O Omar']);
    });

    it('says when nobody else can be chosen yet', function () {
        detail()->call('openPlan', 'members')->assertSee('Other developers appear here');
    });

    it('says when the person is not there any more', function () {
        $detail = detail()->call('openPlan', 'members')->call('putMember', 'x', true);

        expect(textsOf($detail, 'fb-notice', 'fb-plan'))->toBe(['Somebody else has changed this in the meantime. This is how it stands now.']);
    });
});

describe('the labels', function () {
    it('start with the form when there is none, and the first one is put on the report', function () {
        $detail = detail()->call('openPlan', 'labels')->assertSet('planForm', 'label-new')
            ->call('saveLabel', null, '  Speed ', 'green')->assertSet('planForm', null)->assertSet('planClosed', 'label-new');

        expect(textsOf($detail, 'fb-tag', 'fb-props'))->toBe(['Speed', 'Speed'])
            ->and($this->item->labels()->pluck('name')->all())->toBe(['Speed']);
    });

    it('are put on, taken off, changed and deleted', function () {
        [$billing, $speed] = [FeedbackLabel::create(['name' => 'Billing', 'color' => 'red']), FeedbackLabel::create(['name' => 'Speed', 'color' => 'green'])];
        $detail = detail()->call('openPlan', 'labels')->assertSet('planForm', null)->call('putLabel', $speed->id, true)->call('putLabel', $billing->id, true)->call('putLabel', $speed->id, false);
        expect($this->item->labels()->pluck('name')->all())->toBe(['Billing']);

        $detail->call('openPlanForm', 'label-'.$billing->id)->assertSeeHtml('value="Billing"')
            ->call('saveLabel', $billing->id, 'Money', 'pink')->assertSet('planClosed', 'label-'.$billing->id);
        expect($billing->fresh()->only('name'))->toBe(['name' => 'Money'])->and(textsOf($detail, 'fb-tag--pink', 'fb-prop'))->toBe(['Money']);

        $detail->call('openPlanForm', 'label-'.$billing->id)->call('deleteLabel', $billing->id)->assertSet('planClosed', 'label-new');
        expect(textsOf($detail, 'fb-choice'))->toBe(['Speed Edit'])->and(FeedbackLabel::count())->toBe(1);
    });

    it('keep the form open with what is wrong', function (string $name, string $color, string $error) {
        $detail = detail()->call('openPlan', 'labels')->call('saveLabel', null, $name, $color)->assertSet('planForm', 'label-new');

        expect(textsOf($detail, 'fb-notice', 'fb-plan')[0])->toContain($error)->and(FeedbackLabel::count())->toBe(0);
    })->with([['  ', 'red', 'Name'], [str_repeat('x', 51), 'red', 'Name'], ['Speed', 'black', 'Color']]);

    it('say when somebody deleted one', function () {
        detail()->call('openPlan', 'labels')->call('putLabel', 9, true)->assertHasErrors('plan')->assertDispatched('feedback-updated');
    });
});

describe('the checklists', function () {
    /** @return array<string, list<string>> */
    $lists = fn (): array => FeedbackChecklist::with('tasks')->orderBy('id')->get()->mapWithKeys(fn (FeedbackChecklist $list) => [$list->title => $list->tasks->pluck('text')->all()])->all();

    it('are added, renamed and deleted', function () use ($lists) {
        $detail = detail()->call('openPlanForm', 'list-new')->assertSeeHtml('value="Checklist"')->call('saveChecklist', null, 'Fix')->assertSet('planClosed', 'list-new');
        $id = FeedbackChecklist::sole()->id;
        expect(textsOf($detail, 'fb-section-title', 'fb-checklists'))->toBe(['Fix']);

        $detail->call('openPlanForm', "list-{$id}")->call('saveChecklist', $id, 'Repair');
        expect($lists())->toBe(['Repair' => []]);

        $detail->call('openPlanForm', "list-{$id}")->call('deleteChecklist', $id)->assertSet('planForm', null)->assertSet('planClosed', 'list-new')
            ->call('openPlanForm', 'list-new')->assertSet('planClosed', null);
        expect($lists())->toBe([]);
    });

    it('take tasks, which are ticked, changed, moved and deleted', function () use ($lists) {
        $detail = detail()->call('saveChecklist', null, 'Fix')->call('saveChecklist', null, 'After');
        [$fix, $after] = FeedbackChecklist::orderBy('id')->pluck('id')->all();
        $detail->call('addTask', $fix, 'Find')->assertReturned(true)->call('addTask', $fix, 'Count')->call('addTask', $after, 'Tell');
        $detail->call('addTask', $fix, '  ')->assertReturned(false)->assertHasErrors('tasks');
        [$find, $count, $tell] = $this->item->tasks()->orderBy('feedback_tasks.id')->pluck('feedback_tasks.id')->all();

        $detail->call('checkTask', $find, true)->assertHasNoErrors();
        expect(textsOf($detail, 'fb-task__done'))->toBe(['Find'])->and(textsOf($detail, 'fb-section-head', 'fb-checklists')[0])->toBe('Fix 1/21 of 2 done Edit');

        $detail->call('openPlanForm', "task-{$count}")->assertSeeHtml('value="Count"')->call('saveTask', $count, ' Count once ')->assertSet('planClosed', "task-{$count}")
            ->call('moveTask', $tell, $fix, $find, $count)->assertSet('planClosed', null);
        expect($lists())->toBe(['Fix' => ['Find', 'Tell', 'Count once'], 'After' => []]);

        $detail->call('checkTask', $find, false)->call('openPlanForm', "task-{$tell}")->call('deleteTask', $tell)->assertSet('planClosed', "task-{$count}");
        expect($lists())->toBe(['Fix' => ['Find', 'Count once'], 'After' => []])->and(textsOf($detail, 'fb-task__done'))->toBe([]);

        $detail->call('saveTask', $tell, 'Again');
        expect(textsOf($detail, 'fb-notice', 'fb-checklists'))->toBe(['Somebody else has changed this in the meantime. This is how it stands now.']);

        $detail->call('deleteTask', $count)->assertSet('planClosed', "task-{$find}")->call('deleteTask', $find)->assertSet('planClosed', "list-{$fix}")
            ->call('deleteTask', $find)->assertSet('planClosed', null)->assertHasNoErrors();
    });
});

it('opens one part at a time, and closes it with the same button', function () {
    detail()->call('openPlan', 'due')->call('openPlan', 'members')->assertSet('planOpen', 'members')
        ->call('openPlan', 'members')->assertSet('planOpen', null)->assertSet('planClosed', 'members')
        ->call('openPlanForm', 'list-new')->call('closePlanForm')->assertSet('planForm', null)->assertSet('planClosed', 'list-new');
});

it('is for developers only', function (string $method, array $arguments) {
    $detail = detail();
    FeedbackBoard::resolveDevelopersUsing(fn () => false);

    $detail->call($method, ...$arguments)->assertForbidden();
})->with([
    ['openPlan', ['due']], ['openPlanForm', ['list-new']], ['closePlanForm', []], ['saveDue', ['2026-11-05']], ['putMember', ['x', false]], ['putLabel', [1, false]],
    ['saveLabel', [null, 'x', 'red']], ['deleteLabel', [1]], ['saveChecklist', [null, 'x']], ['deleteChecklist', [1]], ['addTask', [1, 'x']],
    ['saveTask', [1, 'x']], ['checkTask', [1, true]], ['moveTask', [1, 1, null, null]], ['deleteTask', [1]],
]);

it('is left out before the migration has run', function () {
    Schema::dropColumns('feedback_items', ['due_on']);
    $detail = detail()->assertOk();

    expect(textsOf($detail, 'fb-prop'))->toHaveCount(3)->and(textsOf($detail, 'fb-checklists'))->toBe([]);
    $detail->call('openPlan', 'due')->assertNotFound();
    Livewire::test(FeedbackKanban::class)->assertOk()->assertDontSeeHtml('fb-kanban__label');
});

it('prints balanced tags with everything open', function () {
    $list = $this->item->checklists()->create(['title' => 'Fix <b>']);
    $list->tasks()->create(['text' => 'A <b>', 'position' => 1, 'done' => true]);
    $label = FeedbackLabel::create(['name' => 'B <b>', 'color' => 'red']);
    $this->item->labels()->attach($label);
    $this->item->members()->create(['member_type' => $this->omar->getMorphClass(), 'member_id' => $this->omar->id]);

    foreach ([['due', 'list-new'], ['members', "list-{$list->id}"], ['labels', "label-{$label->id}"], ['labels', 'label-new']] as [$part, $form]) {
        $html = detail()->call('openPlan', $part)->call('openPlanForm', $form)->html();

        foreach (['div', 'li', 'form', 'button', 'span', 'section', 'label'] as $tag) {
            expect(preg_match_all("/<{$tag}[\\s>]/", $html))->toBe(substr_count($html, "</{$tag}>"));
        }
        expect($html)->not->toContain('Fix <b>')->not->toContain('A <b>')->not->toContain('B <b>');
    }
});

describe('the board', function () {
    it('shows the plan on a card', function () {
        $label = FeedbackLabel::create(['name' => 'Billing', 'color' => 'red']);
        $this->item->labels()->attach($label);
        $this->item->forceFill(['due_on' => '2026-10-30', 'assignee_type' => $this->omar->getMorphClass(), 'assignee_id' => $this->omar->id])->save();
        $list = $this->item->checklists()->create(['title' => 'Fix']);
        $list->tasks()->createMany([['text' => 'A', 'position' => 1, 'done' => true], ['text' => 'B', 'position' => 2]]);
        foreach ([$this->omar, $this->dana, ...array_map(fn (string $name) => TestUser::create(['name' => $name, 'email' => "{$name}@x.com"]), ['Ben', 'Cem', 'Dee'])] as $person) {
            $this->item->members()->create(['member_type' => $person->getMorphClass(), 'member_id' => $person->id]);
        }
        $board = Livewire::test(FeedbackKanban::class);

        expect(textsOf($board, 'fb-tag--red', 'fb-card'))->toBe(['Billing'])
            ->and(textsOf($board, 'fb-due--late', 'fb-card'))->toBe(['Overdue: Oct 30, 2026'])
            ->and(textsOf($board, 'fb-card__stat')[0])->toBe('1/21 of 2 done')
            ->and(textsOf($board, 'fb-card__stat--done'))->toBe([])
            ->and(textsOf($board, 'fb-card__people')[0])->toEndWith('Assignee: Omar D B C +1 Members: Dana, Ben, Cem, Dee');

        $list->tasks()->update(['done' => true]);
        expect(textsOf(Livewire::test(FeedbackKanban::class), 'fb-card__stat--done'))->toBe(['2/22 of 2 done']);
    });

    it('shows the cards of one label and counts them by type', function () {
        $label = FeedbackLabel::create(['name' => 'Billing', 'color' => 'red']);
        $this->item->labels()->attach($label);
        FeedbackItem::factory()->count(2)->create();
        $board = Livewire::withQueryParams(['label' => $label->id])->test(FeedbackKanban::class)->assertSet('label', $label->id);
        expect(textsOf($board, 'fb-card'))->toHaveCount(1)->and(textsOf($board, 'fb-count')[0])->toBe('1');

        $board->call('filterLabel', '')->assertSet('label', null);
        expect(textsOf($board, 'fb-card'))->toHaveCount(3);

        $board->call('filterLabel', (string) $label->id);
        expect(textsOf($board, 'fb-card'))->toHaveCount(1);
        $label->delete();
        $board->call('refreshBoard')->assertSet('label', null);
        expect(textsOf($board, 'fb-card'))->toHaveCount(3);
    });

    it('opens whatever the address says', function (mixed $label) {
        $board = Livewire::withQueryParams(['label' => $label])->test(FeedbackKanban::class)->assertOk()->assertSet('label', null);

        expect(textsOf($board, 'fb-card'))->toHaveCount(1);
    })->with(['9', 'x', '-1', [['1']], 'true']);
});

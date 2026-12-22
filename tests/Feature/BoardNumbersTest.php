<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\{DB, Date};
use Livewire\Livewire;
use YousefAman\FeedbackBoard\Actions\{AnswerResolvedReport, SendOutcomeReply, TransitionStatus};
use YousefAman\FeedbackBoard\Enums\{ActivityAction, FeedbackStatus, FeedbackType, ReporterAnswer};
use YousefAman\FeedbackBoard\Livewire\FeedbackKanban;
use YousefAman\FeedbackBoard\Models\FeedbackItem;
use YousefAman\FeedbackBoard\Support\{BoardNumbers, Time};
use YousefAman\FeedbackBoard\Tests\TestUser;

beforeEach(fn () => $this->travelTo('2026-10-31 12:00:00'));

afterEach(function () {
    FeedbackItem::clearBootedModels();
    Date::useDefault();
});

function resolvedAfter(int $lived, int $ago = 3600, array $attributes = []): FeedbackItem
{
    $at = now()->subSeconds($ago);

    return FeedbackItem::factory()->create([
        'status' => FeedbackStatus::Resolved,
        'resolved_at' => $at,
        'created_at' => $at->copy()->subSeconds($lived),
        ...$attributes,
    ]);
}

function sentByAgent(?FeedbackItem $item = null, FeedbackStatus $outcome = FeedbackStatus::Resolved): FeedbackItem
{
    $item ??= openReport();
    app(SendOutcomeReply::class)->handle(approve(prepare($item, 'Done.', outcome: $outcome)), 'board');

    return $item->fresh();
}

function moveReport(FeedbackItem $item, FeedbackStatus ...$statuses): FeedbackItem
{
    foreach ($statuses as $status) {
        app(TransitionStatus::class)->handle($item, $status, null);
    }

    return $item->fresh();
}

/** The reporter answers "Not yet": the report is open again. */
function answeredNotYet(FeedbackItem $item, TestUser $reporter): FeedbackItem
{
    expect(app(AnswerResolvedReport::class)->handle($item, ReporterAnswer::NotFixed, $reporter, $item->resolved_at))->toBeTrue();

    return $item->fresh();
}

function currentNumbers(): array
{
    return BoardNumbers::of(FeedbackItem::all());
}

/** @return list<string> the statements $callback runs */
function statementsOf(Closure $callback): array
{
    DB::flushQueryLog();
    DB::enableQueryLog();
    $callback();
    DB::disableQueryLog();

    return array_column(DB::getQueryLog(), 'query');
}

function numbersStrip(string $html): string
{
    expect(preg_match('#<section class="fb-numbers".*?</section>#s', $html, $strip))->toBe(1);

    return $strip[0];
}

it('writes a duration in two units, rounded down to the minute', function (int $seconds, string $locale, string $text) {
    app()->setLocale($locale);

    expect(Time::span($seconds))->toBe($text);
})->with([
    [0, 'en', '1 minute'], [59, 'en', '1 minute'], [-5, 'en', '1 minute'], [5459, 'en', '1 hour 30 minutes'],
    [187200, 'en', '2 days 4 hours'], [2592000, 'en', '4 weeks 2 days'],
    [187200, 'de', '2 Tage und 4 Stunden'], [187200, 'xx', '2 days 4 hours'],
    [187200, 'ar', 'يومين و4 ساعات'], [5459, 'ar', 'ساعة و30 دقيقة'], [2592000, 'ar', '4 أسابيع ويومين'], [172800, 'ar', 'يومين'],
]);

it('takes the median of the resolved reports', function (array $lived, ?int $median) {
    foreach ($lived as $seconds) {
        resolvedAfter($seconds);
    }

    expect(currentNumbers()['median'])->toBe($median);
})->with([[[], null], [[600], 600], [[600, 60, 6000], 600], [[600, 1200, 60, 6000], 900]]);

it('starts the period 30 days ago to the second, that second included', function (string $now) {
    $this->travelTo($now);
    $edge = BoardNumbers::DAYS * 86400;

    foreach ([[$edge, 60], [$edge + 1, 6000]] as [$ago, $lived]) {
        resolvedAfter($lived, $ago)->activities()
            ->create(['action' => ActivityAction::ReporterReopened, 'created_at' => now()->subSeconds($ago)]);
    }

    expect(currentNumbers())->toMatchArray(['resolved' => 1, 'median' => 60, 'not_yet' => 1]);
})->with(['on the second' => '2026-10-31 12:00:00', 'late in the second' => '2026-10-31 12:00:00.900000']);

it('counts the reports that are still resolved or closed', function (FeedbackStatus $status, bool $dated, int $counted) {
    resolvedAfter(600, attributes: ['status' => $status, ...($dated ? [] : ['resolved_at' => null])]);

    expect(currentNumbers())->toMatchArray(['resolved' => $counted, 'median' => $counted === 1 ? 600 : null]);
})->with([
    'resolved' => [FeedbackStatus::Resolved, true, 1],
    'closed' => [FeedbackStatus::Closed, true, 1],
    'declined' => [FeedbackStatus::Declined, true, 0],
    'open, with an old date left on it' => [FeedbackStatus::InProgress, true, 0],
    'resolved without a date' => [FeedbackStatus::Resolved, false, 0],
    'closed without having been resolved' => [FeedbackStatus::Closed, false, 0],
]);

it('counts a report by its latest resolution only', function () {
    $item = resolvedAfter(600);

    moveReport($item, FeedbackStatus::InProgress);
    expect(currentNumbers())->toMatchArray(['resolved' => 0, 'median' => null]);

    moveReport($item, FeedbackStatus::Resolved);
    expect(currentNumbers())->toMatchArray(['resolved' => 1, 'median' => 4200]);
});

it('reads a resolution dated before the report as a time of 0', function () {
    resolvedAfter(-600);
    expect(currentNumbers())->toMatchArray(['resolved' => 1, 'median' => 0]);

    resolvedAfter(100);
    expect(currentNumbers())->toMatchArray(['resolved' => 2, 'median' => 50]);
});

it('leaves a report without a creation date out of the median', function () {
    resolvedAfter(600);
    resolvedAfter(0, attributes: ['created_at' => null]);

    expect(currentNumbers())->toMatchArray(['resolved' => 2, 'median' => 600]);
});

it('counts a report resolved by a prepared reply, also after it is closed', function () {
    onCeiling('drafts');
    resolvedAfter(600);
    $item = sentByAgent();

    expect(currentNumbers())->toMatchArray(['resolved' => 2, 'by_agent' => 1]);

    $this->travel(1)->hours();
    moveReport($item, FeedbackStatus::Closed);

    expect(currentNumbers())->toMatchArray(['resolved' => 2, 'by_agent' => 1]);
});

it('leaves out a report that was reopened and then resolved by hand', function () {
    onCeiling('drafts');
    $item = moveReport(sentByAgent(), FeedbackStatus::InProgress);
    $this->travel(1)->minutes();
    moveReport($item, FeedbackStatus::Resolved);

    expect(currentNumbers())->toMatchArray(['resolved' => 1, 'by_agent' => 0]);
});

it('counts a report that was reopened and sent again once', function () {
    onCeiling('drafts');
    // Both replies carry the same time: the clock stands still.
    $item = sentByAgent(moveReport(sentByAgent(), FeedbackStatus::InProgress));

    expect($item->preparedReplies()->whereNotNull('sent_at')->count())->toBe(2)
        ->and(currentNumbers())->toMatchArray(['resolved' => 1, 'by_agent' => 1]);
});

it('does not count a declining reply, even when a person resolves the report in the same second', function () {
    onCeiling('drafts');
    $item = sentByAgent(outcome: FeedbackStatus::Declined);
    expect(currentNumbers())->toMatchArray(['resolved' => 0, 'by_agent' => 0]);

    moveReport($item, FeedbackStatus::InProgress, FeedbackStatus::Resolved);
    expect(currentNumbers())->toMatchArray(['resolved' => 1, 'by_agent' => 0]);
});

it('says nothing about agents, and asks nothing about them, while outcomes are off', function () {
    onCeiling('drafts');
    sentByAgent();
    $dev = outcomeDeveloper();
    expect(numbersStrip(Livewire::actingAs($dev)->test(FeedbackKanban::class)->html()))
        ->toContain('Resolved: 1 (by an agent: 1)', 'In brackets: those ended by a reply that an agent wrote');

    config()->set('feedback-board.mcp.outcomes', 'off');
    $statements = statementsOf(function () use ($dev, &$board) {
        $board = Livewire::actingAs($dev)->test(FeedbackKanban::class);
    });

    expect($board->viewData('numbers')['by_agent'])->toBeNull()
        ->and(numbersStrip($board->html()))->toContain('Resolved: 1')->not->toContain('agent')
        ->and(array_filter($statements, fn (string $sql) => str_contains($sql, 'feedback_prepared_replies')))->toBe([]);
});

it('counts the confirmed reports among the resolved ones only', function () {
    resolvedAfter(600, attributes: ['reporter_answer' => 'fixed']);
    resolvedAfter(600, attributes: ['reporter_answer' => 'fixed', 'status' => FeedbackStatus::Closed]);
    resolvedAfter(600);
    resolvedAfter(600, attributes: ['reporter_answer' => 'not_fixed', 'status' => FeedbackStatus::Closed]);
    resolvedAfter(600, attributes: ['reporter_answer' => 'fixed', 'status' => FeedbackStatus::Declined]);
    resolvedAfter(600, ago: 31 * 86400, attributes: ['reporter_answer' => 'fixed']);

    expect(currentNumbers())->toMatchArray(['resolved' => 4, 'confirmed' => 2]);
});

it('counts every "Not yet", whatever became of the report', function () {
    [$item, $reporter] = resolvedReport();

    $item = answeredNotYet($item, $reporter);
    expect(currentNumbers())->toMatchArray(['resolved' => 0, 'not_yet' => 1]);

    $item = answeredNotYet(moveReport($item, FeedbackStatus::Resolved), $reporter);
    expect(currentNumbers())->toMatchArray(['resolved' => 0, 'not_yet' => 2]);

    moveReport($item, FeedbackStatus::Resolved);
    expect(currentNumbers())->toMatchArray(['resolved' => 1, 'confirmed' => 0, 'not_yet' => 2]);
});

it('leaves out the reports a global scope hides', function () {
    onCeiling('drafts');

    foreach (['a' => 1, 'b' => 2] as $project => $reports) {
        foreach (range(1, $reports) as $i) {
            resolvedAfter(600 * $reports, attributes: ['project' => $project, 'reporter_answer' => 'fixed']);
            sentByAgent(FeedbackItem::factory()->create(['project' => $project]));
            answeredNotYet(...resolvedReport(attributes: ['project' => $project]));
        }
    }

    expect(currentNumbers())->toMatchArray(['resolved' => 6, 'by_agent' => 3, 'confirmed' => 3, 'not_yet' => 3]);

    FeedbackItem::addGlobalScope('visible', fn ($query) => $query->where('project', 'a'));

    expect(currentNumbers())->toBe(['median' => 300, 'resolved' => 2, 'by_agent' => 1, 'confirmed' => 1, 'not_yet' => 1]);
});

it('gives the same numbers in an app with immutable dates', function () {
    onCeiling('drafts');
    resolvedAfter(600, ago: 30 * 86400, attributes: ['reporter_answer' => 'fixed']);
    sentByAgent();
    answeredNotYet(...resolvedReport());
    $numbers = currentNumbers();
    expect($numbers)->toBe(['median' => 300, 'resolved' => 2, 'by_agent' => 1, 'confirmed' => 1, 'not_yet' => 1]);

    Date::use(CarbonImmutable::class);

    expect(FeedbackItem::first()->resolved_at)->toBeInstanceOf(CarbonImmutable::class)
        ->and(currentNumbers())->toBe($numbers);
});

it('shows the numbers above the columns, each with its explanation', function () {
    onCeiling('off');
    resolvedAfter(187200, attributes: ['reporter_answer' => 'fixed']);
    $html = Livewire::actingAs(outcomeDeveloper())->test(FeedbackKanban::class)->html();
    $strip = numbersStrip($html);

    expect(strpos($html, 'class="fb-numbers"'))->toBeLessThan(strpos($html, 'class="fb-kanban__columns"'))
        ->and($strip)->toContain('aria-labelledby="fb-numbers-title"', '<h3 id="fb-numbers-title" class="fb-section-title">Last 30 days</h3>')
        ->and(substr_count($strip, '<li title="'))->toBe(4);

    foreach (['median' => ['time' => "\u{2068}2 days 4 hours\u{2069}"], 'resolved' => ['count' => 1], 'confirmed' => ['count' => 1], 'not_yet' => ['count' => 0]] as $key => $values) {
        $hint = __('feedback-board::feedback-board.numbers.'.$key.'_hint');
        expect($strip)->toContain('<li title="'.$hint.'">'.__('feedback-board::feedback-board.numbers.'.$key, $values).' <span class="fb-sr-only">'.$hint.'</span></li>');
    }
});

it('shows zeros and a dash on an empty board', function () {
    onCeiling('drafts');
    $strip = numbersStrip(Livewire::actingAs(outcomeDeveloper())->test(FeedbackKanban::class)->html());

    expect($strip)->toContain('Median time to resolve: —', 'Resolved: 0 (by an agent: 0)', 'Confirmed: 0', 'Not yet: 0');
});

it('shows the whole board\'s numbers under a type filter', function () {
    onCeiling('off');
    resolvedAfter(600, attributes: ['type' => FeedbackType::Bug]);
    resolvedAfter(1200, attributes: ['type' => FeedbackType::Feature]);
    $dev = outcomeDeveloper();
    $all = numbersStrip(Livewire::actingAs($dev)->test(FeedbackKanban::class)->html());

    $filtered = Livewire::withQueryParams(['type' => 'feature'])->actingAs($dev)->test(FeedbackKanban::class);

    expect($filtered->viewData('cards'))->toHaveCount(1)
        ->and($all)->toContain('Resolved: 2')
        ->and(numbersStrip($filtered->html()))->toBe($all);
});

it('shows no numbers to someone who is not a developer', function () {
    onCeiling('drafts');
    [, $reporter] = resolvedReport();

    Livewire::actingAs($reporter)->test(FeedbackKanban::class)
        ->assertViewHas('numbers', null)
        ->assertDontSeeHtml('fb-numbers');
});

it('loads the board with the same number of queries for 2 reports of each kind and for 10', function () {
    onCeiling('drafts');
    $dev = outcomeDeveloper();
    $seed = function (int $reports): void {
        foreach (range(1, $reports) as $i) {
            resolvedAfter(600);
            sentByAgent();
            answeredNotYet(...resolvedReport());
        }
    };
    $queries = function (int $reports) use ($dev): int {
        $statements = statementsOf(function () use ($dev, &$board) {
            $board = Livewire::actingAs($dev)->test(FeedbackKanban::class);
        });
        expect($board->viewData('numbers'))->toMatchArray(['resolved' => 2 * $reports, 'by_agent' => $reports, 'not_yet' => $reports]);

        return count($statements);
    };

    Livewire::actingAs($dev)->test(FeedbackKanban::class); // the first visit writes the developer's baseline
    $seed(2);
    $two = $queries(2);
    $seed(8);
    $items = FeedbackItem::all();

    expect($queries(10))->toBe($two)
        ->and(statementsOf(fn () => BoardNumbers::of($items)))->toHaveCount(2);
});

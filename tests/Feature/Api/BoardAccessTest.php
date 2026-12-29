<?php

use Illuminate\Support\Facades\{Auth, Gate, Route};
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use YousefAman\FeedbackBoard\Api\ReportPin;
use YousefAman\FeedbackBoard\Enums\FeedbackStatus;
use YousefAman\FeedbackBoard\Models\{FeedbackActivity, FeedbackChecklist, FeedbackComment, FeedbackItem, FeedbackRead};
use YousefAman\FeedbackBoard\Tests\TestUser;

/** Sends what the endpoint takes, so a refusal is about the person. */
function callBoardEndpoint(string $method, string $name, array $body, int $report, array $query = []): TestResponse
{
    $parameters = str_starts_with($name, 'board.reports.') ? ['feedbackReport' => $report, ...$query] : $query;
    $body = $name === 'board.moves.store' ? ['report' => $report, ...$body] : $body;

    // No Accept header: the answer is JSON all the same.
    return test()->call($method, route('feedback-board.api.v1.'.$name, $parameters), $body);
}

dataset('developer endpoints', [
    'the board' => ['GET', 'board.show', []],
    'a move' => ['POST', 'board.moves.store', ['status' => 'in_progress', 'shown' => 'new']],
    'a report' => ['GET', 'board.reports.show', []],
    'the status' => ['POST', 'board.reports.status', ['status' => 'in_progress', 'shown' => 'new']],
    'the priority' => ['POST', 'board.reports.priority', ['priority' => 'high']],
    'the assignee' => ['POST', 'board.reports.assignee', ['assignee' => 'me']],
    'a comment' => ['POST', 'board.reports.comments.store', ['body' => 'Looking into it.', 'internal' => '0']],
    'a due date' => ['POST', 'board.reports.due', ['due_on' => '2026-10-31']],
    'a checklist' => ['POST', 'board.reports.checklists.store', ['title' => 'Now']],
    'sending a prepared reply' => ['POST', 'board.reports.prepared.send', ['fingerprint' => 'seen']],
    'approving a prepared reply' => ['POST', 'board.reports.prepared.approve', ['fingerprint' => 'seen']],
    'editing a prepared reply' => ['POST', 'board.reports.prepared.edit', ['fingerprint' => 'seen', 'body' => 'Fixed.']],
    'discarding a prepared reply' => ['POST', 'board.reports.prepared.discard', ['fingerprint' => 'seen']],
]);

/** Nothing was written: no change, no comment, no activity, nothing read. */
function expectUntouched(FeedbackItem $item): void
{
    expect($item->fresh())->status->toBe(FeedbackStatus::New)->priority->toBeNull()->assignee_id->toBeNull()
        ->and([FeedbackComment::count(), FeedbackActivity::count(), FeedbackRead::count(), FeedbackChecklist::count()])->toBe([0, 0, 0, 0]);
}

beforeEach(function () {
    config()->set('feedback-board.authorization.developer_resolver', fn ($user) => $user->email !== 'reporter@x.com');
    $this->report = openReport();
    $this->reporter = TestUser::sole();
    $this->dev = TestUser::create(['name' => 'Dana', 'email' => 'dana@x.com']);
});

it('answers a guest with a JSON 401', function (string $method, string $name, array $body) {
    callBoardEndpoint($method, $name, $body, $this->report->id)
        ->assertUnauthorized()->assertHeader('Content-Type', 'application/json');

    expectUntouched($this->report);
})->with('developer endpoints');

it('answers the report\'s own reporter with 403', function (string $method, string $name, array $body) {
    $this->actingAs($this->reporter);

    callBoardEndpoint($method, $name, $body, $this->report->id)
        ->assertForbidden()->assertHeader('Content-Type', 'application/json');

    expectUntouched($this->report);
})->with('developer endpoints');

it('asks the gate, so a host that denies a developer there denies them here', function (string $method, string $name, array $body) {
    Gate::before(fn () => false);
    $this->actingAs($this->dev);

    callBoardEndpoint($method, $name, $body, $this->report->id)->assertForbidden();

    expectUntouched($this->report);
})->with('developer endpoints');

it('asks for the abilities the board asks for', function (array $abilities, string $method, string $name, array $body) {
    Gate::before(fn ($user, string $ability) => $abilities[$ability] ?? null);
    $this->actingAs($this->dev);

    callBoardEndpoint($method, $name, $body, $this->report->id)->assertForbidden();

    expectUntouched($this->report);
})->with([
    'the page of the board' => [['viewAny' => false], 'GET', 'board.show', []],
    // A host's own policy may open the page to more people.
    'what the board shows' => [['viewAny' => true, 'feedback-board.manage' => false], 'GET', 'board.show', []],
    'a move' => [['transition' => false], 'POST', 'board.moves.store', ['status' => 'in_progress', 'shown' => 'new']],
]);

it('asks for both at every address of a developer', function (string $ability) {
    Gate::before(fn ($user, string $asked) => $asked === $ability ? false : null);
    $this->actingAs($this->dev);
    $routes = collect(Route::getRoutes()->getRoutesByName())
        ->filter(fn ($route, string $name) => Str::startsWith($name, ['feedback-board.api.v1.board.', 'feedback-board.api.v1.agent-keys.']));

    $answers = $routes->map(fn ($route, string $name) => $this->call($route->methods()[0], route($name, array_fill_keys($route->parameterNames(), $this->report->id)))->status());

    expect($answers)->toHaveCount(28)->each->toBe(403);
    expectUntouched($this->report);
})->with(['viewAny', 'feedback-board.manage']);

it('works for the pinned guard\'s developer while a reporter is signed in on the first guard', function (string $method, string $name, array $body) {
    config()->set('auth.providers.users.model', TestUser::class);
    config()->set('auth.guards.staff', ['driver' => 'session', 'provider' => 'users']);
    config()->set('feedback-board.auth.guards', ['web', 'staff']);
    config()->set('feedback-board.auth.developer_guards', ['staff']);
    Auth::guard('web')->setUser($this->reporter);
    Auth::guard('staff')->setUser($this->dev);

    callBoardEndpoint($method, $name, $body, $this->report->id)->assertForbidden();
    expectUntouched($this->report);

    Auth::shouldUse('web'); // a new request starts on the default guard
    $status = callBoardEndpoint($method, $name, $body, $this->report->id, ReportPin::query('staff', 'en'))->status();

    // No reply is prepared, so an action on one is refused with 409.
    expect($status)->toBe(match (true) {
        str_contains($name, 'prepared') => 409,
        in_array($name, ['board.reports.comments.store', 'board.reports.checklists.store'], true) => 201,
        default => 200,
    })
        ->and(FeedbackActivity::pluck('actor_id')->unique()->values()->all())->toBeIn([[], [$this->dev->id]])
        ->and(FeedbackRead::pluck('reader_id')->unique()->values()->all())->toBe([$this->dev->id]);
})->with('developer endpoints');

it('answers 404 for a report that is gone', function (string $method, string $name, array $body) {
    $this->report->delete();
    $this->actingAs($this->dev);

    callBoardEndpoint($method, $name, $body, $this->report->id)
        ->assertNotFound()->assertHeader('Content-Type', 'application/json');

    expect(FeedbackRead::count())->toBe(0);
})->with([
    'a move' => ['POST', 'board.moves.store', ['status' => 'in_progress', 'shown' => 'new']],
    'a report' => ['GET', 'board.reports.show', []],
    'the status' => ['POST', 'board.reports.status', ['status' => 'in_progress', 'shown' => 'new']],
    'the priority' => ['POST', 'board.reports.priority', ['priority' => 'high']],
    'the assignee' => ['POST', 'board.reports.assignee', ['assignee' => 'me']],
    'a comment' => ['POST', 'board.reports.comments.store', ['body' => 'Looking into it.', 'internal' => '0']],
    'a due date' => ['POST', 'board.reports.due', ['due_on' => '2026-10-31']],
    'a checklist' => ['POST', 'board.reports.checklists.store', ['title' => 'Now']],
    'sending a prepared reply' => ['POST', 'board.reports.prepared.send', ['fingerprint' => 'seen']],
    'approving a prepared reply' => ['POST', 'board.reports.prepared.approve', ['fingerprint' => 'seen']],
    'editing a prepared reply' => ['POST', 'board.reports.prepared.edit', ['fingerprint' => 'seen', 'body' => 'Fixed.']],
    'discarding a prepared reply' => ['POST', 'board.reports.prepared.discard', ['fingerprint' => 'seen']],
]);

it('answers 404 for an address that names no report', function () {
    $this->actingAs($this->dev)->getJson(str_replace('/'.$this->report->id, '/latest', route('feedback-board.api.v1.board.reports.show', $this->report)))
        ->assertNotFound();
});

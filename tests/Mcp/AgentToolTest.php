<?php

use Illuminate\Support\Facades\Exceptions;
use YousefAman\FeedbackBoard\Mcp\ToolError;
use YousefAman\FeedbackBoard\Models\FeedbackItem;
use YousefAman\FeedbackBoard\Tests\Mcp\Fixtures\{ProbeServer, ProbeTool};

// The probe extends a laravel/mcp class, so it cannot be touched when that package is absent.
beforeEach(fn () => class_exists(\Laravel\Mcp\Server::class) && ProbeTool::$throw = null);
afterEach(fn () => class_exists(\Laravel\Mcp\Server::class) && ProbeTool::$throw = null);

it('answers "42" like 42 and a tool error for 0, -1 and "abc"', function () {
    FeedbackItem::factory()->create(['id' => 42]);
    $dev = $this->developer();

    ProbeServer::actingAs($dev)->tool(ProbeTool::class, ['id' => 42])->assertOk()->assertSee('42');
    ProbeServer::actingAs($dev)->tool(ProbeTool::class, ['id' => '42'])->assertOk()->assertSee('42');

    foreach ([0, -1, 'abc'] as $bad) {
        ProbeServer::actingAs($dev)->tool(ProbeTool::class, ['id' => $bad])->assertHasErrors();
    }
});

it('answers a tool error for an unknown id', function () {
    ProbeServer::actingAs($this->developer())->tool(ProbeTool::class, ['id' => 999])
        ->assertHasErrors(['Report 999 was not found.']);
});

it('turns any exception into the generic tool error, with app.debug on', function () {
    config(['app.debug' => true]);
    Exceptions::fake();
    ProbeTool::$throw = new RuntimeException('secret detail');

    ProbeServer::actingAs($this->developer())->tool(ProbeTool::class, ['id' => 1])
        ->assertHasErrors(['The tool failed; the error was reported to the app.'])
        ->assertDontSee('secret detail');

    Exceptions::assertReportedCount(1);
});

it("shows a ToolError's message as it is", function () {
    ProbeTool::$throw = new ToolError('Nothing to see here.');

    ProbeServer::actingAs($this->developer())->tool(ProbeTool::class, ['id' => 1])
        ->assertHasErrors(['Nothing to see here.']);
});

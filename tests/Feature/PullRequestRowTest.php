<?php

use Livewire\Livewire;
use YousefAman\FeedbackBoard\Livewire\FeedbackDetail;
use YousefAman\FeedbackBoard\Models\FeedbackItem;
use YousefAman\FeedbackBoard\Tests\TestUser;

function configureRunnerForPrRow(): void
{
    config()->set('feedback-board.runner.enabled', true);
    config()->set('feedback-board.runner.endpoint', 'https://runner.test/task');
    config()->set('feedback-board.runner.secret', 'rsecret');
    config()->set('feedback-board.ingest.enabled', true);
    config()->set('feedback-board.ingest.secret', 'ingsecret');
}

beforeEach(function () {
    config()->set('feedback-board.authorization.developer_resolver', fn ($u) => $u->name === 'Dev');
});

function prDetail(FeedbackItem $item)
{
    return Livewire::actingAs(TestUser::create(['name' => 'Dev', 'email' => 'd@x.com']))->test(FeedbackDetail::class, ['item' => $item]);
}

it('shows the pull request link from external_refs', function () {
    $item = FeedbackItem::factory()->create(['external_refs' => ['pr_url' => 'https://github.com/o/r/pull/9']]);

    prDetail($item)->assertSeeHtml('href="https://github.com/o/r/pull/9"')->assertSee(__('feedback-board::feedback-board.destinations.pull_request'))->assertSeeText('https://github.com/o/r/pull/9');
});

it('does not show a pull request twice when the runner block has it', function () {
    configureRunnerForPrRow();
    $item = FeedbackItem::factory()->create(['external_refs' => ['pr_url' => 'https://github.com/o/r/pull/9']]);
    $item->ai_state = ['runner' => ['status' => 'completed', 'task_id' => 'T', 'pr_url' => 'https://github.com/o/r/pull/9']];
    $item->save();

    $html = prDetail($item)->html();

    expect(substr_count($html, 'href="https://github.com/o/r/pull/9"'))->toBe(1);
});

it('shows the pull request once when the runner is not configured but its address is still stored', function () {
    $item = FeedbackItem::factory()->create(['external_refs' => ['pr_url' => 'https://github.com/o/r/pull/9']]);
    $item->ai_state = ['runner' => ['status' => 'completed', 'task_id' => 'T', 'pr_url' => 'https://github.com/o/r/pull/9']];
    $item->save();

    expect(substr_count(prDetail($item)->html(), 'href="https://github.com/o/r/pull/9"'))->toBe(1);
});

<?php

use Illuminate\Support\Facades\Exceptions;
use YousefAman\FeedbackBoard\Facades\FeedbackBoard;

it('passes an error through unchanged without a filter', function () {
    expect(app(\YousefAman\FeedbackBoard\FeedbackBoard::class)->filterCapturedError(['class' => 'A']))->toBe(['class' => 'A']);
});

it('lets the filter change an error', function () {
    FeedbackBoard::filterCapturedErrorsUsing(fn ($e) => [...$e, 'message' => 'hidden']);

    expect(app(\YousefAman\FeedbackBoard\FeedbackBoard::class)->filterCapturedError(['class' => 'A', 'message' => 'x']))
        ->toBe(['class' => 'A', 'message' => 'hidden']);
});

it('lets the filter drop an error', function () {
    FeedbackBoard::filterCapturedErrorsUsing(fn () => null);

    expect(app(\YousefAman\FeedbackBoard\FeedbackBoard::class)->filterCapturedError(['class' => 'A']))->toBeNull();
});

it('drops the error and reports once when the filter throws', function () {
    Exceptions::fake();
    FeedbackBoard::filterCapturedErrorsUsing(fn () => throw new LogicException('x'));
    $board = app(\YousefAman\FeedbackBoard\FeedbackBoard::class);

    expect($board->filterCapturedError(['class' => 'A']))->toBeNull()
        ->and($board->filterCapturedError(['class' => 'B']))->toBeNull();
    Exceptions::assertReportedCount(1);
});

it('drops the error and reports once when the filter returns something else', function () {
    Exceptions::fake();
    FeedbackBoard::filterCapturedErrorsUsing(fn () => 'secret-value');
    $board = app(\YousefAman\FeedbackBoard\FeedbackBoard::class);

    expect($board->filterCapturedError(['class' => 'A']))->toBeNull()
        ->and($board->filterCapturedError(['class' => 'B']))->toBeNull();
    Exceptions::assertReportedCount(1);
    Exceptions::assertReported(fn (UnexpectedValueException $e) => str_contains($e->getMessage(), 'string')
        && ! str_contains($e->getMessage(), 'secret-value'));
});

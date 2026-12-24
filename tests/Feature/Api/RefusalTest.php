<?php

use Illuminate\Support\Facades\{Exceptions, Route};
use YousefAman\FeedbackBoard\Api\Refusal;

it('answers 409 with its code and message, and is not reported', function () {
    Exceptions::fake();
    Route::get('/refused', fn () => throw Refusal::because('busy', 'Try again in a moment.'));

    $this->get('/refused')->assertConflict()->assertExactJson(['message' => 'Try again in a moment.', 'code' => 'busy']);

    Exceptions::assertNothingReported();
});

it('carries the resource as it stands now, for no cache to keep', function (array $data) {
    Route::get('/refused', fn () => throw Refusal::because('late', 'Too late.', $data));

    $this->get('/refused')->assertConflict()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertExactJson(['message' => 'Too late.', 'code' => 'late', 'data' => $data]);
})->with(['a report' => [['id' => 7, 'status' => 'closed']], 'an empty list' => [[]]]);

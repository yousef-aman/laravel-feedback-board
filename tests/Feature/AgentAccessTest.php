<?php

use Illuminate\Support\Facades\Route;

it('registers no MCP route while the server is off', function () {
    expect(Route::has('feedback-board.mcp'))->toBeFalse();
});

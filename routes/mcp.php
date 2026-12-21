<?php

use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;
use YousefAman\FeedbackBoard\Http\Controllers\FixImageController;
use YousefAman\FeedbackBoard\Http\Middleware\AuthenticateAgentKey;
use YousefAman\FeedbackBoard\Mcp\FeedbackBoardServer;

Route::middleware([AuthenticateAgentKey::class, 'throttle:feedback-board-mcp'])
    ->prefix(config('feedback-board.route_prefix', 'feedback-board'))
    ->name('feedback-board.')
    ->group(fn () => Mcp::web('mcp', FeedbackBoardServer::class)->name('mcp'));

// No key and no session: the one-time token in the query string is the only permission.
Route::middleware('throttle:feedback-board-fix-image')
    ->prefix(config('feedback-board.route_prefix', 'feedback-board'))
    ->name('feedback-board.')
    ->post('mcp/fix-image/{preparedReply}', [FixImageController::class, 'store'])->name('mcp.fix-image');

<?php

use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;
use YousefAman\FeedbackBoard\Http\Middleware\AuthenticateAgentKey;
use YousefAman\FeedbackBoard\Mcp\FeedbackBoardServer;

Route::middleware([AuthenticateAgentKey::class, 'throttle:feedback-board-mcp'])
    ->prefix(config('feedback-board.route_prefix', 'feedback-board'))
    ->name('feedback-board.')
    ->group(fn () => Mcp::web('mcp', FeedbackBoardServer::class)->name('mcp'));

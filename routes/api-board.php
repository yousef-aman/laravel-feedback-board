<?php

use Illuminate\Support\Facades\Route;
use YousefAman\FeedbackBoard\Http\Controllers\Api\Board\AgentKeyController;
use YousefAman\FeedbackBoard\Http\Controllers\Api\Board\BoardController;
use YousefAman\FeedbackBoard\Http\Controllers\Api\Board\CommentController;
use YousefAman\FeedbackBoard\Http\Controllers\Api\Board\PreparedReplyController;
use YousefAman\FeedbackBoard\Http\Controllers\Api\Board\ReportController;
use YousefAman\FeedbackBoard\Models\FeedbackItem;

// Required inside the API group of web.php, which has the prefix, the name and the middleware.
// The board's page asks for the first ability; what is on it for the second.
Route::middleware(['can:viewAny,'.FeedbackItem::class, 'can:feedback-board.manage'])->group(function () {
    Route::get('board', [BoardController::class, 'show'])->name('board.show');
    Route::post('board/moves', [BoardController::class, 'move'])->name('board.moves.store');

    Route::prefix('board/reports/{feedbackReport}')->name('board.reports.')->group(function () {
        Route::get('/', [ReportController::class, 'show'])->name('show');
        Route::post('status', [ReportController::class, 'status'])->name('status');
        Route::post('priority', [ReportController::class, 'priority'])->name('priority');
        Route::post('assignee', [ReportController::class, 'assignee'])->name('assignee');
        Route::post('comments', [CommentController::class, 'store'])->name('comments.store');
        Route::post('prepared/send', [PreparedReplyController::class, 'send'])->name('prepared.send');
        Route::post('prepared/approve', [PreparedReplyController::class, 'approve'])->name('prepared.approve');
        Route::post('prepared/edit', [PreparedReplyController::class, 'edit'])->name('prepared.edit');
        Route::post('prepared/discard', [PreparedReplyController::class, 'discard'])->name('prepared.discard');
    });

    Route::get('agent-keys', [AgentKeyController::class, 'index'])->name('agent-keys.index');
    Route::post('agent-keys', [AgentKeyController::class, 'store'])->name('agent-keys.store');
    Route::post('agent-keys/{id}/revoke', [AgentKeyController::class, 'revoke'])->whereNumber('id')->name('agent-keys.revoke');
});

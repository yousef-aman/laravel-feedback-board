<?php

use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;
use YousefAman\FeedbackBoard\Http\Controllers\Api\AnswerController;
use YousefAman\FeedbackBoard\Http\Controllers\Api\CommentAttachmentController;
use YousefAman\FeedbackBoard\Http\Controllers\Api\ConfigController;
use YousefAman\FeedbackBoard\Http\Controllers\Api\EditController;
use YousefAman\FeedbackBoard\Http\Controllers\Api\MyReportsController;
use YousefAman\FeedbackBoard\Http\Controllers\Api\ReplyController;
use YousefAman\FeedbackBoard\Http\Controllers\Api\ReportAttachmentController;
use YousefAman\FeedbackBoard\Http\Controllers\Api\ReportController;
use YousefAman\FeedbackBoard\Http\Controllers\AssetController;
use YousefAman\FeedbackBoard\Http\Controllers\AttachmentController;
use YousefAman\FeedbackBoard\Http\Controllers\FixImageController;
use YousefAman\FeedbackBoard\Http\Controllers\IngestController;
use YousefAman\FeedbackBoard\Http\Middleware\AcceptJson;
use YousefAman\FeedbackBoard\Http\Middleware\ApplyReportPin;
use YousefAman\FeedbackBoard\Http\Middleware\AuthenticateFeedbackUser;
use YousefAman\FeedbackBoard\Http\Middleware\NoStore;
use YousefAman\FeedbackBoard\Http\Middleware\VerifyIngestSignature;

// Never left unauthenticated: feedback-board.auth is appended when a host's list lacks it.
Route::middleware(AuthenticateFeedbackUser::ensureIn(config('feedback-board.route_middleware', ['web', AuthenticateFeedbackUser::ALIAS])))
    ->prefix(config('feedback-board.route_prefix', 'feedback-board'))
    ->name('feedback-board.')
    ->group(function () {
        Route::get('attachments/{attachment}', [AttachmentController::class, 'show'])->name('attachments.show');
        Route::get('prepared-replies/{preparedReply}/image', [FixImageController::class, 'show'])->name('prepared-replies.image');
        Route::view('feedback', 'feedback-board::pages.feedback')->middleware(NoStore::class)->name('page');
        Route::view('feedback/board', 'feedback-board::pages.board')
            ->middleware([NoStore::class, 'can:viewAny,YousefAman\\FeedbackBoard\\Models\\FeedbackItem'])
            ->name('board.page');
    });

// AcceptJson is first so a guest gets a JSON 401 whatever Accept says; the pin is applied before authentication.
// The parameters have names that a host does not bind to its own models.
Route::middleware([AcceptJson::class, NoStore::class, ApplyReportPin::class, ...AuthenticateFeedbackUser::ensureIn(config('feedback-board.route_middleware', ['web', AuthenticateFeedbackUser::ALIAS]))])
    ->prefix(config('feedback-board.route_prefix', 'feedback-board').'/api/v1')
    ->name('feedback-board.api.v1.')
    ->where(array_fill_keys(['report', 'feedbackReport', 'feedbackComment'], '[0-9]{1,18}'))
    ->group(function () {
        Route::get('config', ConfigController::class)->name('config');

        Route::post('reports', [ReportController::class, 'store'])
            ->middleware('throttle:feedback-board-reports')->name('reports.store');
        // Published as {report} in 1.2; without the bindings, a host's own "report" does not replace it.
        Route::post('reports/{report}/attachments', [ReportAttachmentController::class, 'store'])->withoutMiddleware(SubstituteBindings::class)
            ->middleware('throttle:feedback-board-attachments')->name('reports.attachments.store');

        Route::get('reports', [MyReportsController::class, 'index'])->name('reports.index');
        Route::get('reports/{feedbackReport}', [MyReportsController::class, 'show'])->name('reports.show');
        Route::post('reports/{feedbackReport}/replies', [ReplyController::class, 'store'])
            ->middleware('throttle:feedback-board-replies')->name('reports.replies.store');
        Route::post('reports/{feedbackReport}/answer', [AnswerController::class, 'store'])
            ->middleware('throttle:feedback-board-replies')->name('reports.answer.store');
        Route::post('reports/{feedbackReport}/edit', [EditController::class, 'report'])
            ->middleware('throttle:feedback-board-replies')->name('reports.edit');
        Route::post('comments/{feedbackComment}/edit', [EditController::class, 'comment'])
            ->middleware('throttle:feedback-board-replies')->name('comments.edit');
        Route::post('comments/{feedbackComment}/attachments', [CommentAttachmentController::class, 'store'])
            ->middleware('throttle:feedback-board-attachments')->name('comments.attachments.store');

        require __DIR__.'/api-board.php';
    });

Route::middleware([AcceptJson::class, 'throttle:60,1', VerifyIngestSignature::class])
    ->prefix(config('feedback-board.route_prefix', 'feedback-board'))
    ->name('feedback-board.')
    ->post('ingest', IngestController::class)->name('ingest');

// Public, static and cookie-less: deliberately outside route_middleware (no session, no auth).
// No ".css" or ".js" extension: common nginx configs serve them from disk and 404 before PHP runs.
Route::prefix(config('feedback-board.route_prefix', 'feedback-board'))
    ->name('feedback-board.')
    ->group(function () {
        Route::get('assets/stylesheet', [AssetController::class, 'css'])->name('assets.css');
        Route::get('assets/{script}', [AssetController::class, 'script'])
            ->whereIn('script', ['button', 'form', 'screens', 'editor'])->name('assets.script');
    });

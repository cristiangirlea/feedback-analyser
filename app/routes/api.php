<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\CommentController;
use App\Http\Controllers\ImportController;
use App\Http\Controllers\InvestigationController;
use App\Http\Controllers\InvitationController;
use App\Http\Controllers\McpController;
use App\Http\Controllers\MemberController;
use App\Http\Controllers\QuestionController;
use App\Http\Controllers\SourceController;
use App\Http\Controllers\ThemeController;
use App\Http\Controllers\TokenController;
use App\Http\Controllers\TrendController;
use App\Http\Controllers\WorkspaceController;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Server\Middleware\ValidateOrigin;

// Public: the only API routes that take no token.
Route::middleware(['auth.token:credentials', 'throttle:auth'])->group(function (): void {
    Route::post('/register', [AuthController::class, 'register'])->name('auth.register');
    Route::post('/login', [AuthController::class, 'login'])->name('auth.login');
});

// With a bearer token, or with an email and password for an account that has no workspace left
// to sign in to. The secret names the inviting workspace, so the route carries no workspace id.
Route::post('/invitations/accept', [InvitationController::class, 'accept'])
    ->middleware(['auth.token:optional', 'throttle.either'])
    ->name('invitations.accept');

// The token picks the workspace; the limiter runs after it so it can count per token.
Route::middleware(['auth.token', 'throttle:api'])->group(function (): void {
    Route::post('/mcp', McpController::class)->middleware(ValidateOrigin::class)->name('mcp');
    Route::post('/logout', [AuthController::class, 'logout'])->name('auth.logout');
    Route::get('/me', [AuthController::class, 'me'])->name('auth.me');

    Route::get('/workspaces', [WorkspaceController::class, 'index'])->name('workspaces.index');
    Route::post('/workspaces', [WorkspaceController::class, 'store'])->name('workspaces.store');

    // Ids are bounded so an oversized number is a 404, not a database error.
    Route::prefix('/workspaces/{workspace}')
        ->middleware('workspace.match')
        ->where(['workspace' => '[0-9]{1,18}', 'user' => '[0-9]{1,18}', 'token' => '[0-9]{1,18}', 'invitation' => '[0-9]{1,18}', 'source' => '[0-9]{1,18}', 'import' => '[0-9]{1,18}', 'comment' => '[0-9]{1,18}', 'theme' => '[0-9]{1,18}', 'investigation' => '[0-9]{1,18}', 'question' => '[0-9]{1,18}'])
        ->group(function (): void {
            Route::get('/', [WorkspaceController::class, 'show'])->name('workspaces.show');
            Route::get('/retention/preview', [WorkspaceController::class, 'previewRetention'])->name('workspaces.retention.preview');
            Route::patch('/', [WorkspaceController::class, 'update'])->name('workspaces.update');
            Route::delete('/', [WorkspaceController::class, 'destroy'])->name('workspaces.destroy');

            Route::get('/members', [MemberController::class, 'index'])->name('members.index');
            Route::post('/members', [MemberController::class, 'store'])->name('members.store');
            Route::patch('/members/{user}', [MemberController::class, 'update'])->name('members.update');
            Route::delete('/members/{user}', [MemberController::class, 'destroy'])->name('members.destroy');

            Route::get('/invitations', [InvitationController::class, 'index'])->name('invitations.index');
            Route::delete('/invitations/{invitation}', [InvitationController::class, 'destroy'])->name('invitations.destroy');

            Route::get('/tokens', [TokenController::class, 'index'])->name('tokens.index');
            Route::post('/tokens', [TokenController::class, 'store'])->name('tokens.store');
            Route::delete('/tokens/{token}', [TokenController::class, 'destroy'])->name('tokens.destroy');

            Route::get('/sources', [SourceController::class, 'index'])->name('sources.index');
            Route::post('/sources', [SourceController::class, 'store'])->name('sources.store');
            Route::get('/sources/{source}', [SourceController::class, 'show'])->name('sources.show');
            Route::patch('/sources/{source}', [SourceController::class, 'update'])->name('sources.update');
            Route::delete('/sources/{source}', [SourceController::class, 'destroy'])->name('sources.destroy');

            Route::get('/sources/{source}/imports', [ImportController::class, 'index'])->name('imports.index');
            // Every byte of a file is read once, as a stream, to hash it, so uploads have a limit of their own on top of the API's.
            Route::post('/sources/{source}/imports', [ImportController::class, 'store'])->middleware('throttle:uploads')->name('imports.store');
            Route::get('/imports/{import}', [ImportController::class, 'show'])->name('imports.show');
            Route::get('/imports/{import}/preview', [ImportController::class, 'preview'])->name('imports.preview');
            Route::post('/imports/{import}/start', [ImportController::class, 'start'])->name('imports.start');
            Route::post('/imports/{import}/skip', [ImportController::class, 'skip'])->name('imports.skip');
            Route::post('/imports/{import}/resume', [ImportController::class, 'resume'])->name('imports.resume');
            Route::get('/imports/{import}/rows', [ImportController::class, 'rows'])->name('imports.rows');

            Route::get('/alerts', [TrendController::class, 'index'])->name('alerts.index');
            Route::get('/themes/{theme}/trend', [TrendController::class, 'show'])->name('themes.trend');
            Route::get('/themes', [ThemeController::class, 'index'])->name('themes.index');
            Route::get('/themes/board', [TrendController::class, 'board'])->name('themes.board');
            Route::get('/themes/{theme}', [ThemeController::class, 'show'])->name('themes.show');
            Route::get('/themes/{theme}/segments', [ThemeController::class, 'segments'])->name('themes.segments');
            Route::get('/themes/{theme}/split', [ThemeController::class, 'preview'])->name('themes.preview');
            foreach (['accept', 'rename', 'archive', 'merge', 'split', 'move'] as $action) {
                Route::post('/themes/{theme}/'.$action, [ThemeController::class, 'edit'])->defaults('action', $action)->name('themes.'.$action);
            }

            Route::post('/themes/{theme}/investigations', [InvestigationController::class, 'start'])->name('investigations.start');
            Route::get('/investigations', [InvestigationController::class, 'index'])->name('investigations.index');
            Route::get('/investigations/{investigation}', [InvestigationController::class, 'show'])->name('investigations.show');
            Route::patch('/investigations/{investigation}/draft', [InvestigationController::class, 'edit'])->name('investigations.edit');
            foreach (['approve', 'reject'] as $action) {
                Route::post('/investigations/{investigation}/'.$action, [InvestigationController::class, 'decide'])->defaults('action', $action)->name('investigations.'.$action);
            }
            Route::get('/investigations/{investigation}/export', [InvestigationController::class, 'export'])->name('investigations.export');

            Route::post('/questions', [QuestionController::class, 'store'])->name('questions.store');
            Route::get('/questions', [QuestionController::class, 'index'])->name('questions.index');
            Route::get('/questions/{question}', [QuestionController::class, 'show'])->name('questions.show');
            Route::put('/questions/{question}/feedback', [QuestionController::class, 'feedback'])->name('questions.feedback');

            Route::get('/comments', [CommentController::class, 'index'])->name('comments.index');
            Route::get('/comments/{comment}', [CommentController::class, 'show'])->name('comments.show');
        });
});

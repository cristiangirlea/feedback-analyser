<?php

use App\Comments\Retention;
use App\Console\Commands\CleanUploadsCommand;
use App\Console\Commands\GroupThemesCommand;
use App\Console\Commands\QueueRetentionCommand;
use App\Console\Commands\QueueTrendsCommand;
use App\Console\Commands\ResumeEmbeddingCommand;
use App\Console\Commands\ResumeMaskingCommand;
use App\Console\Commands\ResumeSentimentCommand;
use App\Console\Commands\SweepWorkspacesCommand;
use App\Embedding\EmbeddingResume;
use App\Http\Controllers\HealthController;
use App\Http\Middleware\AuthenticateApiToken;
use App\Http\Middleware\EnsureTokenAccess;
use App\Http\Middleware\KeepToolPost;
use App\Http\Middleware\ThrottleByTokenOrCredentials;
use App\Imports\UploadCleanup;
use App\Jobs\JobFailures;
use App\Logging\SecretRedactor;
use App\Masking\MaskingResume;
use App\Sentiment\SentimentResume;
use App\Support\DatabaseRateLimiter;
use App\Themes\ThemesSchedule;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\DeadlockException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'api/v1',
        then: function (): void {
            require __DIR__.'/../routes/tools.php';

            // Outside the API prefix and its middleware, so a probe is never throttled.
            Route::get('/healthz', [HealthController::class, 'live'])->name('health.live');
            Route::get('/readyz', [HealthController::class, 'ready'])->name('health.ready');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->prepend(KeepToolPost::class);
        // The token is read before the limiter, which counts per token and per person.
        $middleware->prependToPriorityList(before: ThrottleRequests::class, prepend: AuthenticateApiToken::class);
        // An address reaches its one normaliser as it was sent, so a control character at either end is refused, not dropped.
        $middleware->trimStrings(except: [
            'email',
            // A form must name each ability exactly, just like JSON.
            'abilities.*',
            // The confirmation must match even at the ends of the name.
            fn (Request $request): bool => $request->isMethod('DELETE') && preg_match('~^api/v1/workspaces/[0-9]+$~', $request->decodedPath()) === 1,
        ]);
        // Every API route charges its limit before checking what the bearer may do.
        $middleware->api(prepend: [
            AuthenticateApiToken::class,
            ThrottleByTokenOrCredentials::class,
            EnsureTokenAccess::class,
        ]);
    })
    ->withSchedule(function (Schedule $schedule): void {
        // Rows of rate-limit windows that have ended; a request never pays for this.
        $schedule->call(fn () => app(DatabaseRateLimiter::class)->prune())->name('rate-limits:prune')->everyTenMinutes()->withoutOverlapping();
        // Uploads that are due; run by `php artisan schedule:run` every minute. The interval is the one the sweep allows for.
        $schedule->command(CleanUploadsCommand::class)->cron('*/'.UploadCleanup::SWEEP_MINUTES.' * * * *')->withoutOverlapping();
        $schedule->command(SweepWorkspacesCommand::class)->everyTenMinutes()->withoutOverlapping();
        // Masking that no queued run carries on: after an upgrade, a lost dispatch, or the synchronous queue.
        $schedule->command(ResumeMaskingCommand::class)->cron('*/'.MaskingResume::MINUTES.' * * * *')->withoutOverlapping();
        // Embedding that no queued run carries on: comments stored before an upgrade, segments, the synchronous queue, a pause's end.
        $schedule->command(ResumeEmbeddingCommand::class)->cron('*/'.EmbeddingResume::MINUTES.' * * * *')->withoutOverlapping();
        $schedule->command(ResumeSentimentCommand::class)->cron('*/'.SentimentResume::MINUTES.' * * * *')->withoutOverlapping();
        // New segments offered to the existing themes, and the scheduled grouping of the unassigned ones (THEMES_GROUP_CRON).
        $schedule->command(GroupThemesCommand::class, ['assign'])->cron('*/'.ThemesSchedule::ASSIGN_MINUTES.' * * * *')->withoutOverlapping();
        $schedule->command(GroupThemesCommand::class, ['name'])->cron('*/'.ThemesSchedule::ASSIGN_MINUTES.' * * * *')->withoutOverlapping();
        $schedule->command(QueueRetentionCommand::class)->dailyAt(Retention::DAILY_AT)->timezone('UTC')->withoutOverlapping();
        $schedule->command(QueueTrendsCommand::class)->daily()->withoutOverlapping();
        $schedule->command(GroupThemesCommand::class, ['group'])->cron(Config::string('themes.schedule'))->withoutOverlapping();
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // The application has no pages: every error is JSON.
        $exceptions->shouldRenderJsonWhen(fn (): bool => true);

        // Stripped of statement values and secrets before any logger sees it, so nothing depends
        // on which channel resolves: the framework's fallback logger gets the same safe record.
        $exceptions->report(function (Throwable $e): void {
            // Tool errors can carry arguments or literal ids in a statement.
            if (app()->bound('request') && request()->routeIs('tool.*', 'mcp')) {
                Log::error('A tool call failed.', ['exception' => $e::class]);

                return;
            }

            if (app()->bound('request') && request()->routeIs('questions.*')) {
                Log::error('A question request failed.', ['exception' => $e::class]);

                return;
            }

            if (app()->bound('request') && request()->routeIs('investigations.*')) {
                Log::error('An investigation request failed.', ['exception' => $e::class]);

                return;
            }

            $job = app(JobFailures::class)->jobOf($e);

            // What comes out of a job is named and no more: its message, a statement or its values can hold what a customer wrote.
            if ($job !== null) {
                Log::error('A job failed.', ['job' => $job, 'exception' => $e::class]);

                return;
            }

            Log::error(SecretRedactor::message($e), ['exception' => SecretRedactor::flatten($e)]);
        })->stop();

        // Every other error is rendered here, so the answer never carries debug detail, whatever APP_DEBUG says.
        $exceptions->render(function (Throwable $e) {
            if ($e instanceof ValidationException || $e instanceof AuthenticationException || $e instanceof HttpResponseException) {
                return null;
            }

            if ($e instanceof PDOException && (string) $e->getCode() === '57014' && request()->routeIs('tool.*')) {
                return response()->json(['message' => 'The tool took too long.'], 503);
            }

            // Two writes that collide (a deadlock, a lock that could not be had) are worth a retry, not a 500.
            for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
                $collided = $cause instanceof DeadlockException
                    || ($cause instanceof PDOException && in_array((string) $cause->getCode(), ['40P01', '40001', '55P03'], true));

                if ($collided) {
                    return response()->json(['message' => 'The request collided with another one. Try again.'], 503, ['Retry-After' => '1']);
                }
            }

            $status = $e instanceof HttpExceptionInterface ? $e->getStatusCode() : 500;
            $headers = $e instanceof HttpExceptionInterface ? $e->getHeaders() : [];

            // One answer for every missing thing, so a model name or an id never leaks.
            $message = match (true) {
                $status === 404 => 'Not found.',
                $status >= 500 => 'Server Error',
                default => $e->getMessage() !== '' ? $e->getMessage() : 'The request was refused.',
            };

            return response()->json(['message' => $message], $status, $headers);
        });
    })
    ->create();

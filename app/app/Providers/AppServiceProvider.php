<?php

namespace App\Providers;

use App\Analyst\AnalystCalls;
use App\Ask\ModelWriter;
use App\Embedding\EmbeddingSettings;
use App\Http\Middleware\AuthenticateApiToken;
use App\Http\Middleware\ReservingThrottle;
use App\Jobs\DispatchGuard;
use App\Jobs\GroupWorkspaceJob;
use App\Jobs\GuardedDispatcher;
use App\Jobs\JobFailures;
use App\Jobs\MaskImportJob;
use App\Jobs\WorkspaceJob;
use App\Logging\RedactSecrets;
use App\Masking\MaskingSettings;
use App\Models\ApiToken;
use App\Models\FailedJob;
use App\Queue\SettlingDatabaseConnector;
use App\Search\BridgeReranker;
use App\Search\LivingWorkspaceRecorder;
use App\Segmentation\Segmenter;
use App\Support\BootChecks;
use App\Support\ConnectionName;
use App\Support\DatabaseRateLimiter;
use App\Support\EmailAddress;
use App\Support\GateLimit;
use App\Support\MigrationConnection;
use App\Support\RequestBody;
use App\Support\WorkspaceContext;
use App\Support\WorkspaceSession;
use App\Themes\ThemesSettings;
use App\Workspaces\ErasureLock;
use Citable\Retrieval\Answer\Writer;
use Citable\Retrieval\Record\SearchRecorder;
use Citable\Retrieval\Rerank\Reranker;
use Illuminate\Bus\Dispatcher;
use Illuminate\Cache\RateLimiter as FrameworkRateLimiter;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Http\Request;
use Illuminate\Log\LogManager;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Queue\Queue;
use Illuminate\Queue\QueueManager;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use RuntimeException;
use Throwable;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Scoped: a new one for every request and every queue job.
        $this->app->scoped(WorkspaceContext::class);

        // The connection is named here, once: a migration run moves the default to its own.
        $this->app->singleton(WorkspaceSession::class, fn (Application $app): WorkspaceSession => new WorkspaceSession(
            $app->make(DatabaseManager::class),
            (string) ConnectionName::base(Config::string('database.default')),
            fn (): ?int => $app->make(WorkspaceContext::class)->id(),
        ));

        // Limits are reserved in the database: all of a request's at once, or none.
        $this->app->extend(FrameworkRateLimiter::class, fn (FrameworkRateLimiter $limiter, Application $app): DatabaseRateLimiter => new DatabaseRateLimiter(
            $app->make('cache')->store(),
            $app->make(DatabaseManager::class),
            fn (): string => Config::string('app.key'),
            ConnectionName::base(Config::string('database.default')),
        ));
        $this->app->singleton(DatabaseRateLimiter::class, fn (Application $app): DatabaseRateLimiter => $app->make(FrameworkRateLimiter::class));
        $this->app->bind(ThrottleRequests::class, ReservingThrottle::class);

        // The retrieval package's fused mode with rerank scores its candidates through the bridge.
        $this->app->bind(Reranker::class, BridgeReranker::class);
        $this->app->bind(Writer::class, ModelWriter::class);
        $this->app->extend(SearchRecorder::class, fn (SearchRecorder $records, Application $app): LivingWorkspaceRecorder => new LivingWorkspaceRecorder($records, $app->make(ErasureLock::class)));

        $this->app->singleton(MigrationConnection::class);
        $this->app->singleton(DispatchGuard::class);
        $this->app->singleton(JobFailures::class);
        // The analyst speaks the bridge's protocol, so it has the bridge's client on its own address and token.
        $this->app->singleton(AnalystCalls::CLIENT, fn () => AnalystCalls::makeClient(Config::get('analyst.url'), Config::get('analyst.token'), Config::get('analyst.request_timeout_ms')));
        $this->app->bind(Segmenter::class, fn (): Segmenter => new Segmenter(Config::boolean('segments.clauses'), Config::string('segments.default_language')));

        // The bus asks the guard before any workspace job leaves it.
        $this->app->extend(Dispatcher::class, fn (Dispatcher $bus, Application $app): Dispatcher => new GuardedDispatcher(
            $app,
            fn (?string $connection = null) => $app->make(QueueFactory::class)->connection($connection),
        ));

        // The database queue settles a job's open transaction before it writes to its own table.
        $this->callAfterResolving('queue', function (QueueManager $queue): void {
            $queue->addConnector('database', fn (): SettlingDatabaseConnector => new SettlingDatabaseConnector($this->app->make(DatabaseManager::class)));
        });

        $this->redactSecretsInEveryLogChannel();

        BootChecks::keepMigrationConnectionApart([
            'database' => ['default_connection' => Config::get('database.default')],
            'cache' => Config::get('cache'),
            'session' => Config::get('session'),
            'queue' => Config::get('queue'),
        ]);

        BootChecks::run(
            $this->app->environment(),
            Config::boolean('app.debug'),
            Config::get('logging.default'),
            Config::array('logging.channels'),
            $this->app->make(LogManager::class),
        );

        // Only what serves needs the key: a build or a console command runs without one.
        if (! $this->app->runningInConsole()) {
            BootChecks::requireApplicationKey(Config::get('app.key'), Config::string('app.cipher'));
        }
    }

    public function boot(): void
    {
        // The token middleware sets the user; without it nobody is signed in.
        Auth::viaRequest('api-token', fn (): null => null);

        $this->configureRateLimiting();
        $this->keepPrivilegedPathsToTheirCommands();
        $this->keepTheDatabaseSessionInStep();
        $this->runQueueJobsInTheirWorkspace();
        $this->letTheWorkerShowItIsAlive();
        $this->refuseMaskingSettingsThatCannotWork();
    }

    // Read in boot: the bridge's provider merges its settings in its own register.
    private function refuseMaskingSettingsThatCannotWork(): void
    {
        $problems = MaskingSettings::problems(
            Config::integer('masking.job_seconds'),
            Config::integer('masking.job_timeout'),
            Config::get('ai_bridge.request_timeout_ms'),
            Config::integer('queue.connections.database.retry_after'),
            Config::get('ai_bridge.url'),
            Config::get('ai_bridge.token'),
        );

        $problems = [...$problems, ...EmbeddingSettings::problems(
            Config::integer('embedding.window_chars'),
            Config::integer('embedding.batch_texts'),
            Config::integer('embedding.task_timeout_ms'),
            Config::integer('embedding.job_seconds'),
            Config::integer('embedding.job_timeout'),
            Config::get('ai_bridge.request_timeout_ms'),
            Config::integer('queue.connections.database.retry_after'),
        )];

        $problems = [...$problems, ...EmbeddingSettings::problems(
            Config::integer('sentiment.text_chars'),
            Config::integer('sentiment.batch_texts'),
            Config::integer('sentiment.task_timeout_ms'),
            Config::integer('sentiment.job_seconds'),
            Config::integer('sentiment.job_timeout'),
            Config::get('ai_bridge.request_timeout_ms'),
            Config::integer('queue.connections.database.retry_after'),
            'SENTIMENT',
        )];

        $problems = [...$problems, ...ThemesSettings::problems(
            Config::string('themes.engine'),
            Config::float('themes.bound'),
            Config::integer('themes.min_group_size'),
            Config::integer('themes.groups'),
            Config::string('themes.schedule'),
            Config::integer('themes.task_timeout_ms'),
            Config::integer('themes.job_seconds'),
            Config::integer('themes.job_timeout'),
            Config::integer('analyst.request_timeout_ms'),
            Config::integer('queue.connections.database.retry_after'),
        )];

        $problems = [...$problems, ...ThemesSettings::namingProblems(
            Config::integer('themes.name_task_timeout_ms'),
            Config::integer('themes.name_job_seconds'),
            Config::integer('themes.name_job_timeout'),
            Config::integer('analyst.request_timeout_ms'),
            Config::integer('queue.connections.database.retry_after'),
        )];

        if ($problems !== []) {
            throw new RuntimeException(implode(' ', $problems));
        }
    }

    // The session is checked and given the setting when it opens, and given it again whenever a transaction's end may have undone it.
    private function keepTheDatabaseSessionInStep(): void
    {
        $session = fn (): WorkspaceSession => $this->app->make(WorkspaceSession::class);

        Event::listen(ConnectionEstablished::class, fn (ConnectionEstablished $event) => $session()->opened($event->connection));
        Event::listen(TransactionRolledBack::class, fn (TransactionRolledBack $event) => $session()->rolledBack($event->connection));
        Event::listen(TransactionCommitted::class, fn (TransactionCommitted $event) => $session()->committed($event->connection));

        // A connection made while the framework started was made before anyone listened.
        foreach ($this->app->make(DatabaseManager::class)->getConnections() as $connection) {
            $this->app->make(MigrationConnection::class)->opened($connection);
            $session()->opened($connection);
        }
    }

    /**
     * The id is lifted out of the job into the payload, so the worker can set it before the job
     * is rebuilt. A job runs in that workspace or in none: never in the one of the code that
     * dispatched it, and never in the one of the job before.
     */
    private function runQueueJobsInTheirWorkspace(): void
    {
        // On the class, not the facade: the facade would build the queue's connection at every start.
        Queue::createPayloadUsing(function (?string $connection, ?string $queue, array $payload): array {
            $job = $payload['data']['command'] ?? null;

            if (! is_object($job)) {
                return [WorkspaceJob::PAYLOAD_KEY => null];
            }

            // Already answered when the bus took the job; asked here for a job pushed on a queue directly.
            $this->app->make(DispatchGuard::class)->checkPayload($job);

            if (! $job instanceof WorkspaceJob) {
                return [WorkspaceJob::PAYLOAD_KEY => null];
            }

            $metadata = [WorkspaceJob::PAYLOAD_KEY => $job->workspaceId];
            if ($job instanceof GroupWorkspaceJob) {
                $metadata['groupingMode'] = $job->mode;
            }
            if ($job instanceof MaskImportJob) {
                $metadata[MaskImportJob::IMPORT_KEY] = $job->importId;
            }

            return $metadata;
        });

        $context = fn (): WorkspaceContext => $this->app->make(WorkspaceContext::class);
        $workspaceOf = function (Job $job): ?int {
            $workspaceId = $job->payload()[WorkspaceJob::PAYLOAD_KEY] ?? null;

            return is_int($workspaceId) && $workspaceId > 0 ? $workspaceId : null;
        };

        Event::listen(JobProcessing::class, fn (JobProcessing $event) => $context()->enterJob($workspaceOf($event->job)));
        Event::listen(JobProcessed::class, fn () => $context()->leaveJob());

        // A job run at once fails after this event, and its failed() hook still belongs to its
        // own workspace; a worker has run the hook already. Either way the job is left once.
        $failing = [];
        $failures = fn (): JobFailures => $this->app->make(JobFailures::class);
        Event::listen(JobExceptionOccurred::class, function (JobExceptionOccurred $event) use (&$failing, $context, $failures): void {
            $failures()->note($event->exception, $event->job->resolveName());

            if ($event->job instanceof SyncJob && ! $event->job->hasFailed()) {
                $failing[spl_object_id($event->job)] = true;

                return;
            }

            $context()->leaveJob();
        });
        Event::listen(JobFailed::class, function (JobFailed $event) use (&$failing, $context, $failures, $workspaceOf): void {
            $failures()->note($event->exception, $event->job->resolveName());
            $this->recordFailure($event, $workspaceOf($event->job));

            if (isset($failing[spl_object_id($event->job)])) {
                unset($failing[spl_object_id($event->job)]);
                $context()->leaveJob();
            }
        });
    }

    // What is kept of a failure: classes, ids, a count and the time, and nothing that could be text.
    private function recordFailure(JobFailed $event, ?int $workspaceId): void
    {
        try {
            // In a transaction of its own: if the row cannot be written, the caller's transaction is not lost with it.
            DB::transaction(function () use ($event, $workspaceId): void {
                // A timeout can arrive before the worker enters the job's workspace.
                if ($workspaceId !== null && ! app(WorkspaceContext::class)->run(
                    $workspaceId,
                    fn () => app(ErasureLock::class)->share($workspaceId),
                )) {
                    return;
                }

                FailedJob::query()->create([
                    'job_class' => JobFailures::className($event->job->resolveName()),
                    'job_workspace_id' => $workspaceId,
                    'attempts' => $event->job->attempts(),
                    'exception_class' => $event->exception::class,
                    'failed_at' => now()->utc(),
                ]);
            });
        } catch (Throwable $e) {
            // The record is a convenience; losing it must not hide the failure it is about.
            report($e);
        }
    }

    /**
     * Each turn of the worker's loop touches a file, which the container's health check reads:
     * a worker that hangs or is stopped goes quiet and turns unhealthy.
     */
    private function letTheWorkerShowItIsAlive(): void
    {
        Event::listen(Looping::class, function (): void {
            touch(Config::string('queue.heartbeat.file'));
        });
    }

    /**
     * The connection of the owning role answers to the migrate commands only, and the worker
     * prints fixed lines only: its JSON output would carry the text of an exception.
     */
    private function keepPrivilegedPathsToTheirCommands(): void
    {
        $migration = fn (): MigrationConnection => $this->app->make(MigrationConnection::class);

        Event::listen(CommandStarting::class, function (CommandStarting $event) use ($migration): void {
            if ($event->command === 'queue:work' && $event->input->hasParameterOption('--json')) {
                throw new RuntimeException('The queue worker does not run with --json: that output would carry exception text past the redaction of the log.');
            }

            $migration()->commandStarting($event->command);
        });
        Event::listen(CommandFinished::class, fn (CommandFinished $event) => $migration()->commandFinished($event->command));
        Event::listen(ConnectionEstablished::class, fn (ConnectionEstablished $event) => $migration()->opened($event->connection));
    }

    // Done here and not per channel, so a channel chosen later cannot be left out.
    private function redactSecretsInEveryLogChannel(): void
    {
        foreach (array_keys(Config::array('logging.channels')) as $channel) {
            $taps = Config::array("logging.channels.{$channel}.tap", []);

            if (! in_array(RedactSecrets::class, $taps, true)) {
                Config::set("logging.channels.{$channel}.tap", [...$taps, RedactSecrets::class]);
            }
        }
    }

    private function configureRateLimiting(): void
    {
        RateLimiter::for('auth', $this->authLimits(...));
        RateLimiter::for('api', $this->apiLimits(...));
        RateLimiter::for('exports', fn (): Limit => Limit::perMinute(Config::integer('limits.exports.per_user'))->by('exports:'.Auth::id()));
        RateLimiter::for('uploads', fn (): Limit => Limit::perMinute(Config::integer('limits.uploads.per_user'))->by('uploads:'.Auth::id()));
    }

    /**
     * @return list<Limit>
     */
    private function authLimits(Request $request): array
    {
        // The same value the lookup uses; an address that cannot be one is refused before any key exists.
        $email = EmailAddress::fromBody($request->routeIs('workspaces.destroy')
            ? ['email' => $request->user()->email]
            : RequestBody::of($request));

        $limits = [
            // First and on its own: an address at its limit reaches no email's counter, and the answer shows only this one.
            GateLimit::perMinute(Config::integer('limits.auth.per_address'))->by('address:'.$request->ip()),
            Limit::perMinute(Config::integer('limits.auth.per_email_and_address'))->by('email:'.$email.'|'.$request->ip()),
        ];

        // Holds across addresses, so a spread-out guesser is slowed too. The price: someone who
        // knows an email can keep its owner from signing in for as long as they keep this full.
        if ($email !== '') {
            $limits[] = Limit::perMinute(Config::integer('limits.auth.per_email'))->by('email-anywhere:'.$email);
        }

        return $limits;
    }

    /**
     * @return list<Limit>
     */
    private function apiLimits(Request $request): array
    {
        $token = $request->attributes->get(AuthenticateApiToken::TOKEN_ATTRIBUTE);
        $tokenId = $token instanceof ApiToken ? $token->id : 0;

        return [
            Limit::perMinute(Config::integer('limits.api.per_token'))->by('token:'.$tokenId),
            Limit::perMinute(Config::integer('limits.api.per_user'))->by('user:'.Auth::id()),
        ];
    }
}

<?php

namespace App\Console\Commands;

use App\Demo\BitextSample;
use App\Enums\ImportStatus;
use App\Enums\Role;
use App\Enums\RowStatus;
use App\Imports\ColumnMapping;
use App\Imports\ImportIntake;
use App\Imports\Preview;
use App\Imports\UploadUnavailable;
use App\Models\Import;
use App\Models\ImportRow;
use App\Models\Membership;
use App\Models\Source;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Audit;
use App\Support\EmailAddress;
use App\Support\WorkspaceContext;
use App\Support\WorkspaceLocks;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Sleep;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Throwable;

/**
 * Loads a demo workspace from the Bitext customer support file, through the same import and
 * masking stages as an upload. It makes only what a person would make through the API: the
 * workspace, its source and one import. It prints ids, counts and codes, never a row's text.
 */
final class DemoSeedCommand extends Command
{
    public const string WORKSPACE_NAME = 'Demo: Bitext customer support';

    public const string SOURCE_NAME = 'Bitext customer support sample';

    public const int DEFAULT_ROWS = 10000;

    public const int DEFAULT_WAIT_SECONDS = 1800;

    // Masking waits for the bridge, or a row holds it for a person: the import goes on without the command.
    public const int PAUSED = 3;

    public const int TIMED_OUT = 4;

    private const int POLL_SECONDS = 5;

    // Two seeds at once take turns on this, so they make one demo workspace between them.
    private const int LOCK_KEY = 1684368751;

    protected $signature = 'demo:seed
        {--owner= : The email of an existing account, which becomes the owner of the demo workspace}
        {--file= : The pinned Bitext customer support CSV file}
        {--rows='.self::DEFAULT_ROWS.' : How many rows to import, sampled with a fixed seed}
        {--wait : Follow the import until it ends, and print its counts}
        {--wait-seconds='.self::DEFAULT_WAIT_SECONDS.' : The longest --wait follows the import}';

    protected $description = 'Load a demo workspace from the Bitext customer support file, through the import and masking stages';

    public function handle(WorkspaceContext $context, ImportIntake $intake, Preview $preview): int
    {
        $email = EmailAddress::normalise($this->option('owner'));
        $file = $this->option('file');
        $rows = self::wholeNumber($this->option('rows'));
        $waitSeconds = self::wholeNumber($this->option('wait-seconds'));

        if ($email === null || $email === '') {
            return $this->refuse('Give the email of an existing account with --owner=EMAIL.');
        }

        if (! is_string($file) || $file === '') {
            return $this->refuse('Give the Bitext file with --file=PATH.');
        }

        if ($rows === null) {
            return $this->refuse('--rows must be a whole number of at least 1.');
        }

        if ($waitSeconds === null) {
            return $this->refuse('--wait-seconds must be a whole number of at least 1.');
        }

        $owner = User::query()->where('email', $email)->first();

        if ($owner === null) {
            return $this->refuse('There is no account with the email given with --owner.');
        }

        try {
            ImportIntake::ensureConfigured();
        } catch (ServiceUnavailableHttpException) {
            $this->error('Imports are not set up on this installation: IMPORT_DEDUP_KEY is missing.');

            return self::FAILURE;
        }

        try {
            $all = BitextSample::read($file);
        } catch (RuntimeException $e) {
            return $this->refuse($e->getMessage());
        }

        if ($rows > count($all)) {
            return $this->refuse(sprintf('--rows is more than the %d rows of the file.', count($all)));
        }

        $temporary = tempnam(sys_get_temp_dir(), 'demo-seed-');

        if ($temporary === false) {
            $this->error('A temporary file cannot be made.');

            return self::FAILURE;
        }

        try {
            BitextSample::write(BitextSample::sample($all, $rows), $temporary);
            unset($all);

            return $this->seed($context, $intake, $preview, $owner, $temporary, $rows, $waitSeconds);
        } catch (AuthorizationException) {
            $this->error('The account given with --owner may not import into the demo workspace: it needs the role of editor or owner there.');

            return self::FAILURE;
        } catch (ValidationException $e) {
            $this->error('The import refused the column mapping: '.implode(' ', array_merge(...array_values($e->errors()))));

            return self::FAILURE;
        } catch (HttpExceptionInterface $e) {
            $this->error('The import refused the sample: '.($e->getMessage() !== '' ? $e->getMessage() : 'HTTP status '.$e->getStatusCode()).'.');

            return self::FAILURE;
        } catch (Throwable $e) {
            // The class only: a message can carry a statement and its values.
            $this->error('The seed stopped with '.$e::class.'.');

            return self::FAILURE;
        } finally {
            @unlink($temporary);
        }
    }

    private function seed(WorkspaceContext $context, ImportIntake $intake, Preview $preview, User $owner, string $file, int $rows, int $waitSeconds): int
    {
        $workspaceId = $this->demoWorkspace($context, $owner);

        return $context->run($workspaceId, function () use ($intake, $preview, $owner, $file, $rows, $waitSeconds, $workspaceId): int {
            $guard = self::guard($owner);
            $source = $this->demoSource($guard, $owner);

            try {
                [$import, $created] = $intake->receive($source->id, $file, true, $guard, $owner->id);
            } catch (UploadUnavailable $e) {
                $this->error("The import refused the sample ({$e->reason}).");

                return self::FAILURE;
            } finally {
                // The upload disk has its copy now; the sample's text is not left here while the import runs.
                @unlink($file);
            }

            // An earlier run that stopped between the upload and its start is started now.
            $started = $import->status === ImportStatus::Uploaded;

            if ($started) {
                try {
                    $import = $intake->start($import, ColumnMapping::from(['text' => BitextSample::TEXT, 'labels' => ['category', 'intent']]), $preview->of($import), $guard, $owner->id);
                } catch (ConflictHttpException) {
                    // Another run started it meanwhile: the same import, followed the same way.
                    $import = Import::query()->findOrFail($import->id);
                    $started = false;
                }
            }

            $this->line("workspace {$workspaceId}, source {$source->id}, import {$import->id}: {$rows} rows sent, status {$import->status->value}");

            if (! $created && ! $started) {
                $this->line('This file was imported into the demo workspace before; nothing new was queued.');
            }

            return $this->option('wait') === true ? $this->follow($import->id, $waitSeconds) : self::SUCCESS;
        });
    }

    /**
     * The demo workspace of this account, found by its marker among the account's own
     * workspaces, or made with the account as its owner.
     */
    private function demoWorkspace(WorkspaceContext $context, User $owner): int
    {
        return DB::transaction(function () use ($context, $owner): int {
            DB::select('select pg_advisory_xact_lock(?)', [self::LOCK_KEY]);

            // Only where the account is an owner: a demo workspace it was only invited to is another account's.
            $ids = Membership::acrossWorkspacesFor($owner->id)->where('role', Role::Owner)->orderBy('workspace_id')->pluck('workspace_id');

            foreach ($ids as $id) {
                $id = (int) $id;

                if ($context->run($id, fn (): bool => Workspace::query()->whereKey($id)->where('demo', true)->exists())) {
                    return $id;
                }
            }

            $workspace = new Workspace(['name' => self::WORKSPACE_NAME]);
            $workspace->demo = true;
            $workspace->save();

            $context->run($workspace->id, function () use ($owner): void {
                Membership::query()->create(['user_id' => $owner->id, 'role' => Role::Owner]);
            });

            $this->line("Made the demo workspace {$workspace->id} with the account as its owner.");

            return $workspace->id;
        });
    }

    /**
     * The source of the demo, by its fixed name in the demo workspace, or a new one.
     *
     * @param  Closure(): void  $guard
     */
    private function demoSource(Closure $guard, User $owner): Source
    {
        return DB::transaction(function () use ($guard, $owner): Source {
            $guard();

            $source = Source::query()->where('name', self::SOURCE_NAME)->orderBy('id')->lockForUpdate()->first();

            if ($source !== null) {
                return $source;
            }

            $source = Source::query()->create(['name' => self::SOURCE_NAME, 'column_mapping' => ['text' => BitextSample::TEXT, 'labels' => ['category', 'intent']]]);
            Audit::record(Audit::SOURCE_CREATED, Audit::SUBJECT_SOURCE, $source->id, $owner->id);

            return $source;
        });
    }

    /**
     * The locks a write takes, in the one order, and the same check of who may import as a
     * request has: here the account acts, with no token.
     *
     * @return Closure(): void
     */
    private static function guard(User $owner): Closure
    {
        return function () use ($owner): void {
            $locks = app(WorkspaceLocks::class);
            $locks->workspace();
            $locks->memberships([$owner->id]);

            Gate::forUser($owner)->authorize('manageSources', Workspace::query()->findOrFail(app(WorkspaceContext::class)->id()));
        };
    }

    // Reads the import until it ends, pauses or the time is up.
    private function follow(int $importId, int $waitSeconds): int
    {
        $deadline = now()->addSeconds($waitSeconds);

        while (true) {
            $import = Import::query()->findOrFail($importId);

            if ($import->status === ImportStatus::Finished) {
                $this->line("import {$importId} finished: ".$this->counts($importId));

                return self::SUCCESS;
            }

            if ($import->status === ImportStatus::Failed) {
                $reason = $import->report['reason'] ?? 'unknown';
                $this->error("import {$importId} failed (".(is_string($reason) ? $reason : 'unknown').'): '.$this->counts($importId));

                return self::FAILURE;
            }

            if ($import->isHeld()) {
                $this->error("import {$importId} is held: masking waits for a person to skip or resume line {$import->mask_held_line} ({$import->mask_held_reason}). ".$this->counts($importId));

                return self::PAUSED;
            }

            if (is_string($import->mask_paused_until) && Carbon::parse($import->mask_paused_until, 'UTC')->isFuture()) {
                $this->error("import {$importId} is paused: masking waits for the bridge, which is not answering or not set up. The import goes on by itself once the bridge answers; run this again to follow it. ".$this->counts($importId));

                return self::PAUSED;
            }

            $left = (int) ceil(now()->diffInSeconds($deadline, false));

            if ($left <= 0) {
                $this->error("import {$importId} has not ended within {$waitSeconds} seconds (status {$import->status->value}). It goes on in the queue; run this again to follow it. ".$this->counts($importId));

                return self::TIMED_OUT;
            }

            Sleep::for(min(self::POLL_SECONDS, $left))->seconds();
        }
    }

    private function counts(int $importId): string
    {
        $counted = [];

        foreach (ImportRow::query()->where('import_id', $importId)->groupBy('status')->selectRaw('status, count(*) as counted')->get() as $row) {
            $counted[$row->status->value] = (int) $row->getAttribute('counted');
        }

        $of = fn (RowStatus $status): int => $counted[$status->value] ?? 0;

        return sprintf('stored %d, quarantined %d, duplicate %d, pending %d', $of(RowStatus::Stored), $of(RowStatus::Quarantined), $of(RowStatus::Duplicate), $of(RowStatus::Pending));
    }

    private function refuse(string $message): int
    {
        $this->error($message);

        return self::INVALID;
    }

    private static function wholeNumber(mixed $value): ?int
    {
        return is_string($value) && preg_match('/\A[1-9][0-9]{0,8}\z/', $value) === 1 ? (int) $value : null;
    }
}

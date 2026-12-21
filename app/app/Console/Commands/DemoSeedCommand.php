<?php

namespace App\Console\Commands;

use App\Demo\BitextPin;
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
use Illuminate\Support\Sleep;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\Console\Input\StreamableInputInterface;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;
use Throwable;

/**
 * Loads a demo workspace from the Bitext customer support file, through the same import and
 * masking stages as an upload. It makes only what a person would make through the API: the
 * workspace, its source and one import. It prints ids, counts, codes and the paths of its own
 * temporary files, never a row's text.
 */
final class DemoSeedCommand extends Command
{
    public const string WORKSPACE_NAME = 'Demo: Bitext customer support';

    public const string SOURCE_NAME = 'Bitext customer support sample';

    public const int DEFAULT_ROWS = 10000;

    public const int DEFAULT_WAIT_SECONDS = 1800;

    // Masking waits for the bridge, or a row holds it for a person; the message says which.
    public const int PAUSED = 3;

    public const int TIMED_OUT = 4;

    // Each run keeps its temporary files in a directory of its own named with this, in the system's temporary directory.
    public const string TEMPORARY_PREFIX = 'demo-seed-';

    // Holds the process id of the run that made the directory, so a sweep can tell a stopped run's from a live one's.
    public const string OWNER_FILE = 'owner';

    // Far past the moment between making a directory and writing its owner file, so a run just starting is never swept.
    public const int STALE_SECONDS = 3 * 3600;

    private const int POLL_SECONDS = 5;

    // Two seeds at once take turns on this, so they make one demo workspace between them.
    private const int LOCK_KEY = 1684368751;

    protected $signature = 'demo:seed
        {--owner= : The email of an existing account, which becomes the owner of the demo workspace}
        {--file= : The pinned Bitext customer support CSV file, or - to read it from standard input}
        {--rows='.self::DEFAULT_ROWS.' : How many rows to import, sampled with a fixed seed}
        {--wait : Follow the import until it ends, and print its counts}
        {--wait-seconds='.self::DEFAULT_WAIT_SECONDS.' : The longest --wait follows the import}
        {--temporary-directory= : A directory for the temporary files of this run, directly in the system temporary directory and named '.self::TEMPORARY_PREFIX.'*, made by the command and removed when it ends; one that exists is refused}';

    protected $description = 'Load a demo workspace from the Bitext customer support file, through the import and masking stages';

    /** @var list<string> the temporary files of this run that are not removed yet */
    private array $temporaries = [];

    // This run's own temporary directory, made by this run and removed when it ends.
    private ?string $directory = null;

    public function handle(WorkspaceContext $context, ImportIntake $intake, Preview $preview, BitextPin $pin): int
    {
        $email = EmailAddress::normalise($this->option('owner'));
        $file = $this->option('file');
        $rows = self::wholeNumber($this->option('rows'));
        $waitSeconds = self::wholeNumber($this->option('wait-seconds'));

        if ($email === null || $email === '') {
            return $this->refuse('Give the email of an existing account with --owner=EMAIL.');
        }

        if (! is_string($file) || $file === '') {
            return $this->refuse('Give the Bitext file with --file=PATH, or --file=- to read it from standard input.');
        }

        if (self::namesStreamWrapper($file)) {
            return $this->refuse('--file takes the path of a file, or -; a URL or another stream is not opened.');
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

        $given = $this->option('temporary-directory');

        // Only where the sweep looks, so one a stopped run leaves is removed later too.
        if (is_string($given) && ! self::isSweptPath($given)) {
            return $this->refuse('--temporary-directory must be directly in '.sys_get_temp_dir().', with a name that starts with '.self::TEMPORARY_PREFIX.'.');
        }

        // Before the sweep, which could remove the very directory that must be refused.
        if (is_string($given) && (file_exists($given) || is_link($given))) {
            return $this->refuse('The directory given with --temporary-directory exists already; give one that does not.');
        }

        if (! $this->removeStale()) {
            return self::FAILURE;
        }

        $status = self::FAILURE;

        try {
            $this->makeDirectory(is_string($given) ? $given : sys_get_temp_dir().'/'.self::TEMPORARY_PREFIX.bin2hex(random_bytes(8)));
            $status = $this->load($context, $intake, $preview, $pin, $owner, $file, $rows, $waitSeconds);
        } catch (AuthorizationException) {
            $this->error('The account given with --owner is not an owner of the demo workspace; the seed wrote nothing from there on.');
            $status = self::INVALID;
        } catch (ValidationException $e) {
            $this->error('The import refused the column mapping: '.implode(' ', array_merge(...array_values($e->errors()))));
        } catch (HttpExceptionInterface $e) {
            $this->error('The import refused the sample: '.($e->getMessage() !== '' ? $e->getMessage() : 'HTTP status '.$e->getStatusCode()).'.');
        } catch (Throwable $e) {
            // The class only: a message can carry a statement and its values.
            $this->error('The seed stopped with '.$e::class.'.');
        } finally {
            // Both always run: a file that could not be removed is tried again with its directory.
            $filesRemoved = $this->removeTemporaries();
            $directoryRemoved = $this->removeOwnDirectory();

            if (! $filesRemoved || ! $directoryRemoved) {
                $status = self::FAILURE;
            }
        }

        return $status;
    }

    private function load(WorkspaceContext $context, ImportIntake $intake, Preview $preview, BitextPin $pin, User $owner, string $file, int $rows, int $waitSeconds): int
    {
        $from = $file === '-' ? $this->standardInput() : self::openRegularFile($file);

        if ($from === null) {
            return $this->refuse('The file given with --file is not a regular file that can be read.');
        }

        // Only this copy is read from here on, so the input cannot change between the check and the read.
        $path = $this->temporary('input');

        try {
            $copied = self::copy($from, $path, $pin->bytes + 1);
        } finally {
            if ($file !== '-') {
                fclose($from);
            }
        }

        if ($copied !== $pin->bytes || ! hash_equals($pin->sha256, (string) hash_file('sha256', $path))) {
            return $this->refuse(sprintf('The input is not the pinned file of %d bytes; nothing of it was used.', $pin->bytes));
        }

        try {
            $all = BitextSample::read($path);
        } catch (RuntimeException $e) {
            return $this->refuse($e->getMessage());
        }

        if ($rows > count($all)) {
            return $this->refuse(sprintf('--rows is more than the %d rows of the file.', count($all)));
        }

        $sample = $this->temporary('sample');
        BitextSample::write(BitextSample::sample($all, $rows), $sample);
        unset($all);

        return $this->seed($context, $intake, $preview, $owner, $sample, $rows, $waitSeconds);
    }

    private function seed(WorkspaceContext $context, ImportIntake $intake, Preview $preview, User $owner, string $file, int $rows, int $waitSeconds): int
    {
        $workspaceId = $this->demoWorkspace($context, $owner);

        return $context->run($workspaceId, function () use ($intake, $preview, $owner, $file, $rows, $waitSeconds, $workspaceId): int {
            $lock = self::lock($owner);
            $authorize = self::authorize($owner);
            $source = $this->demoSource($lock, $authorize, $owner);
            $refused = null;

            try {
                [$import, $created] = $intake->receive($source->id, $file, true, $lock, $authorize, $owner->id);
            } catch (UploadUnavailable $e) {
                $refused = $e->reason;
            }

            // The upload disk has its copy now; the file's text is not left here while the import runs.
            if (! $this->removeTemporaries()) {
                return self::FAILURE;
            }

            if ($refused !== null) {
                $this->error("The import refused the sample ({$refused}).");

                return self::FAILURE;
            }

            // An earlier run that stopped between the upload and its start is started now.
            $started = false;

            if ($import->status === ImportStatus::Uploaded) {
                $described = null;

                try {
                    $described = $preview->of($import);
                } catch (UploadUnavailable $e) {
                    // Another run may have started it since, and its job removed the upload: then it is followed.
                    $now = $e->reason === UploadUnavailable::NO_UPLOAD ? Import::query()->find($import->id) : null;

                    if ($now === null || $now->status === ImportStatus::Uploaded) {
                        $this->error("The import refused the sample ({$e->reason}).");

                        return self::FAILURE;
                    }

                    $import = $now;
                }

                if ($described !== null) {
                    try {
                        $import = $intake->start($import, ColumnMapping::from(['text' => BitextSample::TEXT, 'labels' => ['category', 'intent']]), $described, $lock, $authorize, $owner->id);
                        $started = true;
                    } catch (ConflictHttpException) {
                        // Another run started it meanwhile: the same import, followed the same way.
                        $import = Import::query()->findOrFail($import->id);
                    }
                }
            }

            $this->line("workspace {$workspaceId}, source {$source->id}, import {$import->id}: {$rows} rows sent, status {$import->status->value}");

            if (! $created && ! $started) {
                $this->line('This file was imported into the demo workspace before; nothing new was queued.');
            }

            return $this->option('wait') === true ? $this->follow($workspaceId, $import->id, $waitSeconds) : self::SUCCESS;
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
     * The source of the demo, by its marker in the demo workspace, or a new one. A person may
     * rename it; the marker stays, so a rename never makes a second source.
     *
     * @param  Closure(): void  $lock
     * @param  Closure(): void  $authorize
     */
    private function demoSource(Closure $lock, Closure $authorize, User $owner): Source
    {
        return DB::transaction(function () use ($lock, $authorize, $owner): Source {
            $lock();
            $authorize();

            $source = Source::query()->where('demo', true)->orderBy('id')->lockForUpdate()->first();

            if ($source !== null) {
                return $source;
            }

            $source = new Source(['name' => self::SOURCE_NAME, 'column_mapping' => ['text' => BitextSample::TEXT, 'labels' => ['category', 'intent']]]);
            $source->demo = true;
            $source->save();
            Audit::record(Audit::SOURCE_CREATED, Audit::SUBJECT_SOURCE, $source->id, $owner->id);

            return $source;
        });
    }

    /**
     * The locks a write takes, in the one order: here the account acts, with no token.
     *
     * @return Closure(): void
     */
    private static function lock(User $owner): Closure
    {
        return function () use ($owner): void {
            $locks = app(WorkspaceLocks::class);
            $locks->workspace();
            $locks->memberships([$owner->id]);
        };
    }

    /**
     * Only an owner of the demo workspace may seed it, read under the membership lock in the
     * transaction of the write: an account demoted since the lookup is refused.
     *
     * @return Closure(): void
     */
    private static function authorize(User $owner): Closure
    {
        return function () use ($owner): void {
            if (! Membership::query()->where('user_id', $owner->id)->where('role', Role::Owner)->exists()) {
                throw new AuthorizationException;
            }
        };
    }

    // Reads the import until it ends, pauses or the time is up.
    private function follow(int $workspaceId, int $importId, int $waitSeconds): int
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
                $this->error("import {$importId} is held: masking waits for a person to skip or resume line {$import->mask_held_line} ({$import->mask_held_reason}), and does not go on by itself. "
                    ."An owner or editor does that with POST /workspaces/{$workspaceId}/imports/{$importId}/skip or /resume, naming the hold the import's report gives, before the hold runs out. ".$this->counts($importId));

                return self::PAUSED;
            }

            if (is_string($import->mask_paused_until) && Carbon::parse($import->mask_paused_until, 'UTC')->isFuture()) {
                $this->error("import {$importId} is paused: masking waits for the bridge, which is not answering or not set up. It goes on by itself once the bridge answers; run this again to follow it. ".$this->counts($importId));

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

    private function temporary(string $kind): string
    {
        if ($this->directory === null) {
            throw new RuntimeException('This run has no temporary directory.');
        }

        $path = $this->directory.'/'.$kind;
        $this->temporaries[] = $path;

        return $path;
    }

    // A directory of this run's own, readable by nobody else, with this run's process id in it.
    private function makeDirectory(string $path): void
    {
        // Made here and never found by a search, so a run only ever touches its own.
        if (! @mkdir($path, 0700)) {
            throw new RuntimeException('A temporary directory cannot be made.');
        }

        $this->directory = $path;

        if (! chmod($path, 0700) || file_put_contents($path.'/'.self::OWNER_FILE, (string) getmypid()) === false) {
            throw new RuntimeException('The temporary directory cannot be set up.');
        }
    }

    /** @return resource */
    private function standardInput()
    {
        $given = $this->input instanceof StreamableInputInterface ? $this->input->getStream() : null;
        $from = is_resource($given) ? $given : fopen('php://stdin', 'rb');

        if ($from === false) {
            throw new RuntimeException('Standard input cannot be read.');
        }

        return $from;
    }

    // The names PHP's fopen hands to a stream wrapper instead of the file system: a scheme and ://, or data: alone.
    private static function namesStreamWrapper(string $file): bool
    {
        return preg_match('~^(?:[A-Za-z0-9+.-]+://|data:)~', $file) === 1;
    }

    /**
     * The file opened once, and only when that handle is a regular file. Opened without blocking,
     * so a FIFO is refused at once instead of waiting for a writer.
     *
     * @return resource|null
     */
    private static function openRegularFile(string $path)
    {
        $from = @fopen($path, 'rbn');

        if ($from === false) {
            return null;
        }

        $stat = fstat($from);

        if ($stat === false || ($stat['mode'] & 0170000) !== 0100000) {
            fclose($from);

            return null;
        }

        return $from;
    }

    /**
     * The input into this run's own temporary file and nowhere else, no more than $limit bytes.
     *
     * @param  resource  $from
     * @return int the bytes copied
     */
    private static function copy($from, string $to, int $limit): int
    {
        $into = fopen($to, 'wb');

        try {
            $copied = $into === false ? false : stream_copy_to_stream($from, $into, $limit);

            if ($copied === false) {
                throw new RuntimeException('The input cannot be read.');
            }
        } finally {
            if (is_resource($into)) {
                fclose($into);
            }
        }

        return $copied;
    }

    // A file that cannot be removed is named by its path only, and the run fails: it holds rows of the file.
    private function removeTemporaries(): bool
    {
        $removed = true;

        foreach ($this->temporaries as $path) {
            if (! self::remove($path)) {
                $this->error("The temporary file {$path} could not be removed; remove it, since it holds rows of the file.");
                $removed = false;
            }
        }

        $this->temporaries = [];

        return $removed;
    }

    // The whole directory of this run, its owner file last; named by its path when it cannot go.
    private function removeOwnDirectory(): bool
    {
        if ($this->directory === null) {
            return true;
        }

        $path = $this->directory;
        $this->directory = null;

        if (self::removeDirectory($path)) {
            return true;
        }

        $this->error("The temporary directory {$path} could not be removed; remove it, since it may hold rows of the file.");

        return false;
    }

    // Whether the sweep would find this path: directly in the system's temporary directory, with the prefix.
    private static function isSweptPath(string $path): bool
    {
        $parent = sys_get_temp_dir().'/';

        return str_starts_with($path, $parent.self::TEMPORARY_PREFIX) && ! str_contains(substr($path, strlen($parent)), '/');
    }

    /**
     * Directories of this command that a stopped run left: old, and with no owner file or an
     * owner that is no longer running. Nothing else of the system's temporary directory is touched.
     */
    private function removeStale(): bool
    {
        $removed = true;

        foreach (glob(sys_get_temp_dir().'/'.self::TEMPORARY_PREFIX.'*', GLOB_NOSORT | GLOB_ONLYDIR) ?: [] as $path) {
            clearstatcache(true, $path);
            $changed = is_link($path) || ! is_dir($path) ? false : filemtime($path);

            // Another account's directory is not this command's to judge or remove.
            if ($changed === false || $changed >= time() - self::STALE_SECONDS || fileowner($path) !== posix_geteuid() || self::ownerRunning($path)) {
                continue;
            }

            if (! self::removeDirectory($path)) {
                $this->error("The temporary directory {$path} that an earlier run left could not be removed; remove it, since it may hold rows of the file.");
                $removed = false;
            }
        }

        return $removed;
    }

    // An owner file that cannot be read is taken as a live owner's: such a directory is left alone.
    private static function ownerRunning(string $directory): bool
    {
        $file = $directory.'/'.self::OWNER_FILE;
        clearstatcache(true, $file);

        if (! file_exists($file) && ! is_link($file)) {
            return false;
        }

        $pid = @file_get_contents($file);

        if ($pid === false) {
            return true;
        }

        if (preg_match('/\A[1-9][0-9]{0,9}\z/', trim($pid)) !== 1) {
            return false;
        }

        // A process of another user answers with a permission error, and is running all the same.
        return posix_kill((int) trim($pid), 0) || posix_get_last_error() === 1;
    }

    // The files of a directory, its owner file last, then the directory.
    private static function removeDirectory(string $path): bool
    {
        clearstatcache(true, $path);

        // Another sweep may have removed it meanwhile.
        if (! is_dir($path) || is_link($path)) {
            return ! file_exists($path) && ! is_link($path);
        }

        $names = @scandir($path);

        if ($names === false) {
            clearstatcache(true, $path);

            return ! file_exists($path);
        }

        $removed = true;

        foreach (array_diff($names, ['.', '..', self::OWNER_FILE]) as $name) {
            $removed = self::remove($path.'/'.$name) && $removed;
        }

        if (! $removed || ! self::remove($path.'/'.self::OWNER_FILE)) {
            return false;
        }

        @rmdir($path);
        clearstatcache(true, $path);

        return ! file_exists($path);
    }

    private static function remove(string $path): bool
    {
        clearstatcache(true, $path);

        if (! file_exists($path) && ! is_link($path)) {
            return true;
        }

        @unlink($path);
        clearstatcache(true, $path);

        return ! file_exists($path) && ! is_link($path);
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

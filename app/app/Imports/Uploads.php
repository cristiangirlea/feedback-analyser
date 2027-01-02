<?php

namespace App\Imports;

use App\Models\Import;
use Generator;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * The uploaded files on the private disk. A file is named by a random id under the folder of
 * its workspace; nothing a client sent is ever part of a path. The disk is a local one that
 * nothing serves.
 */
final class Uploads
{
    public const string FORMAT_CSV = 'csv';

    public const string FORMAT_JSON = 'json';

    public const string FORMAT_JSON_LINES = 'ndjson';

    private const int SNIFF_BYTES = 8192;

    // How compressed files, archives and documents begin; none of them is ever opened.
    private const array BINARY_STARTS = ["PK\x03\x04", "PK\x05\x06", "\x1F\x8B", 'BZh', "\xFD7zXZ", "\x28\xB5\x2F\xFD", "7z\xBC\xAF", '%PDF', "\xD0\xCF\x11\xE0", 'Rar!'];

    public function disk(): Filesystem
    {
        return Storage::disk(Config::string('imports.disk'));
    }

    /**
     * What a file is, from its own first bytes: the name and the content type a client sent say
     * nothing. Null for anything that is not plain text.
     */
    public static function sniff(string $path): ?string
    {
        $head = (string) file_get_contents($path, false, null, 0, self::SNIFF_BYTES);

        if (str_starts_with($head, "\xEF\xBB\xBF")) {
            $head = substr($head, 3);
        }

        if ($head === '' || str_contains($head, "\0") || array_any(self::BINARY_STARTS, fn (string $start): bool => str_starts_with($head, $start))) {
            return null;
        }

        return match (ltrim($head)[0] ?? '') {
            '' => null,
            '[' => self::FORMAT_JSON,
            '{' => self::FORMAT_JSON_LINES,
            default => self::FORMAT_CSV,
        };
    }

    /**
     * Copies a file from PHP's upload folder to the private disk as a stream, and gives the random name it got.
     */
    public function keep(int $workspaceId, string $temporaryPath): string
    {
        $name = bin2hex(random_bytes(20));
        $stream = fopen($temporaryPath, 'rb');

        if ($stream === false) {
            throw new RuntimeException('The uploaded file could not be opened.');
        }

        try {
            $this->disk()->writeStream($this->location($workspaceId, $name), $stream, ['visibility' => 'private']);
        } finally {
            fclose($stream);
        }

        return $name;
    }

    public function has(Import $import): bool
    {
        return $import->stored_name !== null && $this->disk()->exists($this->location($import->workspace_id, $import->stored_name));
    }

    /**
     * The file of an import, or null when it is gone, is no longer the file that was uploaded,
     * or is larger than a file may be.
     *
     * @return resource|null
     */
    public function open(Import $import)
    {
        if (! $this->has($import)) {
            return null;
        }

        $path = $this->path($import);

        // The size is asked again here: the limit of the upload request does not guard the disk.
        if ((int) filesize($path) > Config::integer('imports.max_file_bytes')) {
            return null;
        }

        // The fingerprint is checked before a byte is used.
        if (! hash_equals($import->file_hash, FileFingerprint::of($import->workspace_id, $import->source_id, $import->has_header, $path))) {
            return null;
        }

        $stream = fopen($path, 'rb');

        return $stream === false ? null : $stream;
    }

    // Where the file of an import is on the local disk.
    public function path(Import $import): string
    {
        return $this->disk()->path($this->location($import->workspace_id, (string) $import->stored_name));
    }

    public function removeWorkspace(int $workspaceId): void
    {
        try {
            if (! $this->disk()->deleteDirectory((string) $workspaceId)) {
                throw new RuntimeException;
            }
        } catch (Throwable $e) {
            Log::error('workspace.uploads_failed', ['workspace_id' => $workspaceId, 'exception' => $e::class]);
        }
    }

    public function sweepWorkspace(int $workspaceId): int
    {
        $disk = $this->disk();
        $directory = (string) $workspaceId;
        $deleted = 0;
        foreach ($disk->files($directory) as $file) {
            if (preg_match('/^[0-9a-f]{40}$/D', basename($file)) !== 1) {
                continue;
            }
            if (! $disk->delete($file)) {
                throw new RuntimeException;
            }
            $deleted++;
        }

        // Only rmdir refuses a file that arrived after the directory was listed.
        $path = $disk->path($directory);
        if (is_dir($path) && scandir($path) === ['.', '..'] && ! @rmdir($path) && is_dir($path)) {
            throw new RuntimeException;
        }

        return $deleted;
    }

    public function delete(int $workspaceId, string $storedName): void
    {
        $this->disk()->delete($this->location($workspaceId, $storedName));
    }

    /** @return Generator<int, int> */
    public function workspaces(): Generator
    {
        foreach ($this->disk()->directories() as $directory) {
            if (preg_match('/^[1-9][0-9]{0,17}$/D', $directory) === 1) {
                yield (int) $directory;
            }
        }
    }

    /**
     * Every upload on the disk as [workspace id, stored name, seconds since it was written], one
     * at a time. A file can be deleted by a worker or a request at any moment, so one that is
     * gone by the time it is read is passed over, and the walk goes on.
     *
     * @return Generator<int, array{int, string, int}>
     */
    public function all(): Generator
    {
        foreach ($this->workspaces() as $directory) {
            foreach ($this->disk()->files((string) $directory) as $file) {
                $name = basename($file);

                if (preg_match('/^[0-9a-f]{40}$/D', $name) !== 1) {
                    continue;
                }

                try {
                    $written = $this->disk()->lastModified($file);
                } catch (Throwable) {
                    continue;
                }

                yield [$directory, $name, max(0, time() - $written)];
            }
        }
    }

    private function location(int $workspaceId, string $storedName): string
    {
        if (preg_match('/^[0-9a-f]{40}$/D', $storedName) !== 1) {
            throw new RuntimeException('Not the name of an upload.');
        }

        return $workspaceId.'/'.$storedName;
    }
}

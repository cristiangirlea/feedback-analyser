<?php

namespace App\Imports;

/**
 * What an import keeps of its file to know it again: a keyed hash that covers the workspace,
 * the source, and whether the first row was said to hold column names, since the same bytes
 * are then read as another file. The same file in two sources, or two workspaces, gives
 * fingerprints that share nothing, and a guessed file cannot be confirmed without the key.
 */
final class FileFingerprint
{
    public static function of(int $workspaceId, int $sourceId, bool $hasHeader, string $path): string
    {
        $firstRow = $hasHeader ? 'names' : 'row';

        return hash_hmac('sha256', "file:{$sourceId}:{$firstRow}:".hash_file('sha256', $path), DedupKeys::workspaceKey($workspaceId));
    }
}

<?php

namespace App\Support;

use App\Models\AuditEntry;
use RuntimeException;

/** The one place that writes the audit log. Every value is an id or one of the codes below. */
final class Audit
{
    public const string SOURCE_CREATED = 'source.created';

    public const string SOURCE_UPDATED = 'source.updated';

    public const string SOURCE_DELETED = 'source.deleted';

    public const string IMPORT_CREATED = 'import.created';

    // An upload nobody had started, put aside for the same file sent with another word about its first row.
    public const string IMPORT_REPLACED = 'import.replaced';

    public const string IMPORT_STARTED = 'import.started';

    public const string IMPORT_PARSED = 'import.parsed';

    public const string IMPORT_FINISHED = 'import.finished';

    public const string IMPORT_FAILED = 'import.failed';

    // A person quarantined the row that held its import's masking.
    public const string IMPORT_ROW_SKIPPED = 'import.row_skipped';

    // A person let the masking of a held import try its row again.
    public const string IMPORT_RESUMED = 'import.resumed';

    public const string TOOL_REFUSED = 'tool.refused';

    public const string SUBJECT_AGENT_RUN = 'agent_run';

    public const string SUBJECT_SOURCE = 'source';

    public const string SUBJECT_IMPORT = 'import';

    public const string SUBJECT_IMPORT_ROW = 'import_row';

    // A job has no person; the row then says only what happened to what.
    public static function record(string $action, string $subjectType, int $subjectId, ?int $userId = null): void
    {
        $entry = AuditEntry::query()->create([
            'user_id' => $userId,
            'action' => $action,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
        ]);
        if (! $entry->exists) {
            throw new RuntimeException('The audit entry was refused.');
        }
    }
}

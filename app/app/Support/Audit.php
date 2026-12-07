<?php

namespace App\Support;

use App\Models\AuditEntry;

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

    public const string SUBJECT_SOURCE = 'source';

    public const string SUBJECT_IMPORT = 'import';

    // A job has no person; the row then says only what happened to what.
    public static function record(string $action, string $subjectType, int $subjectId, ?int $userId = null): void
    {
        AuditEntry::query()->create([
            'user_id' => $userId,
            'action' => $action,
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
        ]);
    }
}

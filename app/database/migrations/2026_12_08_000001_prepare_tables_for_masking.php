<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const array REASONS = ['malformed_row', 'invalid_encoding', 'missing_text', 'text_too_long', 'invalid_date', 'invalid_rating', 'line_too_long', 'duplicate_column'];

    private const array MASK_REASONS = ['mask_failed', 'mask_timed_out', 'mask_refused', 'mask_invalid_answer'];

    public function up(): void
    {
        $this->setReasons([...self::REASONS, ...self::MASK_REASONS]);

        // A label and a rule are codes the bridge names (EMAIL, rule:email); text has no shape that fits them.
        DB::statement("alter table mask_spans add constraint mask_spans_label_check check (label ~ '^[A-Z][A-Z0-9_]{0,31}$')");
        DB::statement("alter table mask_spans add constraint mask_spans_rule_check check (rule ~ '^[a-z][a-z0-9_]{0,63}$')");
    }

    public function down(): void
    {
        DB::statement('alter table mask_spans drop constraint mask_spans_rule_check');
        DB::statement('alter table mask_spans drop constraint mask_spans_label_check');

        // A row quarantined by masking keeps its place in the report under the general reason.
        // The policy is forced on the owning role too, so it is lifted for this one statement.
        $newer = implode(', ', array_map(fn (string $reason): string => "'{$reason}'", self::MASK_REASONS));
        DB::statement('alter table import_rows no force row level security');
        DB::statement("update import_rows set reason = 'malformed_row' where reason in ({$newer})");
        DB::statement('alter table import_rows force row level security');

        $this->setReasons(self::REASONS);
    }

    /**
     * @param  list<string>  $reasons
     */
    private function setReasons(array $reasons): void
    {
        $list = implode(', ', array_map(fn (string $reason): string => "'{$reason}'", $reasons));

        DB::statement('alter table import_rows drop constraint import_rows_reason_check');
        DB::statement("alter table import_rows add constraint import_rows_reason_check check (reason in ({$list}))");
    }
};

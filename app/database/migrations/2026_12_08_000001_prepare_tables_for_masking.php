<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const array REASONS = ['malformed_row', 'invalid_encoding', 'missing_text', 'text_too_long', 'invalid_date', 'invalid_rating', 'line_too_long', 'duplicate_column'];

    private const array MASK_REASONS = ['mask_failed', 'mask_timed_out', 'mask_refused', 'mask_invalid_answer', 'mask_grapheme_too_long'];

    public function up(): void
    {
        $this->setReasons([...self::REASONS, ...self::MASK_REASONS]);

        // A label and a rule are codes the bridge names (EMAIL, rule:email); text has no shape that fits them.
        DB::statement("alter table mask_spans add constraint mask_spans_label_check check (label ~ '^[A-Z][A-Z0-9_]{0,31}$')");
        DB::statement("alter table mask_spans add constraint mask_spans_rule_check check (rule ~ '^[a-z][a-z0-9_]{0,63}$')");

        // How often a row's masking job ended without an answer, and when the last did.
        DB::statement('alter table import_rows add column mask_faults smallint not null default 0, add column mask_fault_at timestamp(6)');
        DB::statement('alter table import_rows add constraint import_rows_mask_faults_check check (mask_faults >= 0)');

        // A row past the retries waits for the probe: the reason it would be quarantined for, and whether a probe failed meanwhile.
        DB::statement('alter table import_rows add column mask_diagnosis varchar(32), add column mask_probe_failed boolean not null default false');
        DB::statement("alter table import_rows add constraint import_rows_mask_diagnosis_check check (mask_diagnosis in ('mask_failed', 'mask_timed_out'))");

        // The one masking run that may work on an import until its lease ends, and a pause no run goes past.
        DB::statement('alter table imports add column mask_lease uuid, add column mask_lease_until timestamp(0), add column mask_paused_until timestamp(0)');

        // The probe's key until it has an outcome, so a slow answer is read by the next run.
        DB::statement('alter table imports add column mask_probe_key uuid');

        // The SHA-256 of every model file behind a span, by file.
        DB::statement('alter table models alter column file_hash type varchar(1024)');
    }

    public function down(): void
    {
        // A longer list of hashes is kept as the hash of that list, which still tells models apart.
        DB::statement("update models set file_hash = encode(sha256(convert_to(file_hash, 'UTF8')), 'hex') where length(file_hash) > 128");
        DB::statement('alter table models alter column file_hash type varchar(128)');
        DB::statement('alter table imports drop column mask_probe_key');
        DB::statement('alter table imports drop column mask_paused_until, drop column mask_lease_until, drop column mask_lease');
        DB::statement('alter table import_rows drop constraint import_rows_mask_diagnosis_check');
        DB::statement('alter table import_rows drop column mask_probe_failed, drop column mask_diagnosis');
        DB::statement('alter table import_rows drop constraint import_rows_mask_faults_check');
        DB::statement('alter table import_rows drop column mask_fault_at, drop column mask_faults');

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

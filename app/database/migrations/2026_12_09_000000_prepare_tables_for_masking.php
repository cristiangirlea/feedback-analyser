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

        // Two pairs of offsets, in code points with the end excluded: of the original text, which only masking reads, and of the masked text.
        DB::statement('alter table mask_spans drop constraint mask_spans_offsets_check');
        DB::statement('alter table mask_spans rename column start_offset to original_start');
        DB::statement('alter table mask_spans rename column end_offset to original_end');
        DB::statement('alter table mask_spans add column masked_start integer, add column masked_end integer');
        // Spans stored before this were placed in the masked text, as the comment API read them; the policy is forced on the owning role too.
        DB::statement('alter table mask_spans no force row level security');
        DB::statement('update mask_spans set masked_start = original_start, masked_end = original_end');
        DB::statement('alter table mask_spans force row level security');
        DB::statement('alter table mask_spans alter column masked_start set not null, alter column masked_end set not null');
        DB::statement('alter table mask_spans add constraint mask_spans_original_check check (original_start >= 0 and original_start <= original_end)');
        DB::statement('alter table mask_spans add constraint mask_spans_masked_check check (masked_start >= 0 and masked_start <= masked_end)');

        // How often a row's masking job ended without an answer, and when the last did.
        DB::statement('alter table import_rows add column mask_faults smallint not null default 0, add column mask_fault_at timestamp(6)');
        DB::statement('alter table import_rows add constraint import_rows_mask_faults_check check (mask_faults >= 0)');

        // How many jobs of the row were sent to the bridge: saved before each one, whose key is the next number.
        DB::statement('alter table import_rows add column mask_attempts bigint not null default 0');
        DB::statement('alter table import_rows add constraint import_rows_mask_attempts_check check (mask_attempts >= mask_faults)');

        // The row's batches by place and fingerprint: a job in flight by its id, or a batch done as its
        // count of texts and model, and each span as text, offsets, label, source and score. Text has no shape that fits them.
        DB::statement("alter table import_rows add column mask_jobs varchar(300)[] not null default '{}'");
        $batch = '[0-9]{1,6}:[0-9a-f]{16}';
        $job = "{$batch}:([a-z0-9][a-z0-9-]{0,15}-)?[a-f0-9]{32}";
        $done = "{$batch}:done:[0-9]{1,2}(:[A-Za-z0-9._:/+-]{1,255})?";
        $span = "{$batch}:[0-9]{1,2}:[0-9]{1,5}:[0-9]{1,5}:[A-Z][A-Z0-9_]{0,31}:(rule:[a-z][a-z0-9_]{0,63}|model:[A-Z][A-Z0-9_]{0,31}):[0-9](\.[0-9]{1,17})?(e-[0-9]{1,3})?";
        $entry = "({$job}|{$done}|{$span})";
        DB::statement("alter table import_rows add constraint import_rows_mask_jobs_check check (array_to_string(mask_jobs, ',', '*') ~ '^({$entry}(,{$entry})*)?$')");

        // Where the count toward the retries starts: a maintainer's resume begins it again.
        DB::statement('alter table import_rows add column mask_retry_from smallint not null default 0');
        DB::statement('alter table import_rows add constraint import_rows_mask_retry_from_check check (mask_retry_from between 0 and mask_faults)');

        // A row a maintainer skipped while it held its import: it is quarantined with its reason.
        DB::statement('alter table import_rows add column mask_skipped boolean not null default false');
        DB::statement("alter table import_rows add constraint import_rows_mask_skipped_check check (not mask_skipped or status = 'quarantined')");

        // The one masking run that may work on an import until its lease ends, and a pause no run goes past.
        DB::statement('alter table imports add column mask_lease uuid, add column mask_lease_until timestamp(0), add column mask_paused_until timestamp(0)');

        // A hold: its own id, the line of the row that keeps ending without an answer, why, and since when; all or none.
        DB::statement('alter table imports add column mask_hold_id uuid, add column mask_held_line integer, add column mask_held_reason varchar(32), add column mask_held_at timestamp(0)');
        // Each field is tested for null on its own: a comparison with a null passes a check.
        DB::statement("alter table imports add constraint imports_mask_held_check check ((mask_hold_id is null and mask_held_line is null and mask_held_reason is null and mask_held_at is null) or (mask_hold_id is not null and mask_held_line is not null and mask_held_reason is not null and mask_held_at is not null and mask_held_line > 0 and mask_held_reason in ('mask_failed', 'mask_timed_out')))");

        // The SHA-256 of every model file behind a span, by file.
        DB::statement('alter table models alter column file_hash type varchar(1024)');
    }

    public function down(): void
    {
        // A longer list of hashes is kept as the hash of that list, which still tells models apart.
        DB::statement("update models set file_hash = encode(sha256(convert_to(file_hash, 'UTF8')), 'hex') where length(file_hash) > 128");
        DB::statement('alter table models alter column file_hash type varchar(128)');
        DB::statement('alter table imports drop constraint imports_mask_held_check');
        DB::statement('alter table imports drop column mask_held_at, drop column mask_held_reason, drop column mask_held_line, drop column mask_hold_id');
        DB::statement('alter table imports drop column mask_paused_until, drop column mask_lease_until, drop column mask_lease');
        DB::statement('alter table import_rows drop constraint import_rows_mask_skipped_check');
        DB::statement('alter table import_rows drop column mask_skipped');
        DB::statement('alter table import_rows drop constraint import_rows_mask_jobs_check');
        DB::statement('alter table import_rows drop column mask_jobs');
        DB::statement('alter table import_rows drop constraint import_rows_mask_attempts_check');
        DB::statement('alter table import_rows drop column mask_attempts');
        DB::statement('alter table import_rows drop constraint import_rows_mask_retry_from_check');
        DB::statement('alter table import_rows drop column mask_retry_from');
        DB::statement('alter table import_rows drop constraint import_rows_mask_faults_check');
        DB::statement('alter table import_rows drop column mask_fault_at, drop column mask_faults');

        DB::statement('alter table mask_spans drop constraint mask_spans_masked_check');
        DB::statement('alter table mask_spans drop constraint mask_spans_original_check');
        // The one pair kept is the one the comment API read before: positions in the masked text.
        DB::statement('alter table mask_spans no force row level security');
        DB::statement('update mask_spans set original_start = masked_start, original_end = masked_end');
        DB::statement('alter table mask_spans force row level security');
        DB::statement('alter table mask_spans drop column masked_end, drop column masked_start');
        DB::statement('alter table mask_spans rename column original_end to end_offset');
        DB::statement('alter table mask_spans rename column original_start to start_offset');
        DB::statement('alter table mask_spans add constraint mask_spans_offsets_check check (start_offset <= end_offset)');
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

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // Validating the check in a transaction of its own leaves the table open to reads and writes meanwhile.
    public $withinTransaction = false;

    private const string BATCH = '[0-9]{1,6}:[0-9a-f]{16}';

    private const string JOB_ID = '([a-z0-9][a-z0-9-]{0,15}-)?[a-f0-9]{32}';

    private const string DONE = self::BATCH.':done:[0-9]{1,2}(:[A-Za-z0-9._:/+-]{1,255})?';

    private const string SPAN = self::BATCH.':[0-9]{1,2}:[0-9]{1,5}:[0-9]{1,5}:[A-Z][A-Z0-9_]{0,31}:(rule:[a-z][a-z0-9_]{0,63}|model:[A-Z][A-Z0-9_]{0,31}):[0-9](\.[0-9]{1,17})?(e-[0-9]{1,3})?';

    // The client's limit on the texts of one job.
    private const int MAX_TEXTS = 32;

    private const string FUNCTION = 'import_rows_mask_jobs_valid(character varying[])';

    public function up(): void
    {
        // Each element on its own: a job in flight as its slice of a job that may carry several rows (count, offset, the job's texts), a batch done, a span, or `alone`.
        $max = self::MAX_TEXTS;
        $job = self::BATCH.':'.self::JOB_ID.':[0-9]{1,2}:[0-9]{1,2}:[0-9]{1,2}';
        [$count, $offset, $total] = ["split_part(e, ':', 4)::int", "split_part(e, ':', 5)::int", "split_part(e, ':', 6)::int"];

        DB::transaction(function () use ($max, $job, $count, $offset, $total): void {
            DB::statement(implode("\n", [
                'create or replace function '.str_replace('(', '(entries ', self::FUNCTION).' returns boolean language sql immutable parallel safe as $fn$',
                'select coalesce(bool_and(case',
                '    when e is null then false',
                "    when e ~ '^".self::BATCH.':'.self::JOB_ID."$' then true",
                "    when e ~ '^{$job}$' then {$count} >= 1 and {$total} <= {$max} and {$offset} + {$count} <= {$total}",
                "    when e ~ '^".self::DONE."$' then {$count} >= 1",
                "    when e ~ '^".self::SPAN."$' then true",
                "    else e = 'alone' end), true) from unnest(entries) as e",
                '$fn$',
            ]));
            // Swapped in one statement and not yet checked against the rows: the exclusive lock is held only for the swap.
            DB::statement('alter table import_rows drop constraint import_rows_mask_jobs_check, add constraint import_rows_mask_jobs_check check ('.str_replace('character varying[]', 'mask_jobs', self::FUNCTION).') not valid');
        });
        // Committed apart: the rows are checked under a lock that lets reads and writes of the table go on.
        DB::statement('alter table import_rows validate constraint import_rows_mask_jobs_check');
    }

    public function down(): void
    {
        DB::transaction(function (): void {
            DB::statement('alter table import_rows drop constraint import_rows_mask_jobs_check');
            // A row in flight under the newer shape is sent again; the policy is forced on the owning role too, so it is lifted for this one statement.
            DB::statement('alter table import_rows no force row level security');
            DB::statement("update import_rows set mask_jobs = '{}' where not (".self::earlier().')');
            DB::statement('alter table import_rows force row level security');
            DB::statement('alter table import_rows add constraint import_rows_mask_jobs_check check ('.self::earlier().')');
            DB::statement('drop function '.self::FUNCTION);
        });
    }

    // The column's check before this migration: a job in flight, a batch done, or one span, as offsets and codes.
    private static function earlier(): string
    {
        $entry = '('.implode('|', [self::BATCH.':'.self::JOB_ID, self::DONE, self::SPAN]).')';

        return "array_to_string(mask_jobs, ',', '*') ~ '^({$entry}(,{$entry})*)?$'";
    }
};

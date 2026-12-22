<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private const string BATCH = '[0-9]{1,6}:[0-9a-f]{16}';

    private const string JOB_ID = '([a-z0-9][a-z0-9-]{0,15}-)?[a-f0-9]{32}';

    public function up(): void
    {
        // A job may carry several rows' texts: each row keeps its segment's count, its place among the job's texts, and their number.
        $this->setEntries([self::BATCH.':'.self::JOB_ID, self::BATCH.':'.self::JOB_ID.':[0-9]{1,2}:[0-9]{1,2}:[0-9]{1,2}']);
    }

    public function down(): void
    {
        // A row in flight under the newer shape is sent again; the policy is forced on the owning role too, so it is lifted for this one statement.
        DB::statement('alter table import_rows no force row level security');
        DB::statement("update import_rows set mask_jobs = '{}' where not (".self::check([self::BATCH.':'.self::JOB_ID]).')');
        DB::statement('alter table import_rows force row level security');
        $this->setEntries([self::BATCH.':'.self::JOB_ID]);
    }

    /**
     * @param  list<string>  $jobs  the shapes of a job in flight
     */
    private function setEntries(array $jobs): void
    {
        DB::statement('alter table import_rows drop constraint import_rows_mask_jobs_check');
        DB::statement('alter table import_rows add constraint import_rows_mask_jobs_check check ('.self::check($jobs).')');
    }

    /**
     * The column's check: a job in flight, a batch done, or one span, as offsets and codes.
     *
     * @param  list<string>  $jobs
     */
    private static function check(array $jobs): string
    {
        $done = self::BATCH.':done:[0-9]{1,2}(:[A-Za-z0-9._:/+-]{1,255})?';
        $span = self::BATCH.':[0-9]{1,2}:[0-9]{1,5}:[0-9]{1,5}:[A-Z][A-Z0-9_]{0,31}:(rule:[a-z][a-z0-9_]{0,63}|model:[A-Z][A-Z0-9_]{0,31}):[0-9](\.[0-9]{1,17})?(e-[0-9]{1,3})?';
        $entry = '('.implode('|', [...$jobs, $done, $span]).')';

        return "array_to_string(mask_jobs, ',', '*') ~ '^({$entry}(,{$entry})*)?$'";
    }
};

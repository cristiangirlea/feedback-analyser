<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const array REASONS = ['malformed_row', 'invalid_encoding', 'missing_text', 'text_too_long', 'invalid_date', 'invalid_rating'];

    private const array NEW_REASONS = ['line_too_long', 'duplicate_column'];

    public function up(): void
    {
        Schema::table('imports', function (Blueprint $table): void {
            // The random name of the upload on the private disk; null once the upload is deleted.
            $table->string('stored_name', 64)->nullable();
            $table->string('format', 8)->nullable();
            $table->unsignedBigInteger('size_bytes')->nullable();
            // Whether the first row of a CSV file names its columns; otherwise they are named by position.
            $table->boolean('has_header')->default(true);
            // The mapping the import started with, so a later change of the source's does not move it.
            $table->jsonb('column_mapping')->nullable();
            // Where in the file the next run goes on: a byte offset, and the lines or records read so far.
            $table->unsignedBigInteger('resume_offset')->default(0);
            $table->unsignedInteger('resume_line')->default(0);
            // UTC; when the import was started. The imports of a source are read in this order.
            $table->timestamp('queued_at')->nullable();
            // UTC; when the import ended, well or badly.
            $table->timestamp('finished_at')->nullable();
        });

        DB::statement("alter table imports add constraint imports_stored_name_check check (stored_name ~ '^[0-9a-f]{40}$')");
        // The same file to the same source is one import, unless the earlier one failed.
        DB::statement("create unique index imports_one_per_file on imports (workspace_id, source_id, file_hash) where status <> 'failed'");

        // An import looks up the keys of a batch among the rows already written.
        Schema::table('import_rows', function (Blueprint $table): void {
            $table->index(['workspace_id', 'dedup_key']);
        });

        $this->setReasons([...self::REASONS, ...self::NEW_REASONS]);
    }

    public function down(): void
    {
        // A row with one of the newer reasons keeps its place in the report under the general one.
        // The policy is forced on the owning role too, so it is lifted for this one statement.
        $newer = implode(', ', array_map(fn (string $reason): string => "'{$reason}'", self::NEW_REASONS));
        DB::statement('alter table import_rows no force row level security');
        DB::statement("update import_rows set reason = 'malformed_row' where reason in ({$newer})");
        DB::statement('alter table import_rows force row level security');

        $this->setReasons(self::REASONS);

        Schema::table('import_rows', function (Blueprint $table): void {
            $table->dropIndex(['workspace_id', 'dedup_key']);
        });

        DB::statement('drop index imports_one_per_file');
        DB::statement('alter table imports drop constraint imports_stored_name_check');

        Schema::table('imports', function (Blueprint $table): void {
            $table->dropColumn(['stored_name', 'format', 'size_bytes', 'has_header', 'column_mapping', 'resume_offset', 'resume_line', 'queued_at', 'finished_at']);
        });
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

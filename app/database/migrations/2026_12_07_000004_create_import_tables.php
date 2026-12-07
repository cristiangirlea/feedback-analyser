<?php

use App\Support\RowSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sources', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->jsonb('column_mapping')->default('{}');
            $table->timestamps();

            // Also what a row of another table points at, so it can only name a source of its own workspace.
            $table->unique(['workspace_id', 'id']);
        });

        Schema::create('imports', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('source_id');
            $table->char('file_hash', 64);
            $table->unsignedInteger('rows_read')->default(0);
            $table->unsignedInteger('rows_new')->default(0);
            $table->unsignedInteger('rows_duplicate')->default(0);
            $table->unsignedInteger('rows_rejected')->default(0);
            $table->string('status', 16);
            $table->jsonb('report')->nullable();
            $table->timestamps();

            $table->unique(['workspace_id', 'id']);
            $table->index(['workspace_id', 'source_id']);
            $table->foreign(['workspace_id', 'source_id'])->references(['workspace_id', 'id'])->on('sources')->cascadeOnDelete();
        });

        // One row per line of an upload. No column here can hold the line's content.
        Schema::create('import_rows', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('import_id');
            $table->unsignedInteger('line_number');
            // A keyed hash of the row; a line that could not be read has none.
            $table->string('dedup_key', 64)->nullable();
            $table->string('status', 16)->default('pending');
            // A code from the list below, never words about the line.
            $table->string('reason', 32)->nullable();

            $table->unique(['workspace_id', 'import_id', 'line_number']);
            $table->foreign(['workspace_id', 'import_id'])->references(['workspace_id', 'id'])->on('imports')->cascadeOnDelete();
        });

        DB::statement("alter table import_rows add constraint import_rows_status_check check (status in ('pending', 'stored', 'duplicate', 'quarantined'))");

        DB::statement("alter table import_rows add constraint import_rows_reason_check check (reason in ('malformed_row', 'invalid_encoding', 'missing_text', 'text_too_long', 'invalid_date', 'invalid_rating'))");
        DB::statement("alter table import_rows add constraint import_rows_dedup_key_check check (dedup_key ~ '^[0-9a-f]{64}$')");

        foreach (['sources', 'imports', 'import_rows'] as $table) {
            RowSecurity::enable($table);
            RowSecurity::grant($table);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('import_rows');
        Schema::dropIfExists('imports');
        Schema::dropIfExists('sources');
    }
};

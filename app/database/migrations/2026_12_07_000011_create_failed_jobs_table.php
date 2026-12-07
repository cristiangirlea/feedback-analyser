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
        // What is kept of a job that failed for good. No payload, no message, no trace: nothing here can hold text.
        Schema::create('failed_jobs', function (Blueprint $table): void {
            $table->id();
            $table->string('job_class');
            // Which workspace the job was for. Not a foreign key, and not `workspace_id`: the row sits above a workspace and outlives one.
            $table->unsignedBigInteger('job_workspace_id')->nullable();
            $table->unsignedInteger('attempts');
            $table->string('exception_class');
            // UTC.
            $table->timestamp('failed_at');

            $table->index('failed_at');
        });

        // Class names only.
        DB::statement("alter table failed_jobs add constraint failed_jobs_job_class_check check (job_class ~ '^[A-Za-z0-9_\\\\]+$')");
        DB::statement("alter table failed_jobs add constraint failed_jobs_exception_class_check check (exception_class ~ '^[A-Za-z0-9_\\\\]+$')");

        RowSecurity::grant('failed_jobs', ['select', 'insert', 'delete']);
    }

    public function down(): void
    {
        Schema::dropIfExists('failed_jobs');
    }
};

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
        // Who did what, as ids and actions. No column here can hold text of a comment.
        Schema::create('audit_log', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            // The person, when one acted; a job or the agent has none.
            $table->foreignId('user_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('action', 64);
            // The thing acted on. No foreign key: the row outlives what it is about.
            $table->string('subject_type', 32)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            // UTC.
            $table->timestamp('created_at')->useCurrent();

            $table->index(['workspace_id', 'id']);
        });

        // Short is not enough to keep a sentence out. Both are codes by shape: at most four lower-case
        // segments joined by dots or underscores, each starting with a letter. Not a vocabulary.
        $code = '^[a-z][a-z0-9]*([._][a-z][a-z0-9]*){0,3}$';
        DB::statement("alter table audit_log add constraint audit_log_action_check check (action ~ '{$code}')");
        DB::statement("alter table audit_log add constraint audit_log_subject_type_check check (subject_type ~ '{$code}')");

        RowSecurity::enable('audit_log');

        // Append-only: the application may add and read rows, never change or remove one.
        RowSecurity::grant('audit_log', ['select', 'insert']);
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_log');
    }
};

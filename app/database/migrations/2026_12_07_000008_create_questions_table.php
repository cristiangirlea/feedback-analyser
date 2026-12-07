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
        Schema::create('questions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            // Masked like any stored text.
            $table->text('masked_question');
            $table->jsonb('filters')->default('{}');
            $table->string('retrieval_mode', 32);
            $table->string('ranking_version', 64)->nullable();
            $table->jsonb('scores')->default('{}');
            $table->jsonb('retrieved_ids')->default('[]');
            $table->text('answer')->nullable();
            $table->jsonb('citations')->default('[]');
            $table->jsonb('check_results')->default('{}');
            // The model that wrote the answer; none for a refusal.
            $table->foreignId('model_id')->nullable()->constrained('models');
            $table->string('feedback', 8)->nullable();
            $table->timestamps();

            $table->unique(['workspace_id', 'id']);
        });

        DB::statement("alter table questions add constraint questions_feedback_check check (feedback in ('up', 'down'))");

        RowSecurity::enable('questions');
        RowSecurity::grant('questions');
    }

    public function down(): void
    {
        Schema::dropIfExists('questions');
    }
};

<?php

use App\Support\RowSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The record a person sees of an investigation, and the authority on its status.
        Schema::create('agent_runs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('theme_id');
            $table->unsignedBigInteger('alert_id')->nullable();
            $table->foreignId('started_by')->constrained('users')->restrictOnDelete();
            $table->string('status', 32);
            $table->timestamps();

            $table->unique(['workspace_id', 'id']);
            $table->index(['workspace_id', 'theme_id']);
            $table->foreign(['workspace_id', 'theme_id'])->references(['workspace_id', 'id'])->on('themes')->cascadeOnDelete();
            $table->foreign(['workspace_id', 'alert_id'])->references(['workspace_id', 'id'])->on('alerts')->cascadeOnDelete();
        });

        Schema::create('drafts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('agent_run_id');
            $table->string('type', 32);
            // Masked: what staff type goes through the same masking as a comment.
            $table->text('text');
            $table->jsonb('evidence_ids')->default('[]');
            $table->string('status', 16);
            // Raised by every edit, so two reviewers cannot overwrite each other.
            $table->unsignedInteger('revision')->default(1);
            $table->foreignId('reviewer_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->index(['workspace_id', 'agent_run_id']);
            $table->index(['workspace_id', 'status']);
            $table->foreign(['workspace_id', 'agent_run_id'])->references(['workspace_id', 'id'])->on('agent_runs')->cascadeOnDelete();
        });

        foreach (['agent_runs', 'drafts'] as $table) {
            RowSecurity::enable($table);
            RowSecurity::grant($table);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('drafts');
        Schema::dropIfExists('agent_runs');
    }
};

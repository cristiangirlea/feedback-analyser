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
        Schema::create('analysis_runs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 32);
            $table->jsonb('settings')->default('{}');
            $table->jsonb('model_versions')->default('{}');
            $table->string('status', 16);
            // Both hold UTC.
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->unique(['workspace_id', 'id']);
        });

        Schema::create('themes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->jsonb('keywords')->default('[]');
            $table->text('description')->nullable();
            $table->string('status', 16);
            $table->vector('centre', 384)->nullable();
            // The model whose vectors the centre was computed from.
            $table->foreignId('centre_model_id')->nullable()->constrained('models');
            $table->string('named_by', 16);
            $table->timestamps();

            $table->unique(['workspace_id', 'id']);
            $table->index(['workspace_id', 'status']);
        });

        DB::statement("alter table themes add constraint themes_status_check check (status in ('proposed', 'active', 'merged', 'archived'))");
        DB::statement("alter table themes add constraint themes_named_by_check check (named_by in ('model', 'person'))");
        DB::statement('alter table themes add constraint themes_centre_model_check check ((centre is null) = (centre_model_id is null))');

        Schema::create('theme_assignments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('segment_id');
            $table->unsignedBigInteger('theme_id');
            $table->float('distance');
            $table->unsignedBigInteger('analysis_run_id');

            $table->index(['workspace_id', 'theme_id']);
            $table->index(['workspace_id', 'segment_id']);
            $table->foreign(['workspace_id', 'segment_id'])->references(['workspace_id', 'id'])->on('segments')->cascadeOnDelete();
            $table->foreign(['workspace_id', 'theme_id'])->references(['workspace_id', 'id'])->on('themes')->cascadeOnDelete();
            $table->foreign(['workspace_id', 'analysis_run_id'])->references(['workspace_id', 'id'])->on('analysis_runs')->cascadeOnDelete();
        });

        Schema::create('alerts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('theme_id');
            $table->date('week_start');
            // The numbers behind the alert, as the trend stage computed them.
            $table->jsonb('figures');
            $table->timestamps();

            $table->unique(['workspace_id', 'id']);
            $table->index(['workspace_id', 'theme_id', 'week_start']);
            $table->foreign(['workspace_id', 'theme_id'])->references(['workspace_id', 'id'])->on('themes')->cascadeOnDelete();
        });

        foreach (['analysis_runs', 'themes', 'theme_assignments', 'alerts'] as $table) {
            RowSecurity::enable($table);
            RowSecurity::grant($table);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('alerts');
        Schema::dropIfExists('theme_assignments');
        Schema::dropIfExists('themes');
        Schema::dropIfExists('analysis_runs');
    }
};

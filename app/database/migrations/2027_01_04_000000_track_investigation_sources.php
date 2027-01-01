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
        Schema::create('agent_run_sources', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('agent_run_id');
            $table->unsignedBigInteger('source_id');
            $table->unique(['workspace_id', 'agent_run_id', 'source_id']);
            $table->index(['workspace_id', 'source_id']);
            $table->foreign(['workspace_id', 'agent_run_id'])->references(['workspace_id', 'id'])->on('agent_runs')->cascadeOnDelete();
            $table->foreign(['workspace_id', 'source_id'])->references(['workspace_id', 'id'])->on('sources')->cascadeOnDelete();
        });
        RowSecurity::enable('agent_run_sources');
        RowSecurity::grant('agent_run_sources');

        DB::unprepared(<<<'SQL'
            alter table agent_runs drop constraint investigation_status,
                add constraint investigation_status check (status in (
                    'queued', 'running', 'awaiting_approval', 'approved', 'rejected', 'not_enough_evidence', 'stopped', 'failed', 'cancelled'
                ));
            alter table drafts add column reviewed_at timestamp;
            alter table drafts no force row level security;
            update drafts set reviewed_at = updated_at where reviewer_id is not null;
            alter table drafts force row level security;
            SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_run_sources');
        DB::unprepared(<<<'SQL'
            alter table drafts drop column reviewed_at;
            alter table agent_runs no force row level security;
            update agent_runs set status = 'failed', reason = 'source_deleted' where status = 'cancelled';
            alter table agent_runs force row level security;
            alter table agent_runs drop constraint investigation_status,
                add constraint investigation_status check (status in (
                    'queued', 'running', 'awaiting_approval', 'approved', 'rejected', 'not_enough_evidence', 'stopped', 'failed'
                ));
            SQL);
    }
};

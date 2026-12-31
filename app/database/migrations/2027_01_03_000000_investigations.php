<?php

use App\Support\RowSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    private function store(): string
    {
        return (string) DB::scalar("select quote_ident(current_schema() || '_checkpoints')");
    }

    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            alter table agent_runs
                add constraint investigation_status check (status in (
                    'queued', 'running', 'awaiting_approval', 'approved', 'rejected', 'not_enough_evidence', 'stopped', 'failed'
                )),
                add column reason varchar(48),
                add constraint investigation_reason check (
                    (status in ('failed', 'stopped')) = (reason is not null)
                    and (reason is null or reason ~ '^[a-z][a-z0-9_]*$')
                ),
                add column analyst_job varchar(32),
                add column deadline timestamp,
                add column next_check timestamp,
                add column continuations integer not null default 0,
                add column decision varchar(8) check (decision in ('approved', 'rejected')),
                add column started_at timestamp;
            create unique index active_investigation on agent_runs (workspace_id, theme_id) where status in ('queued', 'running');
            alter table drafts add column brief jsonb, add constraint one_draft unique (workspace_id, agent_run_id);
            SQL);
        DB::unprepared(strtr((string) file_get_contents(database_path('checkpoints.sql')), [
            '@app@' => RowSecurity::schema(),
            '@store@' => $this->store(),
            '@analyst@' => (string) DB::scalar("select quote_ident(? || '_analyst')", [config('database.connections.pgsql.username')]),
        ]));
    }

    public function down(): void
    {
        DB::statement('drop schema '.$this->store().' cascade');
        DB::unprepared(<<<'SQL'
            drop index active_investigation;
            alter table agent_runs drop constraint investigation_status, drop column reason,
                drop column analyst_job, drop column deadline, drop column next_check, drop column continuations,
                drop column decision, drop column started_at, drop column live_run_id;
            alter table drafts drop column brief, drop constraint one_draft;
            SQL);
    }
};

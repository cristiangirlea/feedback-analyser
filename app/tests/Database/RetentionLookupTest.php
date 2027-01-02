<?php

use App\Comments\Retention;
use App\Jobs\RetainCommentsJob;
use App\Support\WorkspaceContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

afterEach(function () {
    asOwner()->statement('truncate users, workspaces, models, jobs, failed_jobs restart identity cascade');
});

it('bounds the age and evidence lookups under workspace row security', function () {
    $this->artisan('migrate', ['--database' => 'migration'])->assertSuccessful();
    $this->travelTo(CarbonImmutable::parse('2027-03-31 00:30', 'UTC'));
    $owner = actor();
    $w = $owner->workspace;
    $source = sourceIn($w);
    app(WorkspaceContext::class)->run($w->id, function () use ($w, $owner, $source) {
        $w->update(['retention_months' => 1]);
        DB::unprepared(<<<SQL
            insert into imports (workspace_id, source_id, file_hash, status) values ($w->id, $source->id, 'file', 'finished');
            insert into comments (workspace_id, source_id, masked_text, commented_at, dedup_key)
                select $w->id, $source->id, 'Parcel', case when n = 1 then date '2025-01-01' else date '2027-03-30' end, lpad(n::text,64,'0')
                from generate_series(1,10000) n;
            insert into import_rows (workspace_id, import_id, line_number, dedup_key, status)
                select workspace_id, (select id from imports), id, dedup_key, 'stored' from comments;
            insert into themes (id, workspace_id, name, status, named_by, keywords, departed_source_ids)
                select id, workspace_id, 'Parcel', 'active', 'person', '[]', '[]' from comments;
            insert into analysis_runs (workspace_id, kind, status) values ($w->id, 'themes_group', 'succeeded');
            insert into segments (id, workspace_id, comment_id, ordinal, start_offset, end_offset, masked_text)
                select id, workspace_id, id, 0, 0, 6, 'Parcel' from comments;
            insert into theme_assignments (workspace_id, theme_id, segment_id, analysis_run_id)
                select workspace_id, id, id, (select id from analysis_runs) from segments;
            insert into agent_runs (id, workspace_id, theme_id, started_by, status)
                select id, workspace_id, id, {$owner->user->id}, 'awaiting_approval' from themes;
            insert into agent_run_sources (workspace_id, agent_run_id, source_id, comment_ids, theme_ids)
                select workspace_id, id, $source->id, jsonb_build_array(id), jsonb_build_array(theme_id) from agent_runs;
            insert into drafts (workspace_id, agent_run_id, type, text, status, evidence_ids, brief)
                select workspace_id, id, 'internal_ticket', 'Review', 'pending', jsonb_build_array(id),
                    jsonb_build_object('evidence', jsonb_build_array(jsonb_build_object('comment_id',id,'quote','Parcel'))) from agent_runs;
            insert into questions (workspace_id, masked_question, retrieval_mode, outcome, citations, answer)
                select workspace_id, 'Parcel?', 'keyword', 'answered', jsonb_build_array(jsonb_build_object('comment_id',id,'quote','Parcel','claim',0)), 'Parcel' from comments;
            SQL);
        asOwner()->statement('analyze comments, import_rows, questions, drafts, themes, agent_runs, agent_run_sources, segments, theme_assignments');
        expect(DB::scalar("select bool_and(row_security_active(t::regclass)) from unnest(array[
            'comments','import_rows','questions','drafts','themes','agent_runs','agent_run_sources','segments','theme_assignments'
        ]) t"))->toBeTrue();
        $plans = [];
        DB::listen(function (QueryExecuted $query) use (&$plans) {
            if (str_starts_with($query->sql, 'select ') && str_contains($query->sql, ' from "')) {
                $plans[$query->sql] = implode("\n", array_column(DB::select('explain (analyze, timing off) '.$query->sql, $query->bindings), 'QUERY PLAN'));
            }
        });
        expect(Retention::preview(1)['count'])->toBe(1);
        (new RetainCommentsJob($w->id))->handle();
        $age = array_filter($plans, fn ($sql) => str_contains($sql, 'retention_date'), ARRAY_FILTER_USE_KEY);
        expect($age)->toHaveCount(2);
        foreach ($age as $plan) {
            expect($plan)->toContain('comments_by_age')->toMatch('/Index Cond: .*retention_date </');
        }
        $lookup = function (string $prefix) use ($plans): string {
            return collect($plans)->filter(fn ($plan, $sql) => str_starts_with($sql, $prefix))->sole();
        };
        expect($lookup('select "id" from "imports"'))->toContain('import_rows_workspace_id_dedup_key_index')
            ->and($lookup('select * from "questions"'))->toMatch('/Function Scan on jsonb_to_recordset .*loops=10000[)]/')
            ->and($lookup('select * from "drafts"'))->toMatch('/Function Scan on jsonb_array_elements_text .*loops=10000[)]/')
            ->and($lookup('select "id" from "themes"'))->toMatch('/Function Scan on jsonb_array_elements_text .*loops=9999[)]/')
            ->and($lookup('select * from "agent_runs" where "status"'))->toMatch('/Scan on agent_run_sources .*loops=1[)]/');
        expect(DB::table('agent_runs')->where('status', 'cancelled')->count())->toBe(1);
    });
});

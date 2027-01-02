<?php

use App\Support\WorkspaceContext;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../Support/workspaceRows.php';
require_once __DIR__.'/../Support/export.php';

it('accounts for every table in the catalogue when exporting', function () {
    $this->artisan('migrate', ['--database' => 'migration'])->assertSuccessful();
    $excluded = [
        'users' => 'Account details', 'memberships' => 'Access control', 'invitations' => 'Addresses and secrets',
        'api_tokens' => 'Credentials', 'agent_run_tokens' => 'Credentials',
        'imports' => 'File details and reports', 'embeddings' => 'Vectors', 'models' => 'Shared registry',
        'analysis_runs' => 'Processing history', 'theme_suggestions' => 'Unapplied edits',
        'theme_rules' => 'Grouping instructions', 'theme_exemplars' => 'A subset of the exported segments',
        'alerts' => 'Trend notifications', 'agent_run_sources' => 'Internal deletion tracking',
        'audit_log' => 'Access history', 'retrieval_searches' => 'Search history',
        'jobs' => 'Queue payloads', 'failed_jobs' => 'Failures', 'rate_limits' => 'Request counters',
        'cache' => 'Shared cache', 'cache_locks' => 'Queue locks', 'migrations' => 'Schema history',
        'public_checkpoints.checkpoint_migrations' => 'Schema history',
        'public_checkpoints.checkpoints' => 'Intermediate state',
        'public_checkpoints.checkpoint_writes' => 'Intermediate writes',
        'public_checkpoints.checkpoint_blobs' => 'Intermediate data',
    ];
    // Given to the owner, then kept back. A column added later fails until somebody decides on it.
    $columns = [
        'workspaces' => [['id', 'name', 'trend_factor', 'trend_minimum', 'retention_months', 'sentiment_model_id'], [
            'created_at', 'updated_at', 'demo', 'theme_passes', 'embedding_model_id', 'embed_lease', 'embed_lease_until',
            'embed_paused_until', 'embed_idle_runs', 'embed_queued_until', 'embed_cleanup_pending', 'sentiment_lease',
            'sentiment_lease_until', 'sentiment_paused_until', 'sentiment_idle_runs', 'sentiment_queued_until',
        ]],
        'sources' => [['id', 'name', 'created_at'], ['workspace_id', 'column_mapping', 'updated_at', 'demo']],
        'comments' => [
            ['id', 'source_id', 'masked_text', 'commented_at', 'rating', 'language', 'labels', 'created_at'],
            ['workspace_id', 'external_id', 'dedup_key', 'search_vector', 'updated_at', 'retention_date'],
        ],
        'import_rows' => [['import_id', 'dedup_key', 'status', 'id'], [
            'workspace_id', 'line_number', 'reason', 'mask_faults', 'mask_fault_at', 'mask_attempts', 'mask_jobs',
            'mask_retry_from', 'mask_skipped',
        ]],
        'mask_spans' => [['comment_id', 'masked_start', 'masked_end', 'label'], [
            'id', 'workspace_id', 'original_start', 'original_end', 'rule', 'model_id', 'score',
        ]],
        'sentiments' => [['comment_id', 'segment_id', 'label', 'score', 'model_id', 'derived'], ['id', 'workspace_id']],
        'segments' => [['id', 'comment_id', 'ordinal', 'start_offset', 'end_offset'], [
            'workspace_id', 'masked_text', 'theme_checked_at', 'theme_checked_model_id', 'theme_group_pass_id',
        ]],
        'theme_assignments' => [['segment_id', 'theme_id'], ['id', 'workspace_id', 'distance', 'analysis_run_id']],
        'themes' => [['id', 'name', 'description', 'status', 'named_by', 'version', 'merged_into_id', 'keywords'], [
            'workspace_id', 'centre', 'centre_model_id', 'created_at', 'updated_at', 'member_count', 'analysis_run_id',
            'model_named', 'naming_failures', 'departed_source_ids', 'naming_segment_ids', 'keyword_segment_ids',
        ]],
        'questions' => [
            ['id', 'masked_question', 'filters', 'outcome', 'retrieval_mode', 'feedback', 'created_at', 'answer', 'citations', 'check_results'],
            ['workspace_id', 'ranking_version', 'scores', 'retrieved_ids', 'updated_at', 'writer'],
        ],
        'agent_runs' => [['id', 'theme_id', 'status', 'started_by', 'created_at', 'decision'], [
            'workspace_id', 'alert_id', 'updated_at', 'tool_calls', 'reason', 'analyst_job', 'deadline', 'next_check',
            'continuations', 'started_at', 'live_run_id', 'tracks_theme_reads',
        ]],
        'drafts' => [['agent_run_id', 'revision', 'status', 'type', 'text', 'reviewer_id', 'reviewed_at', 'brief'], [
            'id', 'workspace_id', 'evidence_ids', 'created_at', 'updated_at',
        ]],
    ];
    $exported = array_keys($columns);
    expect(array_column(eraseTables(), 'name'))->toEqualCanonicalizing([...$exported, ...array_keys($excluded)]);
    foreach ($columns as $table => [$given, $kept]) {
        expect(asOwner()->getSchemaBuilder()->getColumnListing($table))->toEqualCanonicalizing([...$given, ...$kept], $table);
    }

    try {
        $owner = actor();
        $id = $owner->workspace->id;
        $model = DB::table('models')->insertGetId(['task' => 'embed', 'name' => 'example', 'revision' => 'r1', 'file_hash' => str_repeat('c', 64)]);
        app(WorkspaceContext::class)->run($id, fn () => plantRows($id, $owner->user->id, $model));
        $response = call($owner->token, 'GET', "api/v1/workspaces/{$id}/export")->assertOk();
        $seen = [];
        DB::listen(function (QueryExecuted $query) use (&$seen) {
            preg_match_all('/\bfrom "(\w+)"/', $query->sql, $matches);
            array_push($seen, ...$matches[1]);
        });
        exportFiles($response->streamedContent());
        expect(array_diff($exported, $seen))->toBe([]);
    } finally {
        asOwner()->statement('truncate users, workspaces, models restart identity cascade');
    }
});

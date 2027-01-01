<?php

use App\Enums\Role;
use App\Support\WorkspaceContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
 * The second layer on its own. Every statement under test is bare SQL on the application's
 * connection, as the application's role, with no model and so no query scope: what holds, the
 * database holds. The workspace is set through the context, which is how the session gets it.
 * The tables are read from the catalogue, so a table added later is tested without being named,
 * and fails until it has a forced policy and a row planted below.
 */

/**
 * Every table of the schema that belongs to a workspace, with the column that names it.
 *
 * @return array<string, string> table => column
 */
function workspaceTables(): array
{
    $tables = DB::select(<<<'SQL'
        select c.relname as name
        from pg_class c
        join pg_namespace n on n.oid = c.relnamespace
        join pg_attribute a on a.attrelid = c.oid and a.attname = 'workspace_id' and not a.attisdropped
        where c.relkind in ('r', 'p') and n.nspname = current_schema()
        order by c.relname
        SQL);

    return ['workspaces' => 'id'] + array_fill_keys(array_column($tables, 'name'), 'workspace_id');
}

function sessionSetting(): ?string
{
    return DB::scalar("select current_setting('app.workspace_id', true)");
}

/**
 * Runs one statement in a savepoint and gives the rows it touched, or the SQLSTATE and message
 * it was refused with. The transaction of the test survives a refusal.
 *
 * @param  array<int, mixed>  $bindings
 */
function attempt(string $sql, array $bindings = []): int|string
{
    try {
        return DB::transaction(fn (): int => DB::affectingStatement($sql, $bindings));
    } catch (QueryException $e) {
        return $e->getCode().' '.$e->getPrevious()?->getMessage();
    }
}

/**
 * One row in every workspace table for the workspace that is set, written as the application
 * would write it. The model registry sits above a workspace and is shared.
 */
function plantRows(int $workspaceId, int $userId, int $modelId): void
{
    $insert = fn (string $table, array $values): int => DB::table($table)->insertGetId(['workspace_id' => $workspaceId] + $values);

    $source = $insert('sources', ['name' => 'Reviews']);
    $import = $insert('imports', ['source_id' => $source, 'file_hash' => str_repeat('a', 64), 'status' => 'done']);
    $insert('import_rows', ['import_id' => $import, 'line_number' => 1, 'dedup_key' => str_repeat('b', 64), 'status' => 'stored']);
    $comment = $insert('comments', ['source_id' => $source, 'masked_text' => 'Late again, says [PERSON].', 'dedup_key' => str_repeat('b', 64), 'search_vector' => DB::raw("to_tsvector('english', 'late again')")]);
    $insert('mask_spans', ['comment_id' => $comment, 'original_start' => 17, 'original_end' => 25, 'masked_start' => 17, 'masked_end' => 25, 'label' => 'PERSON', 'model_id' => $modelId, 'score' => 0.9]);
    $segment = $insert('segments', ['comment_id' => $comment, 'ordinal' => 0, 'start_offset' => 0, 'end_offset' => 10, 'masked_text' => 'Late again']);
    $insert('embeddings', ['segment_id' => $segment, 'model_id' => $modelId, 'embedding' => DB::raw('array_fill(0.5, array[384])::vector')]);
    $insert('sentiments', ['segment_id' => $segment, 'label' => 'negative', 'score' => 0.8, 'model_id' => $modelId]);
    $run = $insert('analysis_runs', ['kind' => 'group', 'status' => 'done']);
    $theme = $insert('themes', ['name' => 'Delivery delays', 'status' => 'active', 'named_by' => 'model']);
    $insert('theme_assignments', ['segment_id' => $segment, 'theme_id' => $theme, 'distance' => 0.2, 'analysis_run_id' => $run]);
    $insert('theme_exemplars', ['segment_id' => $segment, 'theme_id' => $theme]);
    $insert('theme_rules', ['kind' => 'items_in_theme', 'theme_id' => $theme, 'groups' => json_encode([[$segment]])]);
    $insert('theme_suggestions', ['analysis_run_id' => $run, 'kind' => 'split', 'theme_id' => $theme, 'parts' => json_encode([[$segment]])]);
    $alert = $insert('alerts', ['theme_id' => $theme, 'week_start' => '2026-11-30', 'figures' => '{"mentions": 24}']);
    $insert('questions', ['masked_question' => 'Why late?', 'retrieval_mode' => 'keyword', 'outcome' => 'nothing_found']);
    $agentRun = $insert('agent_runs', ['theme_id' => $theme, 'alert_id' => $alert, 'started_by' => $userId, 'status' => 'awaiting_approval']);
    $insert('agent_run_sources', ['agent_run_id' => $agentRun, 'source_id' => $source]);
    $insert('agent_run_tokens', ['agent_run_id' => $agentRun, 'prefix' => bin2hex(random_bytes(6)), 'token_hash' => bin2hex(random_bytes(32)), 'expires_at' => now()->addHour()]);
    $insert('drafts', ['agent_run_id' => $agentRun, 'type' => 'reply_template', 'text' => 'Sorry for the delay.', 'status' => 'pending']);
    $insert('audit_log', ['user_id' => $userId, 'action' => 'import.created', 'subject_type' => 'import', 'subject_id' => $import]);
}

/** An insert of one row given as JSON; a generated column takes no value. */
function copyRow(string $table): string
{
    $columns = DB::scalar("select string_agg(quote_ident(attname), ', ' order by attnum) from pg_attribute where attrelid = ?::regclass and attnum > 0 and not attisdropped and attgenerated = ''", [$table]);

    return "insert into {$table} ({$columns}) select {$columns} from jsonb_populate_record(null::{$table}, ?::jsonb)";
}

beforeEach(function () {
    $this->context = app(WorkspaceContext::class);
    $this->a = actor();
    $this->b = actor();
    inviteTo($this->a->workspace, 'guest.a@example.test', Role::Viewer);
    inviteTo($this->b->workspace, 'guest.b@example.test', Role::Viewer);

    $model = DB::table('models')->insertGetId(['task' => 'embed', 'name' => 'all-MiniLM-L6-v2', 'revision' => 'r1', 'file_hash' => str_repeat('c', 64)]);

    foreach ([$this->a, $this->b] as $actor) {
        $this->context->run($actor->workspace->id, fn () => plantRows($actor->workspace->id, $actor->user->id, $model));
    }

    $this->idA = $this->a->workspace->id;
    $this->idB = $this->b->workspace->id;

    // How many rows each workspace holds in a table, read inside that workspace.
    $this->rowsOf = fn (int $workspaceId, string $table): int => $this->context->run($workspaceId, fn (): int => (int) DB::scalar("select count(*) from {$table}"));
});

it('runs as a role that row-level security binds', function () {
    $role = DB::selectOne('select rolsuper, rolbypassrls from pg_roles where rolname = current_user');
    $owned = DB::scalar("select count(*) from pg_class where relkind in ('r', 'p') and relnamespace = current_schema()::regnamespace and pg_has_role(current_user, relowner, 'MEMBER')");

    expect(DB::scalar('select current_user'))->toBe(config('database.connections.pgsql.username'))
        ->and($role->rolsuper)->toBeFalse()
        ->and($role->rolbypassrls)->toBeFalse()
        ->and($owned)->toBe(0);
});

it('has a forced policy of the one shape on every workspace table', function () {
    $tables = workspaceTables();
    $match = fn (string $column): string => "({$column} = (NULLIF(current_setting('app.workspace_id'::text, true), ''::text))::bigint)";

    // Twenty today; the count only guards against the catalogue query going blind.
    expect(count($tables))->toBeGreaterThanOrEqual(20);

    foreach ($tables as $table => $column) {
        $flags = DB::selectOne('select relrowsecurity, relforcerowsecurity from pg_class where oid = ?::regclass', [$table]);
        $policies = collect(DB::select("select policyname, cmd, permissive, roles::text as roles, qual, with_check from pg_policies where schemaname = current_schema() and tablename = ? and policyname <> 'lookup_by_function' and not (tablename = 'workspaces' and policyname = 'test_list_workspaces')", [$table]));

        expect($flags->relrowsecurity)->toBeTrue("{$table} has row-level security off")
            ->and($flags->relforcerowsecurity)->toBeTrue("{$table} does not force row-level security on its owner")
            ->and($policies->map(fn (object $policy): array => (array) $policy)->all())->toBe([[
                'policyname' => 'workspace_isolation',
                'cmd' => 'ALL',
                'permissive' => 'PERMISSIVE',
                'roles' => '{public}',
                'qual' => $match($column),
                'with_check' => $match($column),
            ]], "{$table} must have exactly the one policy");
    }
});

it('opens only five tables to the lookup functions, for reading, for the owning role alone', function () {
    $lookups = collect(DB::select("select tablename, cmd, roles::text as roles, qual from pg_policies where schemaname = current_schema() and policyname = 'lookup_by_function' order by tablename"));

    expect($lookups->pluck('tablename')->all())->toBe(['agent_run_tokens', 'api_tokens', 'invitations', 'memberships', 'workspaces'])
        ->and($lookups->pluck('cmd')->unique()->all())->toBe(['SELECT'])
        ->and($lookups->pluck('roles')->unique()->all())->toBe(['{'.config('database.connections.migration.username').'}'])
        ->and($lookups->pluck('qual')->unique()->all())->toBe(["(current_setting('app.definer_lookup'::text, true) = 'on'::text)"]);

    // The switch is of no use to the application's role: the policy is not for it.
    DB::select("select set_config('app.definer_lookup', 'on', false)");
    expect(DB::scalar('select count(*) from api_tokens'))->toBe(0)
        ->and(DB::scalar('select count(*) from agent_run_tokens'))->toBe(0)
        ->and(DB::scalar('select count(*) from workspaces'))->toBe(0);
    DB::select("select set_config('app.definer_lookup', 'off', false)");
});

it('shows no row and takes no write when no workspace is set', function () {
    foreach (workspaceTables() as $table => $column) {
        $copy = $this->context->run($this->idA, fn (): string => DB::scalar("select to_jsonb(t) || jsonb_build_object('id', t.id + 1000000) from {$table} t limit 1"));

        expect(sessionSetting())->toBe('');

        expect(DB::scalar("select count(*) from {$table}"))->toBe(0, "{$table} shows rows with no workspace set")
            ->and(attempt(copyRow($table), [$copy]))->toStartWith('42501', "{$table} takes an insert with no workspace set");

        // The audit log is append-only, so there the statement itself is refused; elsewhere it finds no row.
        $untouched = $table === 'audit_log' ? fn (int|string $done): bool => str_starts_with((string) $done, '42501') : fn (int|string $done): bool => $done === 0;

        expect($untouched(attempt("update {$table} set {$column} = {$column}")))->toBeTrue("{$table} takes an update with no workspace set")
            ->and($untouched(attempt("delete from {$table}")))->toBeTrue("{$table} takes a delete with no workspace set");
    }

    foreach (workspaceTables() as $table => $column) {
        expect(($this->rowsOf)($this->idA, $table))->toBeGreaterThanOrEqual(1, "{$table} lost a row of the first workspace")
            ->and(($this->rowsOf)($this->idB, $table))->toBeGreaterThanOrEqual(1, "{$table} lost a row of the second workspace");
    }
});

it('shows only the rows of the workspace that is set and refuses a write that names another', function () {
    $before = [];

    foreach (workspaceTables() as $table => $column) {
        $before[$table] = [($this->rowsOf)($this->idA, $table), ($this->rowsOf)($this->idB, $table)];
    }

    $this->context->set($this->idA);

    foreach (workspaceTables() as $table => $column) {
        $moved = DB::scalar("select to_jsonb(t) || jsonb_build_object('id', t.id + 1000000) || jsonb_build_object(?::text, ?::bigint) from {$table} t limit 1", [$column, $this->idB]);

        expect(array_column(DB::select("select distinct {$column} as workspace from {$table}"), 'workspace'))->toBe([$this->idA], "{$table} shows rows of another workspace")
            ->and(DB::scalar("select count(*) from {$table} where {$column} = ?", [$this->idB]))->toBe(0)
            ->and(attempt(copyRow($table), [$moved]))->toStartWith('42501', "{$table} takes an insert that names another workspace")
            ->and(attempt("update {$table} set {$column} = ?", [$this->idB]))->toStartWith('42501', "{$table} lets a row move to another workspace");

        if ($table !== 'audit_log') {
            expect(attempt("update {$table} set {$column} = {$column} where {$column} = ?", [$this->idB]))->toBe(0, "{$table} lets an update reach another workspace")
                ->and(attempt("delete from {$table} where {$column} = ?", [$this->idB]))->toBe(0, "{$table} lets a delete reach another workspace");
        }
    }

    $this->context->clear();

    foreach (workspaceTables() as $table => $column) {
        expect([($this->rowsOf)($this->idA, $table), ($this->rowsOf)($this->idB, $table)])->toBe($before[$table], "{$table} changed");
    }
});

it('names the policy when it refuses, so the refusal is the policy and nothing else', function () {
    $this->context->set($this->idA);

    expect(attempt('insert into sources (workspace_id, name) values (?, ?)', [$this->idB, 'Smuggled']))
        ->toContain('42501', 'row-level security policy for table "sources"');
});

it('takes a write for the workspace that is set', function () {
    $this->context->set($this->idA);

    expect(attempt('insert into sources (workspace_id, name) values (?, ?)', [$this->idA, 'Own']))->toBe(1)
        ->and(attempt('update sources set name = ? where name = ?', ['Renamed', 'Own']))->toBe(1)
        ->and(attempt('delete from sources where name = ?', ['Renamed']))->toBe(1);
});

it('keeps the search records of a workspace to it, by corpus, scope column and value', function () {
    $columns = 'id, searched_at, corpus, mode, ranking_version, scope_column, scope_value, scope, result_limit, results, result_count, floor_refused, duration_us';
    $record = fn (string $corpus, string $column, int|string $value): int|string => attempt(
        "insert into retrieval_searches ({$columns}) values (gen_random_uuid(), now(), ?, 'keyword', 'keyword-en-v1', ?, ?, '{}', 10, '[]', 0, false, 1)",
        [$corpus, $column, (string) $value],
    );
    $match = "((corpus)::text = 'comments'::text) AND ((scope_column)::text = 'workspace_id'::text) AND ((scope_value)::text = ((NULLIF(current_setting('app.workspace_id'::text, true), ''::text))::bigint)::text)";
    $flags = DB::selectOne("select relrowsecurity, relforcerowsecurity from pg_class where oid = 'retrieval_searches'::regclass");
    $policies = DB::select("select policyname, cmd, qual, with_check from pg_policies where schemaname = current_schema() and tablename = 'retrieval_searches'");

    expect([$flags->relrowsecurity, $flags->relforcerowsecurity])->toBe([true, true])
        ->and(array_map(fn (object $policy): array => (array) $policy, $policies))->toBe([[
            'policyname' => 'workspace_isolation', 'cmd' => 'ALL', 'qual' => "({$match})", 'with_check' => "({$match})",
        ]]);

    // No workspace set: nothing to see and nothing to add.
    expect($record('comments', 'workspace_id', $this->idA))->toStartWith('42501');

    $this->context->set($this->idB);
    expect($record('comments', 'workspace_id', $this->idB))->toBe(1);

    $this->context->set($this->idA);
    expect($record('comments', 'workspace_id', $this->idA))->toBe(1)
        ->and($record('comments', 'workspace_id', $this->idB))->toStartWith('42501')
        // Another corpus or another scope column with the same number names no workspace.
        ->and($record('articles', 'workspace_id', $this->idA))->toStartWith('42501')
        ->and($record('comments', 'source_id', $this->idA))->toStartWith('42501')
        ->and(DB::select('select scope_value from retrieval_searches'))->toHaveCount(1)
        ->and(DB::scalar('select scope_value from retrieval_searches'))->toBe((string) $this->idA)
        // Append-only for the application.
        ->and(attempt('update retrieval_searches set result_count = 2'))->toStartWith('42501')
        ->and(attempt('delete from retrieval_searches'))->toStartWith('42501');

    $this->context->clear();
    expect(DB::scalar('select count(*) from retrieval_searches'))->toBe(0);

    DB::select("select set_config('app.workspace_id', 'everything', false)");
    expect(attempt('select count(*) from retrieval_searches'))->toStartWith('22P02');
});

it('refuses a setting that is not a workspace id instead of guessing', function () {
    DB::select("select set_config('app.workspace_id', 'everything', false)");

    expect(attempt('select count(*) from memberships'))->toStartWith('22P02');
});

it('keeps the audit log append-only for the application, even inside its own workspace', function () {
    $this->context->set($this->idA);

    expect(attempt('insert into audit_log (workspace_id, action) values (?, ?)', [$this->idA, 'theme.renamed']))->toBe(1)
        ->and(attempt('update audit_log set action = ?', ['changed']))->toContain('42501', 'permission denied')
        ->and(attempt('delete from audit_log'))->toContain('42501', 'permission denied')
        ->and(attempt('truncate audit_log'))->toContain('42501', 'permission denied');
});

it('does not let a row point at a row of another workspace', function () {
    $runOfB = $this->context->run($this->idB, fn () => DB::scalar('select id from agent_runs'));
    $sourceOfB = $this->context->run($this->idB, fn (): int => DB::scalar('select id from sources limit 1'));
    $this->context->set($this->idA);

    $insert = 'insert into agent_run_sources (workspace_id, agent_run_id, source_id) values (?, ?, ?)';
    $source = DB::scalar('select id from sources');
    $run = DB::scalar('select id from agent_runs');
    expect(attempt($insert, [$this->idA, $runOfB, $source]))->toStartWith('23503')
        ->and(attempt($insert, [$this->idA, $run, $sourceOfB]))->toStartWith('23503')
        ->and(attempt($insert, [$this->idA, $run, $source]))->toStartWith('23505');

    // The policy passes, since the row names the workspace that is set; the foreign key does not.
    expect(attempt('insert into comments (workspace_id, source_id, masked_text, dedup_key) values (?, ?, ?, ?)', [$this->idA, $sourceOfB, 'Text', str_repeat('d', 64)]))
        ->toStartWith('23503');
});

it('requires both parts of the run token lookup outside a workspace', function () {
    $row = $this->context->run($this->idA, fn () => DB::table('agent_run_tokens')->sole());
    $lookup = fn ($prefix, $hash) => DB::select('select id from app_run_token_by_secret(?, ?)', [$prefix, $hash]);

    expect(DB::table('agent_run_tokens')->count())->toBe(0)
        ->and($lookup($row->prefix, ''))->toBe([])
        ->and($lookup('', $row->token_hash))->toBe([])
        ->and(array_column($lookup($row->prefix, $row->token_hash), 'id'))->toBe([$row->id])
        ->and(DB::scalar("select current_setting('app.definer_lookup', true)"))->toBe('off');
});

it('gives the lookup functions back only what the caller already holds the secret or the person for', function () {
    $token = fn (string $prefix, string $hash): array => DB::select('select id, workspace_id from app_token_by_secret(?, ?)', [$prefix, $hash]);
    $row = $this->context->run($this->idA, fn (): object => DB::selectOne('select prefix, token_hash from api_tokens limit 1'));
    $invitation = $this->context->run($this->idB, fn (): object => DB::selectOne('select id, prefix, secret_hash from invitations limit 1'));

    expect(sessionSetting())->toBe('')
        ->and(array_column($token($row->prefix, $row->token_hash), 'workspace_id'))->toBe([$this->idA])
        // The prefix is shown in lists; alone, or with the hash of another token, it finds nothing.
        ->and($token($row->prefix, str_repeat('0', 64)))->toBe([])
        ->and($token('', ''))->toBe([])
        ->and(array_column(DB::select('select id from app_invitation_by_secret(?, ?)', [$invitation->prefix, $invitation->secret_hash]), 'id'))->toBe([$invitation->id])
        ->and(DB::select('select id from app_invitation_by_secret(?, ?)', [$invitation->prefix, $row->token_hash]))->toBe([]);

    joinWorkspace($this->b->workspace, $this->a->user, Role::Viewer);

    expect(array_map(fn (object $found): array => (array) $found, DB::select('select * from app_memberships_of(?) order by workspace_id', [$this->a->user->id])))->toBe([
        ['workspace_id' => $this->idA, 'user_id' => $this->a->user->id, 'role' => 'owner', 'workspace_name' => $this->a->workspace->name],
        ['workspace_id' => $this->idB, 'user_id' => $this->a->user->id, 'role' => 'viewer', 'workspace_name' => $this->b->workspace->name],
    ])
        ->and(DB::select('select * from app_memberships_of(?)', [0]))->toBe([]);

    // The switch a function turns on for its query is off again when it returns.
    expect(DB::scalar("select current_setting('app.definer_lookup', true)"))->toBe('off')
        ->and(DB::scalar('select count(*) from memberships'))->toBe(0);
});

it('lets nobody but the application and the owning role call the lookup functions', function () {
    $grants = collect(DB::select("select p.proname, coalesce(p.proacl::text, 'default') as acl, p.prosecdef, p.proconfig::text as config, pg_get_userbyid(p.proowner) as owner from pg_proc p where p.pronamespace = current_schema()::regnamespace and p.proname like 'app\\_%' order by p.proname"));
    $owner = config('database.connections.migration.username');
    $application = config('database.connections.pgsql.username');

    expect($grants->pluck('proname')->all())->toBe(['app_invitation_by_secret', 'app_memberships_of', 'app_run_token_by_secret', 'app_token_by_secret', 'app_workspace_ids'])
        ->and($grants->pluck('prosecdef')->unique()->all())->toBe([true])
        ->and($grants->pluck('owner')->unique()->all())->toBe([$owner])
        ->and($grants->pluck('config')->unique()->all())->toBe(['{"search_path=pg_catalog, pg_temp"}'])
        ->and($grants->pluck('acl')->unique()->all())->toBe(["{{$owner}=X/{$owner},{$application}=X/{$owner}}"]);
});

it('gives the application nothing of the structure', function () {
    expect(attempt('create table smuggled (id bigint)'))->toStartWith('42501')
        ->and(attempt('select count(*) from migrations'))->toStartWith('42501')
        ->and(attempt('select last_value from workspaces_id_seq'))->toStartWith('42501')
        ->and(attempt('alter table memberships disable row level security'))->toStartWith('42501')
        ->and(attempt('drop policy workspace_isolation on memberships'))->toStartWith('42501');
});

it('refuses a sentence in the columns that must hold no content', function (string $sql, array $values) {
    $this->context->set($this->idA);
    $import = DB::scalar('select id from imports limit 1');
    $planted = [':workspace' => $this->idA, ':import' => $import, ':theme' => DB::scalar('select id from themes limit 1'), ':run' => DB::scalar('select id from analysis_runs limit 1')];
    $bindings = array_map(fn (mixed $value): mixed => is_string($value) && array_key_exists($value, $planted) ? $planted[$value] : $value, $values);

    // A check constraint, not the length: each of these fits the column.
    expect(attempt($sql, $bindings))->toStartWith('23514');
})->with([
    'audit_log.action' => ['insert into audit_log (workspace_id, action) values (?, ?)', [':workspace', 'Customer says the parcel never came']],
    'audit_log.action, a segment that is a number' => ['insert into audit_log (workspace_id, action) values (?, ?)', [':workspace', 'order.4411']],
    'audit_log.action, five segments' => ['insert into audit_log (workspace_id, action) values (?, ?)', [':workspace', 'my.parcel.never.came.again']],
    'audit_log.action, a capital' => ['insert into audit_log (workspace_id, action) values (?, ?)', [':workspace', 'Import.created']],
    'audit_log.subject_type, punctuation' => ['insert into audit_log (workspace_id, action, subject_type) values (?, ?, ?)', [':workspace', 'import.created', 'call-me']],
    'audit_log.subject_type' => ['insert into audit_log (workspace_id, action, subject_type) values (?, ?, ?)', [':workspace', 'import.created', 'Ada Example']],
    'import_rows.reason' => ['insert into import_rows (workspace_id, import_id, line_number, status, reason) values (?, ?, 7, ?, ?)', [':workspace', ':import', 'quarantined', 'Late again, says Ada']],
    'import_rows.dedup_key' => ['insert into import_rows (workspace_id, import_id, line_number, dedup_key) values (?, ?, 8, ?)', [':workspace', ':import', 'my parcel was late and nobody answered the phone at all, twice!!']],
    'import_rows.mask_jobs' => ['insert into import_rows (workspace_id, import_id, line_number, mask_jobs) values (?, ?, 9, ?)', [':workspace', ':import', '{"my parcel was late, says Ada"}']],
    'import_rows.mask_jobs, after a good entry' => ['insert into import_rows (workspace_id, import_id, line_number, mask_jobs) values (?, ?, 9, ?)', [':workspace', ':import', '{0:0123456789abcdef:'.str_repeat('a', 32).',late again}']],
    'import_rows.mask_jobs, an empty entry' => ['insert into import_rows (workspace_id, import_id, line_number, mask_jobs) values (?, ?, 9, ?)', [':workspace', ':import', '{NULL}']],
    'import_rows.mask_jobs, a batch done under a sentence' => ['insert into import_rows (workspace_id, import_id, line_number, mask_jobs) values (?, ?, 9, ?)', [':workspace', ':import', '{"0:0123456789abcdef:done:1:my parcel was late"}']],
    'import_rows.mask_jobs, a batch done under an address' => ['insert into import_rows (workspace_id, import_id, line_number, mask_jobs) values (?, ?, 9, ?)', [':workspace', ':import', '{0:0123456789abcdef:done:1:ada@example.com}']],
    'import_rows.mask_jobs, a span labelled with a word of the text' => ['insert into import_rows (workspace_id, import_id, line_number, mask_jobs) values (?, ?, 9, ?)', [':workspace', ':import', '{0:0123456789abcdef:0:0:3:Ada:rule:email:0.9}']],
    'import_rows.mask_jobs, a span with text for its source' => ['insert into import_rows (workspace_id, import_id, line_number, mask_jobs) values (?, ?, 9, ?)', [':workspace', ':import', '{"0:0123456789abcdef:0:0:3:PER:rule:ada lovelace:0.9"}']],
    'import_rows.mask_jobs, a span with text for its score' => ['insert into import_rows (workspace_id, import_id, line_number, mask_jobs) values (?, ?, 9, ?)', [':workspace', ':import', '{0:0123456789abcdef:0:0:3:PER:model:PER:late}']],
    'theme_rules.groups' => ['insert into theme_rules (workspace_id, kind, groups) values (?, ?, ?)', [':workspace', 'must_link', '[["my parcel was late, says Ada"]]']],
    'theme_rules.groups, a fraction' => ['insert into theme_rules (workspace_id, kind, groups) values (?, ?, ?)', [':workspace', 'must_link', '[[1.5]]']],
    'theme_rules.groups, an object' => ['insert into theme_rules (workspace_id, kind, groups) values (?, ?, ?)', [':workspace', 'must_link', '[{"Ada": 1}]']],
    'theme_rules.groups, one list kept apart' => ['insert into theme_rules (workspace_id, kind, groups) values (?, ?, ?)', [':workspace', 'cannot_link', '[[1, 2]]']],
    'theme_rules.theme_id, missing' => ['insert into theme_rules (workspace_id, kind, groups) values (?, ?, ?)', [':workspace', 'items_in_theme', '[[1]]']],
    'theme_suggestions.parts' => ['insert into theme_suggestions (workspace_id, analysis_run_id, kind, theme_id, parts) values (?, ?, ?, ?, ?)', [':workspace', ':run', 'split', ':theme', '[["late again, says Ada"]]']],
    'theme_suggestions.parts, on a merge' => ['insert into theme_suggestions (workspace_id, analysis_run_id, kind, theme_id, other_theme_id, distance, parts) values (?, ?, ?, ?, ?, 0.1, ?)', [':workspace', ':run', 'merge', ':theme', ':theme', '[[1]]']],
]);

it('takes the codes those columns are for', function () {
    $this->context->set($this->idA);
    $import = DB::scalar('select id from imports limit 1');

    expect(attempt('insert into audit_log (workspace_id, action, subject_type, subject_id) values (?, ?, ?, 4411)', [$this->idA, 'agent.tool_call', 'agent_run']))->toBe(1)
        // Four segments at most, and a digit after a segment's first letter.
        ->and(attempt('insert into audit_log (workspace_id, action) values (?, ?)', [$this->idA, 'agent.v2.tool_call']))->toBe(1)
        ->and(attempt('insert into import_rows (workspace_id, import_id, line_number, status, reason) values (?, ?, 7, ?, ?)', [$this->idA, $import, 'quarantined', 'invalid_date']))->toBe(1)
        ->and(attempt('insert into theme_rules (workspace_id, kind, groups) values (?, ?, ?)', [$this->idA, 'cannot_link', '[[1, 2], [3]]']))->toBe(1)
        ->and(attempt('insert into theme_suggestions (workspace_id, analysis_run_id, kind, theme_id, parts) values (?, ?, ?, ?, ?)', [$this->idA, DB::scalar('select id from analysis_runs limit 1'), 'split', DB::scalar('select id from themes limit 1'), '[[1, 2], [3]]']))->toBe(1)
        ->and(attempt('insert into import_rows (workspace_id, import_id, line_number, mask_jobs) values (?, ?, 9, ?)', [$this->idA, $import, '{0:0123456789abcdef:'.str_repeat('a', 32).',2:fedcba9876543210:r-'.str_repeat('b', 32).'}']))->toBe(1)
        // A batch done: its count of texts and model, and each span by text, offsets, label, source and score.
        ->and(attempt('insert into import_rows (workspace_id, import_id, line_number, mask_jobs) values (?, ?, 10, ?)', [$this->idA, $import, '{1:0123456789abcdef:done:2:Xenova/bert-base-NER:int8+Xenova/bert-base-NER-uncased:int8,1:0123456789abcdef:0:0:12:PER:model:PER:0.97,1:0123456789abcdef:1:4:20:EMAIL:rule:email:1.0e-5}']))->toBe(1);
});

it('gives the design\'s tables the types it names', function () {
    $type = fn (string $table, string $column): ?string => DB::scalar('select format_type(atttypid, atttypmod) from pg_attribute where attrelid = ?::regclass and attname = ? and not attisdropped', [$table, $column]);
    $columns = fn (string $table): array => array_column(DB::select('select attname from pg_attribute where attrelid = ?::regclass and attnum > 0 and not attisdropped order by attnum', [$table]), 'attname');

    expect($type('embeddings', 'embedding'))->toBe('vector(384)')
        ->and($type('themes', 'centre'))->toBe('vector(384)')
        ->and($type('comments', 'search_vector'))->toBe('tsvector')
        // Neither table has a column that could hold a comment: ids, numbers, short codes and a hash.
        ->and($columns('audit_log'))->toBe(['id', 'workspace_id', 'user_id', 'action', 'subject_type', 'subject_id', 'created_at'])
        ->and($columns('import_rows'))->toBe(['id', 'workspace_id', 'import_id', 'line_number', 'dedup_key', 'status', 'reason', 'mask_faults', 'mask_fault_at', 'mask_attempts', 'mask_jobs', 'mask_retry_from', 'mask_skipped']);

    foreach (['audit_log', 'import_rows'] as $table) {
        $wide = DB::select("select attname from pg_attribute where attrelid = ?::regclass and attnum > 0 and not attisdropped and format_type(atttypid, atttypmod) in ('text', 'character varying', 'json', 'jsonb')", [$table]);

        expect($wide)->toBe([], "{$table} has a column without a length");
    }
});

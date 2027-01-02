<?php

use App\Enums\Role;
use App\Models\User;
use App\Models\Workspace;
use App\Search\CommentCorpus;
use App\Services\ApiTokens;
use App\Support\Secret;
use App\Support\WorkspaceContext;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/*
 * Every migration up, every migration down, and up again, in a schema of its own so the tables
 * the other tests use stay as they are. The schema must be empty in between and the same at
 * both ends: tables, columns, indexes, constraints, policies, functions and grants.
 */

const ROUND_TRIP_SCHEMA = 'migration_round_trip';

const SEARCH_MIGRATION = 'database/migrations/2026_12_08_000002_search_comments_through_the_retrieval_package.php';

const MASKING_MIGRATION = 'database/migrations/2026_12_09_000000_prepare_tables_for_masking.php';

const DEMO_MARKER_MIGRATION = 'database/migrations/2026_12_09_000001_add_demo_marker_to_workspaces.php';

const EMBEDDING_MIGRATION = 'database/migrations/2026_12_10_000000_prepare_tables_for_embedding.php';

const COMMENT_VECTORS_MIGRATION = 'database/migrations/2027_01_05_000000_create_comment_vectors_view.php';

const SHARED_JOBS_MIGRATION = 'database/migrations/2026_12_22_000000_let_masking_jobs_carry_several_rows.php';

/**
 * Everything the migrations made in the schema, as text that can be compared.
 *
 * @return array<string, list<string>>
 */
function schemaSnapshot(): array
{
    $list = fn (string $sql): array => array_column(DB::connection('round_trip')->select($sql, [ROUND_TRIP_SCHEMA]), 'line');

    return [
        'columns' => $list(<<<'SQL'
            select c.relname || '.' || a.attname || ' ' || format_type(a.atttypid, a.atttypmod)
                || case when a.attnotnull then ' not null' else '' end
                || coalesce(' default ' || pg_get_expr(d.adbin, d.adrelid), '') as line
            from pg_class c
            join pg_attribute a on a.attrelid = c.oid and a.attnum > 0 and not a.attisdropped
            left join pg_attrdef d on d.adrelid = c.oid and d.adnum = a.attnum
            where c.relkind = 'r' and c.relnamespace = ?::regnamespace and c.relname <> 'migrations'
            order by c.relname, a.attnum
            SQL),
        'row security' => $list(<<<'SQL'
            select c.relname || ' enabled=' || c.relrowsecurity || ' forced=' || c.relforcerowsecurity as line
            from pg_class c
            where c.relkind = 'r' and c.relnamespace = ?::regnamespace and c.relname <> 'migrations'
            order by c.relname
            SQL),
        'indexes' => $list("select indexdef as line from pg_indexes where schemaname = ? and tablename <> 'migrations' order by indexname"),
        'constraints' => $list(<<<'SQL'
            select c.conrelid::regclass || ' ' || c.conname || ' ' || pg_get_constraintdef(c.oid) as line
            from pg_constraint c
            where c.connamespace = ?::regnamespace and c.conrelid::regclass::text not like '%migrations'
            order by c.conrelid::regclass::text, c.conname
            SQL),
        'policies' => $list(<<<'SQL'
            select tablename || ' ' || policyname || ' ' || cmd || ' ' || roles::text || ' using ' || coalesce(qual, '-') || ' check ' || coalesce(with_check, '-') as line
            from pg_policies where schemaname = ?
            order by tablename, policyname
            SQL),
        'functions' => $list("select pg_get_functiondef(p.oid) || coalesce(p.proacl::text, '') as line from pg_proc p where p.pronamespace = ?::regnamespace order by p.proname"),
        'grants' => $list(<<<'SQL'
            select table_name || ' ' || grantee || ' ' || string_agg(privilege_type, ',' order by privilege_type) as line
            from information_schema.role_table_grants
            where table_schema = ? and table_name <> 'migrations'
            group by table_name, grantee
            order by table_name, grantee
            SQL),
        'default privileges' => $list("select d.defaclobjtype::text || ' ' || d.defaclacl::text as line from pg_default_acl d where d.defaclnamespace = ?::regnamespace order by d.defaclobjtype"),
        // What the schema grants to anyone but its owner; with nobody granted this is empty, however the list is stored.
        'schema' => $list(<<<'SQL'
            select a.grantee::regrole::text || ' ' || a.privilege_type as line
            from pg_namespace n, aclexplode(n.nspacl) a
            where n.nspname = ? and a.grantee <> n.nspowner
            order by 1
            SQL),
    ];
}

beforeEach(function () {
    // The schema comes first on the path, so the migrations build there; the vector type is found in the one after it.
    config(['database.connections.round_trip' => ['search_path' => ROUND_TRIP_SCHEMA.',public'] + config('database.connections.migration')]);

    asOwner()->statement('drop schema if exists '.ROUND_TRIP_SCHEMA.'_checkpoints cascade');
    asOwner()->statement('drop schema if exists '.ROUND_TRIP_SCHEMA.' cascade');
    asOwner()->statement('create schema '.ROUND_TRIP_SCHEMA);
});

afterEach(function () {
    DB::disconnect('round_trip');
    // Another session's lock on the schema fails the teardown rather than holding it for ever.
    asOwner()->statement("set lock_timeout = '10s'");

    try {
        asOwner()->statement('drop schema if exists '.ROUND_TRIP_SCHEMA.'_checkpoints cascade');
        asOwner()->statement('drop schema if exists '.ROUND_TRIP_SCHEMA.' cascade');
    } finally {
        asOwner()->statement('reset lock_timeout');
    }
});

it('migrates up, down to empty and up again to the same schema', function () {
    $empty = array_fill_keys(['columns', 'row security', 'indexes', 'constraints', 'policies', 'functions', 'grants', 'default privileges'], []);
    // What the schema itself grants before any migration: down() must give exactly this back.
    $untouched = schemaSnapshot()['schema'];

    $this->artisan('migrate', ['--database' => 'round_trip'])->assertSuccessful();
    $first = schemaSnapshot();

    // The run really happened here, and not in the schema the other tests use.
    expect(count($first['row security']))->toBeGreaterThanOrEqual(20)
        ->and($first['policies'])->not->toBe([])
        // Five restricted lookups and five trigger or check functions.
        ->and($first['functions'])->toHaveCount(10)
        ->and(implode("\n", $first['functions']))->toContain('"'.ROUND_TRIP_SCHEMA.'".api_tokens', '"'.ROUND_TRIP_SCHEMA.'".agent_run_tokens')->not->toContain('public');

    $this->artisan('migrate:reset', ['--database' => 'round_trip'])->assertSuccessful();
    $between = schemaSnapshot();

    expect($between)->toBe($empty + ['schema' => $untouched])
        ->and($first['schema'])->not->toBe($untouched)
        ->and(DB::connection('round_trip')->scalar('select count(*) from migrations'))->toBe(0);

    $this->artisan('migrate', ['--database' => 'round_trip'])->assertSuccessful();

    expect(schemaSnapshot())->toBe($first);
});

it('says what is missing when the application role does not exist', function () {
    config(['database.connections.pgsql.username' => 'no_such_role_test']);

    expect(fn () => $this->artisan('migrate', ['--database' => 'round_trip'])->run())
        ->toThrow(RuntimeException::class, 'The database role [no_such_role_test] of DB_USERNAME does not exist');
});

it('refuses to give the owning role the application\'s place', function () {
    config(['database.connections.pgsql.username' => config('database.connections.migration.username')]);

    expect(fn () => $this->artisan('migrate', ['--database' => 'round_trip'])->run())
        ->toThrow(RuntimeException::class, 'The application needs a role of its own');
});

it('rolls the upload migration back while rows carry its newer reason codes, which then read as the general one', function () {
    $this->artisan('migrate', ['--database' => 'round_trip'])->assertSuccessful();
    $database = DB::connection('round_trip');

    // The owning role is bound by the forced policy too, so the rows are written inside a workspace.
    $database->select("select set_config('app.workspace_id', '7', false)");
    $database->insert("insert into workspaces (id, name, created_at, updated_at) values (7, 'W', now(), now())");
    $database->insert("insert into sources (workspace_id, name) values (7, 'S')");
    $database->insert('insert into imports (workspace_id, source_id, file_hash, status) values (7, (select id from sources), ?, ?)', [str_repeat('a', 64), 'failed']);

    foreach (['line_too_long', 'duplicate_column', 'missing_text'] as $line => $reason) {
        $database->insert("insert into import_rows (workspace_id, import_id, line_number, status, reason) values (7, (select id from imports), ?, 'quarantined', ?)", [$line + 1, $reason]);
    }

    $database->select("select set_config('app.workspace_id', '', false)");
    $reasons = function () use ($database): array {
        $database->select("select set_config('app.workspace_id', '7', false)");

        return array_column($database->select('select reason from import_rows order by line_number'), 'reason');
    };

    // That migration by its file, after the masking migration, which sets the list of reasons again.
    $this->artisan('migrate:rollback', ['--database' => 'round_trip', '--path' => MASKING_MIGRATION])->assertSuccessful();
    $this->artisan('migrate:rollback', ['--database' => 'round_trip', '--path' => 'database/migrations/2026_12_08_000000_extend_imports_for_uploads.php'])->assertSuccessful();

    // The rows are kept: a reason the older list does not have becomes the general one.
    expect($reasons())->toBe(['malformed_row', 'malformed_row', 'missing_text'])
        // The older list is back, and the policy is forced again after the one statement it was lifted for.
        ->and(fn () => $database->insert("insert into import_rows (workspace_id, import_id, line_number, status, reason) values (7, (select id from imports), 9, 'quarantined', 'line_too_long')"))
        ->toThrow(QueryException::class, 'import_rows_reason_check')
        ->and($database->scalar("select relforcerowsecurity from pg_class where oid = 'import_rows'::regclass"))->toBeTrue();

    $this->artisan('migrate', ['--database' => 'round_trip'])->assertSuccessful();
    expect($reasons())->toBe(['malformed_row', 'malformed_row', 'missing_text']);
});

it('rolls the masking migration back while rows carry its reason codes, which then read as the general one', function () {
    $this->artisan('migrate', ['--database' => 'round_trip'])->assertSuccessful();
    $database = DB::connection('round_trip');

    $database->select("select set_config('app.workspace_id', '7', false)");
    $database->insert("insert into workspaces (id, name, created_at, updated_at) values (7, 'W', now(), now())");
    $database->insert("insert into sources (workspace_id, name) values (7, 'S')");
    $database->insert('insert into imports (workspace_id, source_id, file_hash, status) values (7, (select id from sources), ?, ?)', [str_repeat('a', 64), 'finished']);

    foreach (['mask_failed', 'mask_timed_out', 'mask_refused', 'mask_invalid_answer', 'mask_grapheme_too_long', 'line_too_long'] as $line => $reason) {
        $database->insert("insert into import_rows (workspace_id, import_id, line_number, status, reason) values (7, (select id from imports), ?, 'quarantined', ?)", [$line + 1, $reason]);
    }

    $this->artisan('migrate:rollback', ['--database' => 'round_trip', '--path' => MASKING_MIGRATION])->assertSuccessful();

    expect(array_column($database->select('select reason from import_rows order by line_number'), 'reason'))
        ->toBe(['malformed_row', 'malformed_row', 'malformed_row', 'malformed_row', 'malformed_row', 'line_too_long'])
        ->and(fn () => $database->insert("insert into import_rows (workspace_id, import_id, line_number, status, reason) values (7, (select id from imports), 9, 'quarantined', 'mask_failed')"))
        ->toThrow(QueryException::class, 'import_rows_reason_check')
        ->and($database->scalar("select relforcerowsecurity from pg_class where oid = 'import_rows'::regclass"))->toBeTrue()
        ->and($database->scalar("select count(*) from pg_constraint where conrelid = 'mask_spans'::regclass and conname in ('mask_spans_label_check', 'mask_spans_rule_check')"))->toBe(0);
});

it('fills the search vector of comments stored while the trigger was away, in every workspace, when it comes back', function () {
    $this->artisan('migrate', ['--database' => 'round_trip'])->assertSuccessful();
    $this->artisan('migrate:rollback', ['--database' => 'round_trip', '--path' => SEARCH_MIGRATION])->assertSuccessful();
    $database = DB::connection('round_trip');

    // Without the trigger a comment is stored with no vector: listed, but no search would find it.
    foreach ([7 => 'Umbrella broke at once.', 8 => 'Parcel came late.'] as $workspace => $text) {
        $database->select("select set_config('app.workspace_id', ?, false)", [(string) $workspace]);
        $database->insert("insert into workspaces (id, name, created_at, updated_at) values (?, 'W', now(), now())", [$workspace]);
        $database->insert("insert into sources (workspace_id, name) values (?, 'S')", [$workspace]);
        $database->insert('insert into comments (workspace_id, source_id, masked_text, dedup_key) values (?, (select id from sources), ?, ?)', [$workspace, $text, str_repeat('a', 64)]);
    }
    $vectors = function () use ($database): array {
        $found = [];
        foreach ([7, 8] as $workspace) {
            $database->select("select set_config('app.workspace_id', ?, false)", [(string) $workspace]);
            $found[$workspace] = $database->scalar('select search_vector::text from comments');
        }
        $database->select("select set_config('app.workspace_id', '', false)");

        return $found;
    };
    expect($vectors())->toBe([7 => null, 8 => null]);

    $this->artisan('migrate', ['--database' => 'round_trip'])->assertSuccessful();

    $filled = $vectors();
    expect($filled[7])->toContain("'umbrella'")
        ->and($filled[8])->toContain("'parcel'")
        // The policy of the workspaces is forced again after the one statement it was lifted for.
        ->and($database->scalar("select relforcerowsecurity from pg_class where oid = 'workspaces'::regclass"))->toBeTrue();
});

it('runs the masking migration after the comment search view exists, and rolls it back with the view in place', function () {
    $files = array_map(fn (string $file): string => 'database/migrations/'.basename($file), glob(database_path('migrations/*.php')));
    sort($files, SORT_STRING);
    // The masking migration comes straight after the search migration, so a database migrated up to there runs it next.
    $at = array_search(MASKING_MIGRATION, $files, true);
    expect($at)->toBeInt();
    $earlier = array_slice($files, 0, (int) $at);
    expect(end($earlier))->toBe(SEARCH_MIGRATION);

    $database = DB::connection('round_trip');
    $ran = fn (): array => array_column($database->select('select migration from migrations order by id'), 'migration');
    $maskingColumn = fn (): int => (int) $database->scalar("select count(*) from information_schema.columns where table_schema = ? and table_name = 'import_rows' and column_name = 'mask_jobs'", [ROUND_TRIP_SCHEMA]);
    $view = fn (): ?string => $database->scalar('select pg_get_viewdef(to_regclass(?), true)', [ROUND_TRIP_SCHEMA.'.'.CommentCorpus::VIEW]);
    $listed = function () use ($database): array {
        $database->select("select set_config('app.workspace_id', '7', false)");

        return array_map(fn (object $row): array => [(int) $row->id, (int) $row->import_id], $database->select('select id, '.CommentCorpus::IMPORT_COLUMN.' as import_id from '.CommentCorpus::VIEW.' order by id'));
    };

    $this->artisan('migrate', ['--database' => 'round_trip', '--path' => $earlier])->assertSuccessful();
    expect($ran())->toBe(array_map(fn (string $file): string => basename($file, '.php'), $earlier))
        ->and($maskingColumn())->toBe(0);

    // A stored comment the view lists with its import, before and after the masking migration.
    $database->select("select set_config('app.workspace_id', '7', false)");
    $database->insert("insert into workspaces (id, name, created_at, updated_at) values (7, 'W', now(), now())");
    $database->insert("insert into sources (workspace_id, name) values (7, 'S')");
    $import = $database->table('imports')->insertGetId(['workspace_id' => 7, 'source_id' => $database->scalar('select id from sources'), 'file_hash' => str_repeat('a', 64), 'status' => 'finished']);
    $database->insert("insert into import_rows (workspace_id, import_id, line_number, status, dedup_key) values (7, ?, 1, 'stored', ?)", [$import, str_repeat('b', 64)]);
    $comment = $database->table('comments')->insertGetId(['workspace_id' => 7, 'source_id' => $database->scalar('select id from sources'), 'masked_text' => 'Late again.', 'dedup_key' => str_repeat('b', 64)]);
    // A span stored before masking, placed in the masked text as the comment API read it then.
    $database->insert("insert into mask_spans (workspace_id, comment_id, start_offset, end_offset, label, rule) values (7, ?, 5, 10, 'WORD', 'test')", [$comment]);
    $spanColumns = fn (): array => array_column($database->select("select column_name from information_schema.columns where table_schema = ? and table_name = 'mask_spans' and column_name like any (array['%_offset', 'original_%', 'masked_%']) order by ordinal_position", [ROUND_TRIP_SCHEMA]), 'column_name');
    $definition = $view();
    expect($definition)->not->toBeNull()
        ->and($listed())->toBe([[$comment, $import]]);

    $this->artisan('migrate', ['--database' => 'round_trip', '--path' => MASKING_MIGRATION])->assertSuccessful();
    $names = $ran();
    expect(end($names))->toBe(basename(MASKING_MIGRATION, '.php'))
        ->and($maskingColumn())->toBe(1)
        ->and($view())->toBe($definition)
        ->and($listed())->toBe([[$comment, $import]])
        ->and($spanColumns())->toBe(['original_start', 'original_end', 'masked_start', 'masked_end'])
        // The span keeps its place in the masked text, which the API now reads from the masked pair.
        ->and(array_map(fn (object $row): array => (array) $row, $database->select('select original_start, original_end, masked_start, masked_end from mask_spans')))
        ->toBe([['original_start' => 5, 'original_end' => 10, 'masked_start' => 5, 'masked_end' => 10]]);

    // Each pair by constraint: start not after end, nothing negative.
    foreach ([[0, 1, 2, 1, 'mask_spans_masked_check'], [0, 1, -1, 1, 'mask_spans_masked_check'], [2, 1, 0, 1, 'mask_spans_original_check'], [-1, 1, 0, 1, 'mask_spans_original_check']] as [$originalStart, $originalEnd, $maskedStart, $maskedEnd, $refusal]) {
        expect(fn () => $database->transaction(fn () => $database->insert("insert into mask_spans (workspace_id, comment_id, original_start, original_end, masked_start, masked_end, label, rule) values (7, ?, ?, ?, ?, ?, 'WORD', 'test')", [$comment, $originalStart, $originalEnd, $maskedStart, $maskedEnd])))
            ->toThrow(QueryException::class, $refusal);
    }

    // Each masked column refuses a null on its own, by the database's not-null rule.
    foreach ([[null, 1, 'masked_start'], [0, null, 'masked_end']] as [$maskedStart, $maskedEnd, $column]) {
        $refused = null;
        try {
            $database->transaction(fn () => $database->insert("insert into mask_spans (workspace_id, comment_id, original_start, original_end, masked_start, masked_end, label, rule) values (7, ?, 0, 1, ?, ?, 'WORD', 'test')", [$comment, $maskedStart, $maskedEnd]));
        } catch (QueryException $refusal) {
            $refused = $refusal;
        }
        expect($refused)->toBeInstanceOf(QueryException::class)
            ->and($refused?->getCode())->toBe('23502')
            ->and($refused?->getMessage())->toContain("\"{$column}\"");
    }

    // Pairs that differ, so only the rollback's copy of the masked pair restores these.
    $database->update('update mask_spans set original_start = 1, original_end = 3');
    expect(array_map(fn (object $row): array => (array) $row, $database->select('select original_start, original_end, masked_start, masked_end from mask_spans')))
        ->toBe([['original_start' => 1, 'original_end' => 3, 'masked_start' => 5, 'masked_end' => 10]]);
    // No workspace on the session, so the rollback must reach every row on its own.
    $database->select("select set_config('app.workspace_id', '', false)");

    $this->artisan('migrate:rollback', ['--database' => 'round_trip', '--path' => MASKING_MIGRATION])->assertSuccessful();
    expect($ran())->not->toContain(basename(MASKING_MIGRATION, '.php'))
        ->toContain(basename(SEARCH_MIGRATION, '.php'))
        ->and($maskingColumn())->toBe(0)
        ->and($view())->toBe($definition)
        ->and($listed())->toBe([[$comment, $import]])
        ->and($spanColumns())->toBe(['start_offset', 'end_offset'])
        ->and(array_map(fn (object $row): array => (array) $row, $database->select('select start_offset, end_offset from mask_spans')))
        ->toBe([['start_offset' => 5, 'end_offset' => 10]]);
});

it('rolls the demo marker migration back on its own, keeping every workspace and source, and runs it again', function () {
    $this->artisan('migrate', ['--database' => 'round_trip'])->assertSuccessful();
    $database = DB::connection('round_trip');
    $markers = fn (): array => array_column($database->select("select table_name || '.' || column_name as line from information_schema.columns where table_schema = ? and column_name = 'demo' order by table_name", [ROUND_TRIP_SCHEMA]), 'line');
    $kept = function () use ($database): array {
        $database->select("select set_config('app.workspace_id', '7', false)");

        return [$database->scalar('select name from workspaces where id = 7'), $database->scalar('select name from sources where workspace_id = 7')];
    };

    $database->select("select set_config('app.workspace_id', '7', false)");
    $database->insert("insert into workspaces (id, name, demo, created_at, updated_at) values (7, 'W', true, now(), now())");
    $database->insert("insert into sources (workspace_id, name, demo) values (7, 'S', true)");
    $database->select("select set_config('app.workspace_id', '', false)");

    expect($markers())->toBe(['sources.demo', 'workspaces.demo']);

    $this->artisan('migrate:rollback', ['--database' => 'round_trip', '--path' => DEMO_MARKER_MIGRATION])->assertSuccessful();

    expect($markers())->toBe([])
        ->and($kept())->toBe(['W', 'S'])
        ->and(array_column($database->select('select migration from migrations'), 'migration'))->not->toContain(basename(DEMO_MARKER_MIGRATION, '.php'));

    $this->artisan('migrate', ['--database' => 'round_trip', '--path' => DEMO_MARKER_MIGRATION])->assertSuccessful();

    expect($markers())->toBe(['sources.demo', 'workspaces.demo'])
        ->and($kept())->toBe(['W', 'S']);
});

it('rolls the migration for jobs of several rows back on its own, emptying only the rows that hold a job or a mark of the newer shape', function () {
    $this->artisan('migrate', ['--database' => 'round_trip'])->assertSuccessful();
    $database = DB::connection('round_trip');
    $flight = '0:'.str_repeat('a', 16).':'.str_repeat('b', 32).':3:6:9';
    $done = '0:'.str_repeat('c', 16).':done:1:stub-model';
    $insert = fn (int $line, string $saved) => $database->insert("insert into import_rows (workspace_id, import_id, line_number, status, mask_jobs) values (7, (select id from imports), ?, 'pending', ?)", [$line, $saved]);
    $saved = function () use ($database): array {
        $database->select("select set_config('app.workspace_id', '7', false)");

        return array_column($database->select('select mask_jobs from import_rows order by line_number'), 'mask_jobs');
    };

    $database->select("select set_config('app.workspace_id', '7', false)");
    $database->insert("insert into workspaces (id, name, created_at, updated_at) values (7, 'W', now(), now())");
    $database->insert("insert into sources (workspace_id, name) values (7, 'S')");
    $database->insert('insert into imports (workspace_id, source_id, file_hash, status) values (7, (select id from sources), ?, ?)', [str_repeat('a', 64), 'parsed']);
    $insert(1, "{{$flight}}");
    $insert(2, "{{$done}}");
    // A row marked to send its texts alone, with and without an answer beside the mark.
    $insert(3, '{alone}');
    $insert(4, "{alone,{$done}}");
    // No workspace on the session, so the rollback must reach every row on its own.
    $database->select("select set_config('app.workspace_id', '', false)");

    $this->artisan('migrate:rollback', ['--database' => 'round_trip', '--path' => SHARED_JOBS_MIGRATION])->assertSuccessful();

    expect($saved())->toBe(['{}', "{{$done}}", '{}', '{}'])
        ->and(fn () => $database->transaction(fn () => $insert(5, "{{$flight}}")))->toThrow(QueryException::class, 'import_rows_mask_jobs_check')
        ->and(fn () => $database->transaction(fn () => $insert(5, '{alone}')))->toThrow(QueryException::class, 'import_rows_mask_jobs_check')
        ->and($database->scalar("select relforcerowsecurity from pg_class where oid = 'import_rows'::regclass"))->toBeTrue();

    $this->artisan('migrate', ['--database' => 'round_trip', '--path' => SHARED_JOBS_MIGRATION])->assertSuccessful();
    $database->select("select set_config('app.workspace_id', '7', false)");
    $insert(5, "{{$flight}}");
    $insert(6, "{alone,{$done}}");

    expect($saved())->toBe(['{}', "{{$done}}", '{}', '{}', "{{$flight}}", "{alone,{$done}}"])
        ->and(fn () => $database->transaction(fn () => $insert(7, '{0:'.str_repeat('a', 16).':Ada Lovelace}')))->toThrow(QueryException::class, 'import_rows_mask_jobs_check');
});

it('adds the check for jobs of several rows not valid, validates it outside any transaction, and gives the same definition after down and up again', function () {
    $connection = DB::connection('round_trip');
    // Another session's lock on the table fails the test rather than holding it for ever.
    $connection->statement("set lock_timeout = '10s'");
    $this->artisan('migrate', ['--database' => 'round_trip'])->assertSuccessful();
    $check = fn (): array => (array) $connection->selectOne("select convalidated as validated, pg_get_constraintdef(oid) as definition, current_setting('lock_timeout') as lock_timeout from pg_constraint where conrelid = 'import_rows'::regclass and conname = 'import_rows_mask_jobs_check'");
    $first = $check();

    $this->artisan('migrate:rollback', ['--database' => 'round_trip', '--path' => SHARED_JOBS_MIGRATION])->assertSuccessful();
    $earlier = $check();
    // Each statement on the check as it runs again, with the transaction depth then, and the check as the first step left it.
    $steps = [];
    $afterAdd = null;
    Event::listen(QueryExecuted::class, function (QueryExecuted $query) use ($check, &$steps, &$afterAdd): void {
        if ($query->connectionName === 'round_trip' && str_starts_with($query->sql, 'alter table import_rows') && str_contains($query->sql, 'import_rows_mask_jobs_check')) {
            $steps[] = [$query->connection->transactionLevel(), str_ends_with($query->sql, ' not valid') ? 'add not valid' : $query->sql];
            $afterAdd ??= $check();
        }
    });
    $this->artisan('migrate', ['--database' => 'round_trip', '--path' => SHARED_JOBS_MIGRATION])->assertSuccessful();

    expect((require base_path(SHARED_JOBS_MIGRATION))->withinTransaction)->toBeFalse()
        ->and($steps)->toBe([[1, 'add not valid'], [0, 'alter table import_rows validate constraint import_rows_mask_jobs_check']])
        ->and($afterAdd)->toBe(['validated' => false, 'definition' => $first['definition'].' NOT VALID', 'lock_timeout' => '10s'])
        ->and($first['validated'])->toBeTrue()
        ->and($first['definition'])->toBe('CHECK (import_rows_mask_jobs_valid(mask_jobs))')
        ->and($earlier['validated'])->toBeTrue()
        ->and($earlier['definition'])->not->toBe($first['definition'])
        ->and($check())->toBe($first);
});

it('rolls the embedding migration back with the vectors and runs it stored, keeping other runs, so a comment is pending again after', function () {
    $this->artisan('migrate', ['--database' => 'round_trip'])->assertSuccessful();
    $database = DB::connection('round_trip');
    $inside = fn () => $database->select("select set_config('app.workspace_id', '7', false)");

    $inside();
    $database->insert("insert into workspaces (id, name, created_at, updated_at) values (7, 'W', now(), now())");
    $database->insert("insert into sources (workspace_id, name) values (7, 'S')");
    $database->insert('insert into comments (workspace_id, source_id, masked_text, dedup_key) values (7, (select id from sources), ?, ?)', ['First sentence. Second sentence. Third.', str_repeat('a', 64)]);
    $database->insert("insert into models (task, name, revision, file_hash, created_at, updated_at) values ('embed', 'm', 'r', 'h', now(), now())");
    $database->update('update workspaces set embedding_model_id = (select id from models) where id = 7');

    // A comment cut into three windows, all stored, and the run that stored them beside a run of another kind.
    foreach ([2, 1, 0] as $ordinal) {
        $database->insert('insert into embeddings (workspace_id, comment_id, window_ordinal, window_chars, model_id, embedding) values (7, (select id from comments), ?, 20, (select id from models), array_fill(0.5, array[384])::vector)', [$ordinal]);
    }

    $database->insert("insert into analysis_runs (workspace_id, kind, status, counts, reason, created_at, updated_at) values (7, 'embed', 'paused', '{\"batches\": 1}', 'bridge_busy', now(), now())");
    $database->insert("insert into analysis_runs (workspace_id, kind, status, created_at, updated_at) values (7, 'themes', 'done', now(), now())");
    $database->select("select set_config('app.workspace_id', '', false)");

    $pending = function () use ($database, $inside): array {
        $inside();

        return array_column($database->select('select c.id from comments c where not exists (select 1 from embeddings e where e.comment_id = c.id and e.window_ordinal = 0) order by c.id'), 'id');
    };
    $counts = function () use ($database, $inside): array {
        $inside();

        return [$database->scalar('select count(*) from embeddings'), array_column($database->select('select kind from analysis_runs order by id'), 'kind'), $database->scalar('select count(*) from comments')];
    };

    expect($pending())->toBe([])
        ->and($counts())->toBe([3, ['embed', 'themes'], 1]);

    expect($database->scalar('select count(*) from comment_vectors'))->toBe(3);
    $this->artisan('migrate:rollback', ['--database' => 'round_trip', '--path' => COMMENT_VECTORS_MIGRATION])->assertSuccessful();
    expect($database->scalar("select to_regclass('migration_round_trip.comment_vectors')"))->toBeNull();
    $this->artisan('migrate:rollback', ['--database' => 'round_trip', '--path' => EMBEDDING_MIGRATION])->assertSuccessful();

    // The vectors and the stage's run are gone; the comment and the other run stay, and the policies are forced again.
    expect($counts())->toBe([0, ['themes'], 1])
        ->and($database->scalar("select bool_and(relforcerowsecurity) from pg_class where oid in ('embeddings'::regclass, 'analysis_runs'::regclass)"))->toBeTrue();

    $this->artisan('migrate', ['--database' => 'round_trip', '--path' => EMBEDDING_MIGRATION])->assertSuccessful();
    $this->artisan('migrate', ['--database' => 'round_trip', '--path' => COMMENT_VECTORS_MIGRATION])->assertSuccessful();

    expect($pending())->toHaveCount(1)
        ->and($counts())->toBe([0, ['themes'], 1])
        ->and($database->scalar('select count(*) from comment_vectors'))->toBe(0);
});

it('rolls grouping back with a null distance under forced row security', function () {
    $options = ['--database' => 'round_trip'];
    $this->artisan('migrate', $options)->assertSuccessful();
    $database = DB::connection('round_trip');
    $database->select("select set_config('app.workspace_id', '7', false)");
    $database->insert("insert into workspaces (id, name, created_at, updated_at) values (7, 'W', now(), now())");
    $database->insert("insert into sources (workspace_id, name) values (7, 'S')");
    $database->insert("insert into comments (workspace_id, source_id, masked_text, dedup_key) values (7, (select id from sources), 'Box', 'one')");
    $database->insert("insert into segments (workspace_id, comment_id, ordinal, start_offset, end_offset, masked_text) values (7, (select id from comments), 0, 0, 3, 'Box')");
    $database->insert("insert into models (task, name, revision, file_hash) values ('embed', 'm', 'r', 'h')");
    $database->insert('insert into embeddings (workspace_id, segment_id, model_id, embedding) values (7, (select id from segments), (select id from models), array_fill(0.5, array[384])::vector)');
    $database->insert("insert into analysis_runs (workspace_id, kind, status) values (7, 'themes_group', 'succeeded'), (7, 'themes_assign', 'failed'), (7, 'embed', 'succeeded')");
    $database->insert("insert into themes (workspace_id, name, status, named_by, centre, centre_model_id, member_count, analysis_run_id)
        select 7, name, 'active', 'model', embedding, model_id, 1, (select id from analysis_runs where kind = 'themes_group')
        from embeddings cross join (values ('Kept'), ('Grouped')) as names(name)");
    $database->insert("insert into themes (workspace_id, name, status, named_by, centre, centre_model_id, member_count)
        select 7, 'Box', 'active', 'person', embedding, model_id, 1 from embeddings");
    $database->insert("insert into segments (workspace_id, comment_id, ordinal, start_offset, end_offset, masked_text)
        select 7, comment_id, n, 0, 3, 'Box' from segments cross join generate_series(1, 2) n");
    $database->insert('insert into embeddings (workspace_id, segment_id, model_id, embedding)
        select 7, s.id, e.model_id, e.embedding from segments s cross join embeddings e where s.ordinal > 0');
    $database->insert("insert into theme_assignments (workspace_id, theme_id, segment_id, analysis_run_id)
        select 7, t.id, s.id, r.id from themes t join segments s on s.ordinal = case t.name when 'Kept' then 0 when 'Grouped' then 1 else 2 end
        join analysis_runs r on r.kind = case when t.name = 'Kept' then 'embed' else 'themes_group' end");
    $database->select("select set_config('app.workspace_id', '', false)");
    $this->artisan('migrate:rollback', $options + ['--path' => 'database/migrations/2026_12_22_000000_prepare_tables_for_grouping.php'])->assertSuccessful();
    $database->select("select set_config('app.workspace_id', '7', false)");
    expect($database->scalar('select distance from theme_assignments'))->toEqual(0)
        ->and(array_column($database->select('select kind from analysis_runs'), 'kind'))->toBe(['embed']);
    $this->artisan('migrate', $options)->assertSuccessful();
    $database->select("select set_config('app.workspace_id', '7', false)");
    expect(array_column($database->select('select name from themes order by name'), 'name'))->toBe(['Box', 'Kept'])
        ->and($database->scalar("select centre is null and centre_model_id is null and member_count = 0 from themes where name = 'Box'"))->toBeTrue()
        ->and($database->scalar("select centre is not null and centre_model_id is not null and member_count = 1 from themes where name = 'Kept'"))->toBeTrue();
    foreach (['theme_assignments', 'analysis_runs', 'themes'] as $table) {
        expect($database->scalar('select relforcerowsecurity from pg_class where oid = ?::regclass', [$table]))->toBeTrue();
    }
});

it('keeps sentiment rows and forced policies across rollback and reapplication', function () {
    $path = 'database/migrations/2026_12_30_000000_prepare_tables_for_sentiment.php';
    $this->artisan('migrate', ['--database' => 'round_trip'])->assertSuccessful();
    $database = DB::connection('round_trip');
    $database->select("select set_config('app.workspace_id', '7', false)");
    $database->insert("insert into workspaces (id, name, created_at, updated_at) values (7, 'W', now(), now())");
    $database->insert("insert into sources (workspace_id, name) values (7, 'S')");
    $database->insert('insert into comments (workspace_id, source_id, masked_text, dedup_key) values (7, (select id from sources), ?, ?)', ['Good.', str_repeat('a', 64)]);
    $database->insert("insert into models (task, name, revision, file_hash, created_at, updated_at) values ('classify', 'm', 'r', 'h', now(), now())");
    $database->insert("insert into sentiments (workspace_id, comment_id, model_id, label, score) values (7, (select id from comments), (select id from models), 'positive', 0.875)");
    $this->artisan('migrate:rollback', ['--database' => 'round_trip', '--path' => $path])->assertSuccessful();
    expect($database->scalar('select score from sentiments'))->toBe(0.875);
    $this->artisan('migrate', ['--database' => 'round_trip', '--path' => $path])->assertSuccessful();
    expect($database->scalar('select label from sentiments'))->toBe('positive')
        ->and($database->scalar("select bool_and(relforcerowsecurity) from pg_class where oid in ('sentiments'::regclass, 'workspaces'::regclass)"))->toBeTrue();
});

it('rolls naming back with a named theme and its assignments in place', function () {
    $options = ['--database' => 'round_trip'];
    $path = 'database/migrations/2026_12_31_000000_name_and_edit_themes.php';
    $this->artisan('migrate', $options)->assertSuccessful();
    $database = DB::connection('round_trip');
    $database->select("select set_config('app.workspace_id', '7', false)");
    $database->insert("insert into workspaces (id, name) values (7, 'W')");
    $database->insert("insert into sources (workspace_id, name) values (7, 'S')");
    $database->insert("insert into comments (workspace_id, source_id, masked_text, dedup_key) values (7, (select id from sources), 'Box', 'one')");
    $database->insert("insert into segments (workspace_id, comment_id, ordinal, start_offset, end_offset, masked_text) values (7, (select id from comments), 0, 0, 3, 'Box')");
    $database->insert("insert into analysis_runs (workspace_id, kind, status) values (7, 'themes_name', 'succeeded')");
    $database->insert("insert into themes (workspace_id, name, status, named_by, model_named) values (7, 'Parcel', 'active', 'model', true)");
    $database->insert('insert into theme_assignments (workspace_id, theme_id, segment_id, analysis_run_id) select 7, t.id, s.id, r.id from themes t, segments s, analysis_runs r');
    $database->update('update themes set departed_source_ids = jsonb_build_array((select id from sources))');
    $database->insert('insert into theme_exemplars (workspace_id, theme_id, segment_id) select workspace_id, theme_id, segment_id from theme_assignments');
    $this->artisan('migrate:rollback', $options + ['--path' => $path])->assertSuccessful();
    expect($database->scalar('select name from themes'))->toBe('Parcel')
        ->and($database->scalar('select count(*) from theme_assignments'))->toBe(1)
        ->and($database->scalar("select to_regclass('migration_round_trip.theme_exemplars')"))->toBeNull();
    $this->artisan('migrate', $options)->assertSuccessful();
    expect($database->scalar('select version from themes'))->toBe(1)
        ->and($database->scalar('select departed_source_ids from themes'))->toBe('[]')
        ->and($database->scalar("select relforcerowsecurity from pg_class where oid = 'theme_exemplars'::regclass"))->toBeTrue();
});

it('rolls trend settings back with alert snapshots in place', function () {
    $options = ['--database' => 'round_trip'];
    $path = 'database/migrations/2027_01_01_000000_set_trend_rules.php';
    $this->artisan('migrate', $options)->assertSuccessful();
    $database = DB::connection('round_trip');
    $database->select("select set_config('app.workspace_id', '7', false)");
    $database->insert("insert into workspaces (id, name) values (7, 'W')");
    $database->insert("insert into themes (workspace_id, name, status, named_by) values (7, 'Parcel', 'active', 'person')");
    $database->insert("insert into alerts (workspace_id, theme_id, week_start, figures) select 7, id, '2027-01-04', '{\"mentions\":20}' from themes");
    $this->artisan('migrate:rollback', $options + ['--path' => $path])->assertSuccessful();
    expect($database->scalar("select figures->>'mentions' from alerts"))->toBe('20');
    $this->artisan('migrate', $options)->assertSuccessful();
    expect($database->scalar('select trend_minimum from workspaces'))->toBe(20)
        ->and($database->scalar("select figures->>'mentions' from alerts"))->toBe('20')
        ->and($database->scalar("select relforcerowsecurity from pg_class where oid = 'alerts'::regclass"))->toBeTrue();
    expect(fn () => $database->insert('insert into alerts (workspace_id, theme_id, week_start, figures) select workspace_id, theme_id, week_start, figures from alerts'))->toThrow(QueryException::class);
});

it('rolls cancellation back to a final failure under forced row security', function () {
    $options = ['--database' => 'round_trip'];
    $path = 'database/migrations/2027_01_04_000000_track_investigation_sources.php';
    $this->artisan('migrate', $options)->assertSuccessful();
    $database = DB::connection('round_trip');
    $database->select("select set_config('app.workspace_id', '7', false)");
    $database->insert("insert into workspaces (id, name) values (7, 'W')");
    $database->insert("insert into users (id, name, email, password) values (8, 'User', 'u@example.test', 'unused')");
    $database->insert("insert into themes (workspace_id, name, status, named_by) values (7, 'Parcel', 'active', 'person')");
    $database->insert("insert into agent_runs (workspace_id, theme_id, started_by, status) select 7, id, 8, 'cancelled' from themes");
    $database->select("select set_config('app.workspace_id', '', false)");
    $this->artisan('migrate:rollback', $options + ['--path' => $path])->assertSuccessful();
    $database->select("select set_config('app.workspace_id', '7', false)");
    expect($database->scalar('select status from agent_runs'))->toBe('failed')
        ->and($database->scalar('select reason from agent_runs'))->toBe('source_deleted');
    $database->insert("insert into drafts (workspace_id, agent_run_id, type, text, status, reviewer_id, updated_at) select 7, id, 'help_article', 'T', 'approved', 8, '2026-12-01 10:00:00' from agent_runs");
    $database->select("select set_config('app.workspace_id', '', false)");
    $this->artisan('migrate', $options)->assertSuccessful();
    $database->select("select set_config('app.workspace_id', '7', false)");
    expect($database->scalar('select reviewed_at from drafts'))->toBe('2026-12-01 10:00:00');
    expect($database->scalar("select bool_and(relforcerowsecurity) from pg_class where oid in ('agent_runs'::regclass, 'drafts'::regclass, 'agent_run_sources'::regclass)"))->toBeTrue();
    expect($database->scalar(<<<'SQL'
        select count(*) from pg_constraint where conrelid = 'agent_run_sources'::regclass
            and confrelid in ('agent_runs'::regclass, 'sources'::regclass)
            and array_length(conkey, 1) = 2 and confdeltype = 'c'
        SQL))->toBe(2);
});

it('restores question outcomes across workspaces when migrated again', function () {
    $options = ['--database' => 'round_trip'];
    $path = 'database/migrations/2027_01_06_000000_record_ask_outcomes.php';
    $this->artisan('migrate', $options)->assertSuccessful();
    $database = DB::connection('round_trip');
    foreach ([7 => 'Late', 8 => null] as $id => $answer) {
        $database->select("select set_config('app.workspace_id', ?, false)", [(string) $id]);
        $database->insert("insert into workspaces (id, name) values (?, 'W')", [$id]);
        $database->insert("insert into questions (workspace_id, masked_question, retrieval_mode, outcome, answer)
            values (?, 'When?', 'keyword', ?, ?)", [$id, $answer === null ? 'nothing_found' : 'answered', $answer]);
    }
    $database->select("select set_config('app.workspace_id', '', false)");
    $this->artisan('migrate:rollback', $options + ['--path' => $path])->assertSuccessful();
    expect($database->getSchemaBuilder()->hasColumn('questions', 'outcome'))->toBeFalse();
    $this->artisan('migrate', $options)->assertSuccessful();
    expect($database->scalar("select relforcerowsecurity from pg_class where oid = 'questions'::regclass"))->toBeTrue()
        ->and($database->scalar("select attnotnull from pg_attribute where attrelid = 'questions'::regclass and attname = 'outcome'"))->toBeTrue();
    foreach ([7 => 'answered', 8 => 'no_claims'] as $id => $outcome) {
        $database->select("select set_config('app.workspace_id', ?, false)", [(string) $id]);
        expect($database->scalar('select outcome from questions'))->toBe($outcome);
    }
});

it('restores retention as off on a populated workspace and indexes the deletion lookups', function () {
    $options = ['--database' => 'round_trip'];
    $path = 'database/migrations/2027_01_09_000000_comment_retention.php';
    $this->artisan('migrate', $options)->assertSuccessful();
    $database = DB::connection('round_trip');
    $database->select("select set_config('app.workspace_id', '7', false)");
    $database->insert("insert into workspaces (id, name, retention_months) values (7, 'Shop', 12)");
    $database->insert("insert into sources (id, workspace_id, name) values (1, 7, 'Reviews')");
    $database->insert("insert into comments (workspace_id, source_id, masked_text, dedup_key) values (7, 1, 'Late', 'key')");
    $this->artisan('migrate:rollback', $options + ['--path' => $path])->assertSuccessful();
    expect($database->getSchemaBuilder()->hasColumn('workspaces', 'retention_months'))->toBeFalse();
    $database->insert("insert into themes (workspace_id, name, status, named_by, model_named) values (7, 'Old', 'active', 'model', true)");
    $database->insert("insert into users (id, name, email, password) values (8, 'User', 'u@example.test', 'unused')");
    $database->insert("insert into agent_runs (workspace_id, theme_id, started_by, status) select 7, id, 8, 'running' from themes");
    $this->artisan('migrate', $options)->assertSuccessful();
    expect($database->scalar('select tracks_theme_reads from agent_runs'))->toBeFalse()
        ->and($database->scalar('select naming_segment_ids from themes'))->toBeNull()
        ->and($database->scalar('select retention_months from workspaces'))->toBeNull()
        ->and($database->scalar('select masked_text from comments'))->toBe('Late');
    $indexes = $database->select('select indexname from pg_indexes where schemaname = current_schema()');
    expect(array_column($indexes, 'indexname'))->toContain('comments_by_age');
});

it('upgrades a live named token and session through the existing secret lookup', function () {
    $options = ['--database' => 'round_trip'];
    $path = 'database/migrations/2027_01_08_000000_add_api_token_abilities.php';
    $this->artisan('migrate', $options)->assertSuccessful();
    $this->artisan('migrate:rollback', $options + ['--path' => $path])->assertSuccessful();
    $database = DB::connection('round_trip');
    expect($database->getSchemaBuilder()->hasColumn('api_tokens', 'can_write'))->toBeFalse();

    DB::statement('set search_path to '.ROUND_TRIP_SCHEMA.', public');
    expect(DB::scalar('select current_schema()'))->toBe(ROUND_TRIP_SCHEMA);
    $workspace = Workspace::factory()->create();
    $user = User::factory()->create();
    joinWorkspace($workspace, $user, Role::Owner);
    $issue = function (string $name) use ($workspace, $user): string {
        $secret = Secret::generate(Secret::TOKEN);
        app(WorkspaceContext::class)->run($workspace->id, fn () => DB::table('api_tokens')->insert([
            'workspace_id' => $workspace->id, 'user_id' => $user->id, 'name' => $name,
            'prefix' => $secret['prefix'], 'token_hash' => $secret['hash'],
            'expires_at' => $name === 'sign-in' ? now()->addDay() : null,
        ]));

        return $secret['plainText'];
    };
    $existing = [$issue('Importer'), $issue('sign-in')];
    $tokens = app(ApiTokens::class);
    foreach ($existing as $plain) {
        expect($tokens->resolve($plain)?->getAttributes())->not->toHaveKey('can_write');
    }

    $this->artisan('migrate', $options)->assertSuccessful();
    expect($database->scalar("select attnotnull from pg_attribute where attrelid = 'api_tokens'::regclass and attname = 'can_write'"))->toBeTrue();
    $uri = "api/v1/workspaces/{$workspace->id}/sources";
    foreach ($existing as $index => $plain) {
        expect($tokens->resolve($plain)?->can_write)->toBeTrue();
        call($plain, 'POST', $uri, ['name' => 'Feed '.$index])->assertCreated();
    }

    // The release before this one can still sign somebody in while, or after, the schema moves on.
    $beside = $issue('sign-in');
    call($beside, 'POST', $uri, ['name' => 'Beside'])->assertCreated();
    call($beside, 'POST', 'api/v1/logout')->assertNoContent();

    // That release knows no abilities, so going back to it ends the tokens it would let write.
    $reader = tokenFor($workspace, $user)->plainText;
    call($reader, 'GET', $uri)->assertOk();
    $this->artisan('migrate:rollback', $options + ['--path' => $path])->assertSuccessful();
    expect($tokens->resolve($reader))->toBeNull()
        ->and($database->scalar("select relforcerowsecurity from pg_class where oid = 'api_tokens'::regclass"))->toBeTrue();
    call($existing[0], 'GET', $uri)->assertOk();

    $this->artisan('migrate', $options)->assertSuccessful();
    call($reader, 'GET', $uri)->assertUnauthorized();
    call($existing[0], 'POST', $uri, ['name' => 'Later'])->assertCreated();
});

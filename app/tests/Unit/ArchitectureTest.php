<?php

/*
 * Isolation is enforced twice, by the model layer and by the database's policies, and neither
 * is skipped because the other exists. A write that goes round the model (the query builder on
 * a table name, a raw statement, the bare query behind a relation or a model, a query with the
 * workspace scope taken off) is not confined by the first of the two. So such code is not
 * allowed under app/app, except in the few named places below, each of which says why it is safe.
 */

const WAYS_ROUND_THE_MODEL = [
    'DB::table(' => '/\bDB::table\s*\(/',
    'DB::statement(' => '/\bDB::(statement|unprepared|affectingStatement)\s*\(/',
    'DB::insert/update/delete(' => '/\bDB::(insert|update|delete)\s*\(/',
    'DB::connection(' => '/\bDB::connection\s*\(/',
    'a bare query (getQuery, toBase)' => '/->\s*(getQuery|toBase|getBaseQuery)\s*\(/',
    'the bare query property' => '/\$this->query\b/',
    'a scope taken off' => '/withoutGlobalScopes?\s*\(/',
    'newQueryWithoutScopes(' => '/newQueryWithoutScopes?\s*\(/',
];

// Match only the named expressions so a second call stays visible.
const ALLOWED_EXPRESSIONS = [
    // The lock keeps a workspace from appearing between the scratch check and the end of the transaction.
    'Console/Commands/EvaluationScratch.php' => [
        "DB::statement('lock table workspaces in share row exclusive mode nowait');",
    ],
    'Models/AgentRunToken.php' => [
        <<<'PHP'
return self::query()
            ->withoutGlobalScope(WorkspaceScope::class)
            ->fromRaw('app_run_token_by_secret(?, ?) as agent_run_tokens', [$prefix, $hash])
            ->first();
PHP,
    ],
    'Tools/Tool.php' => [
        "DB::statement('set transaction isolation level repeatable read'.(\$this === self::SearchComments ? '' : ', read only'));",
        'DB::statement("set local statement_timeout = {$timeout}");',
    ],
];

const ALLOWED_WAYS_ROUND = [
    // The builder itself: it is where the bare query is confined to the workspace.
    'Models/Builders/WorkspaceBuilder.php' => ['a bare query (getQuery, toBase)', 'the bare query property'],
    // Three reads that must run before, or across, a workspace; each reads a database function keyed on a secret or a person.
    'Models/ApiToken.php' => ['a scope taken off'],
    'Models/Invitation.php' => ['a scope taken off'],
    'Models/Membership.php' => ['a scope taken off'],
    // What the migrations call to put a table under row-level security: structure, never rows.
    'Support/RowSecurity.php' => ['DB::statement('],
    // Counts once through the model and once with a bare query, to show the database's policy on its own.
    'Jobs/ProbeWorkspace.php' => ['DB::table('],
    // Reads the retrieval package's search records, which have no model: by the workspace in the query and under their policy.
    'Comments/CommentSearch.php' => ['DB::table('],
    // Reads the queue's own jobs table, which has no model and holds no workspace rows, to see whether a job already waits.
    'Queue/WaitingJobs.php' => ['DB::connection('],
    // The same table, for the same reason.
    'Jobs/GroupWorkspaceJob.php' => ['DB::table('],
    'Jobs/NameWorkspaceJob.php' => ['DB::table('],
    // Pending and reserved queue rows are identified by their workspace payload.
    'Workspaces/WorkspaceErasure.php' => ['DB::table('],
    // Set-based updates of vectors the builder cannot write; each names the workspace on every table it reads or writes.
    'Themes/ThemeCentres.php' => ['DB::insert/update/delete('],
    // Reads the search records too, by the workspace in the query: the score of a question whose answer failed.
    'Console/Commands/EvaluationAnswerCommand.php' => ['DB::table('],
];

/**
 * @return array<string, string> relative path => contents
 */
function applicationSources(): array
{
    $root = dirname(__DIR__, 2).'/app';
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    $sources = [];

    foreach ($files as $file) {
        if ($file->getExtension() === 'php') {
            $sources[str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1))] = (string) file_get_contents($file->getPathname());
        }
    }

    ksort($sources);

    return $sources;
}

/**
 * @return list<string>
 */
function waysRoundIn(string $path, string $source): array
{
    $found = [];

    $source = str_replace(ALLOWED_EXPRESSIONS[$path] ?? [], '', $source);
    foreach (WAYS_ROUND_THE_MODEL as $name => $pattern) {
        if (preg_match($pattern, $source) === 1 && ! in_array($name, ALLOWED_WAYS_ROUND[$path] ?? [], true)) {
            $found[] = "{$path}: {$name}";
        }
    }

    return $found;
}

it('writes to workspace tables through the models only', function () {
    $sources = applicationSources();
    $found = [];

    foreach ($sources as $path => $source) {
        array_push($found, ...waysRoundIn($path, $source));
    }

    expect(count($sources))->toBeGreaterThan(20)
        ->and($found)->toBe([], 'code under app/app goes round the model; use the model, or add a named exception with its reason');
});

it('keeps the allow list to files that exist and still need it', function () {
    $sources = applicationSources();

    foreach (ALLOWED_EXPRESSIONS as $path => $expressions) {
        foreach ($expressions as $expression) {
            expect(substr_count($sources[$path], $expression))->toBe(1, "{$path} needs exactly one: {$expression}");
        }
    }

    foreach (ALLOWED_WAYS_ROUND as $path => $names) {
        expect($sources)->toHaveKey($path);

        foreach ($names as $name) {
            expect(preg_match(WAYS_ROUND_THE_MODEL[$name], $sources[$path]))->toBe(1, "{$path} no longer needs: {$name}");
        }
    }
});

it('still catches a second bypass beside an allowed expression', function (string $path, string $code, string $expected) {
    $source = applicationSources()[$path];
    expect(waysRoundIn($path, $source.PHP_EOL.$code))->toBe(["{$path}: {$expected}"]);
})->with([
    ['Models/AgentRunToken.php', 'self::withoutGlobalScopes()->delete();', 'a scope taken off'],
    ['Tools/Tool.php', 'DB::unprepared($sql);', 'DB::statement('],
]);

it('would catch each way round the model', function (string $code, string $expected) {
    expect(waysRoundIn('Http/Controllers/Example.php', "<?php\n".$code))->toBe(["Http/Controllers/Example.php: {$expected}"]);
})->with([
    ['DB::table(\'memberships\')->where(\'id\', 1)->delete();', 'DB::table('],
    ['DB::statement(\'delete from api_tokens\');', 'DB::statement('],
    ['DB::unprepared($sql);', 'DB::statement('],
    ['DB::update(\'update memberships set role = ?\', [$role]);', 'DB::insert/update/delete('],
    ['DB::connection(\'other\')->table(\'invitations\')->truncate();', 'DB::connection('],
    ['$user->memberships()->getQuery()->update([\'role\' => \'owner\']);', 'a bare query (getQuery, toBase)'],
    ['Membership::query()->toBase()->delete();', 'a bare query (getQuery, toBase)'],
    ['ApiToken::withoutGlobalScopes()->delete();', 'a scope taken off'],
    ['ApiToken::query()->withoutGlobalScope(WorkspaceScope::class)->update($values);', 'a scope taken off'],
    ['$token->newQueryWithoutScopes()->delete();', 'newQueryWithoutScopes('],
]);

<?php

use App\Enums\Role;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/*
 * A search with label filters reads the ids of the labelled comments first, then searches among
 * them. A second connection changes a labelled comment in between and commits. Both reads must
 * come from one snapshot, so the search ranks the comments as they were when their ids were read.
 */

beforeEach(function () {
    $this->artisan('migrate', ['--database' => 'migration'])->assertSuccessful();

    config(['database.connections.second' => config('database.connections.pgsql')]);
    TestCase::assertTestDatabase(TestCase::connectedDatabase($this->app, 'second'));
    $this->other = DB::connection('second');
});

afterEach(function () {
    asOwner()->statement('truncate table retrieval_searches, users, workspaces restart identity cascade');
    DB::disconnect('second');
});

it('reads the labelled ids and runs the search in one repeatable-read snapshot', function () {
    $owner = actor(Role::Owner);
    $workspace = $owner->workspace;
    $source = sourceIn($workspace);
    $found = commentIn($workspace, $source, 'Umbrella broke.', [], ['labels' => ['product' => 'Bags']]);
    commentIn($workspace, $source, 'Rain.', [], ['labels' => ['product' => 'Bags']]);
    enterWorkspace($this->other, $workspace->id);

    $isolation = null;
    DB::listen(function (QueryExecuted $query) use (&$isolation, $found): void {
        if ($isolation !== null || $query->connectionName !== DB::getDefaultConnection() || ! str_contains($query->sql, 'labels @>')) {
            return;
        }
        $isolation = (string) DB::scalar("select current_setting('transaction_isolation')");
        // Committed between the two reads: a search on a later snapshot would no longer find the word.
        $this->other->update("update comments set masked_text = 'Rain again.' where id = ?", [$found->id]);
    });

    $answer = call($owner->token, 'GET', "api/v1/workspaces/{$workspace->id}/comments?q=umbrella&label[0][name]=product&label[0][value]=Bags")->assertOk();

    expect($isolation)->toBe('repeatable read')
        ->and($answer->json('meta.search.outcome'))->toBe('hits')
        ->and(array_column($answer->json('data'), 'id'))->toBe([$found->id]);
});

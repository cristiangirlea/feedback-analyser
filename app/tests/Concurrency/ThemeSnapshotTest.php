<?php

use App\Enums\Role;
use App\Themes\ThemeRequest;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

require_once __DIR__.'/../Support/themes.php';

it('reads the batch from one read-only snapshot while another connection deletes its vector', function (bool $recheck) {
    $this->artisan('migrate', ['--database' => 'migration'])->assertSuccessful();
    config(['database.connections.second' => config('database.connections.pgsql')]);
    TestCase::assertTestDatabase(TestCase::connectedDatabase($this->app, 'second'));
    $other = DB::connection('second');

    try {
        $workspace = actor()->workspace;
        $id = segmentIn($workspace, 'Parcel', axis(0));
        $model = embeddingModelOf($workspace);
        enterWorkspace($other, $workspace->id);
        $settings = null;
        DB::listen(function (QueryExecuted $query) use (&$settings, $other, $workspace, $id) {
            if ($settings !== null || $query->connectionName !== DB::getDefaultConnection() || ! str_contains($query->sql, 'from "segments"')) {
                return;
            }
            $settings = DB::selectOne("select current_setting('transaction_isolation') as isolation, current_setting('transaction_read_only') as readonly");
            $other->delete('delete from embeddings where workspace_id = ? and segment_id = ?', [$workspace->id, $id]);
        });

        inWorkspace($workspace, function () use ($model, $id, &$settings, $recheck) {
            $read = fn () => $recheck ? ThemeRequest::recheck('assign', $model, [$id], null) : ThemeRequest::next('assign', $model);
            $batch = $read();
            expect($settings->isolation)->toBe('repeatable read')
                ->and($settings->readonly)->toBe('on')
                ->and($batch?->segmentIds)->toBe([$id])
                ->and($read())->toBeNull()
                ->and(DB::transactionLevel())->toBe(0);
        });
    } finally {
        DB::disconnect('second');
        asOwner()->statement('truncate table users, workspaces, models restart identity cascade');
    }
    expect(asOwner()->table('models')->count())->toBe(0);
})->with(['next' => false, 'recheck' => true]);

it('reads the split preview and its members from one read-only snapshot', function () {
    $this->artisan('migrate', ['--database' => 'migration'])->assertSuccessful();
    config(['database.connections.second' => config('database.connections.pgsql')]);
    TestCase::assertTestDatabase(TestCase::connectedDatabase($this->app, 'second'));
    $other = DB::connection('second');

    try {
        $viewer = actor(Role::Viewer);
        $workspace = $viewer->workspace;
        $first = segmentIn($workspace, 'Parcel', axis(0));
        $second = segmentIn($workspace, 'Box', axis(1));
        $theme = themeFrom($workspace, [$first, $second]);
        enterWorkspace($other, $workspace->id);
        $settings = null;
        DB::listen(function (QueryExecuted $query) use (&$settings, $other, $workspace, $second) {
            if ($settings !== null || $query->connectionName !== DB::getDefaultConnection() || ! str_contains($query->sql, 'from "embeddings"')) {
                return;
            }
            $settings = DB::selectOne("select current_setting('transaction_isolation') as isolation, current_setting('transaction_read_only') as readonly");
            $other->delete('delete from embeddings where workspace_id = ? and segment_id = ?', [$workspace->id, $second]);
        });

        $url = themeUrl($viewer, $theme->id).'/split';
        $answer = call($viewer->token, 'GET', $url.'?group=2');
        expect($settings->isolation)->toBe('repeatable read')
            ->and($settings->readonly)->toBe('on');
        $answer->assertOk()->assertJsonPath('data.part_count', 2)
            ->assertJsonPath('data.groups.1.ids', [$second])
            ->assertJsonPath('data.groups.1.examples.0.id', $second)
            ->assertJsonPath('data.members.data.0.id', $second)
            ->assertJsonPath('data.members.meta.total', 1);
        call($viewer->token, 'GET', $url)->assertOk()->assertJsonPath('data.part_count', 0);
        expect(DB::transactionLevel())->toBe(0);
    } finally {
        DB::disconnect('second');
        asOwner()->statement('truncate table users, workspaces, models restart identity cascade');
    }
});

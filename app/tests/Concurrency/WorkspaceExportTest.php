<?php

use App\Support\WorkspaceContext;
use App\Workspaces\ExportSlot;
use Database\Factories\UserFactory;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Tests\TestCase;

require_once __DIR__.'/server.php';
require_once __DIR__.'/../Support/themes.php';
require_once __DIR__.'/../Support/export.php';

beforeEach(function () {
    $this->artisan('migrate', ['--database' => 'migration'])->assertSuccessful();
    Storage::fake('uploads');
    $this->owner = actor();
    $this->id = $this->owner->workspace->id;
    $this->uri = "/api/v1/workspaces/{$this->id}/export";
    $this->getExport = fn () => call($this->owner->token, 'GET', $this->uri);
});

afterEach(function () {
    DB::disconnect('second');
    asOwner()->statement('truncate users, workspaces, models, jobs restart identity cascade');
});

it('commits the actor before sending bytes and excludes a second export of just this workspace', function () {
    config(['database.connections.second' => config('database.connections.pgsql')]);
    TestCase::assertTestDatabase(TestCase::connectedDatabase($this->app, 'second'));
    $second = DB::connection('second');
    enterWorkspace($second, $this->id);
    $first = ($this->getExport)()->assertOk();
    $audit = $second->table('audit_log')->where('workspace_id', $this->id)->sole();
    expect([$audit->user_id, $audit->action, $audit->subject_type, $audit->subject_id])
        ->toBe([$this->owner->user->id, 'workspace.export_started', 'workspace', $this->id]);
    ($this->getExport)()->assertConflict();
    $other = actor();
    exportFiles(call($other->token, 'GET', "api/v1/workspaces/{$other->workspace->id}/export")->assertOk()->streamedContent());
    exportFiles($first->streamedContent());
    exportFiles(($this->getExport)()->assertOk()->streamedContent());
});

it('reads one snapshot without blocking an import, question or theme edit', function () {
    $workspace = $this->owner->workspace;
    $source = sourceIn($workspace);
    $theme = themeIn($workspace, axis(0));
    config(['database.connections.second' => config('database.connections.pgsql')]);
    TestCase::assertTestDatabase(TestCase::connectedDatabase($this->app, 'second'));
    $other = DB::connection('second');
    $other->statement("set lock_timeout = '500ms'");
    enterWorkspace($other, $this->id);
    $settings = null;
    DB::listen(function (QueryExecuted $query) use ($other, $source, $theme, &$settings) {
        if ($settings !== null || ! str_contains($query->sql, 'from "sources"')) {
            return;
        }
        $settings = DB::selectOne("select current_setting('transaction_isolation') as isolation, current_setting('transaction_read_only') as readonly");
        $other->transaction(function () use ($other, $source, $theme) {
            $other->table('workspaces')->where('id', $this->id)->lockForUpdate()->sole();
            $scope = ['workspace_id' => $this->id];
            $import = $other->table('imports')->insertGetId($scope + [
                'source_id' => $source->id, 'file_hash' => str_repeat('a', 64), 'status' => 'done',
            ]);
            $other->table('import_rows')->insert($scope + [
                'import_id' => $import, 'line_number' => 1, 'dedup_key' => str_repeat('b', 64), 'status' => 'stored',
            ]);
            $other->table('comments')->insert($scope + [
                'source_id' => $source->id, 'masked_text' => 'Later comment', 'dedup_key' => str_repeat('b', 64),
            ]);
            $other->table('questions')->insert($scope + [
                'masked_question' => 'Later question', 'retrieval_mode' => 'keyword', 'outcome' => 'nothing_found',
            ]);
            $other->table('themes')->where($scope)->where('id', $theme)->update(['name' => 'Later theme']);
        });
    });
    $download = fn () => implode('', exportFiles(($this->getExport)()->assertOk()->streamedContent()));
    expect($download())->toContain('Delivery')->not->toContain('Later')
        ->and($settings->isolation)->toBe('repeatable read')->and($settings->readonly)->toBe('on')
        ->and($download())->toContain('Later comment', 'Later question', 'Later theme');
});

it('refuses an erase while an export is under way, and an export while an erase is', function () {
    $response = ($this->getExport)()->assertOk();
    $erase = ['name' => $this->owner->workspace->name, 'password' => UserFactory::PASSWORD];
    $uri = '/api/v1/workspaces/'.$this->id;
    call($this->owner->token, 'DELETE', $uri, $erase)->assertStatus(423);
    expect(everywhere('workspaces')->count())->toBe(1);
    exportFiles($response->streamedContent());

    config(['database.connections.second' => config('database.connections.pgsql')]);
    TestCase::assertTestDatabase(TestCase::connectedDatabase($this->app, 'second'));
    $erasing = DB::connection('second');
    $erasing->beginTransaction();
    $erasing->select("select pg_advisory_xact_lock(hashtextextended('workspace-export', ?))", [$this->id]);
    ($this->getExport)()->assertConflict();
    $erasing->rollBack();

    call($this->owner->token, 'DELETE', $uri, $erase)->assertNoContent();
    expect(everywhere('workspaces')->count())->toBe(0);
});

it('gives up its place when the worker behind it hangs', function () {
    config(['limits.exports.seconds' => -119]);
    $stuck = app(ExportSlot::class)->take($this->id);
    expect($stuck->scalar('show idle_session_timeout'))->toBe('1s');
    expect(fn () => app(ExportSlot::class)->take($this->id))->toThrow(ConflictHttpException::class);
    usleep(1_500_000);
    app(ExportSlot::class)->take($this->id)->disconnect();
    expect(fn () => ExportSlot::renew($stuck))->toThrow(Exception::class);
});

it('counts the place from the start of the download, and sends nothing once it is lost', function () {
    config(['limits.exports.seconds' => -118]);
    $slot = app(ExportSlot::class)->take($this->id);
    foreach (range(1, 3) as $_) {
        usleep(1_200_000);
        ExportSlot::renew($slot);
    }
    $slot->disconnect();

    config(['limits.exports.seconds' => -119]);
    $late = ($this->getExport)()->assertOk();
    config(['limits.exports.seconds' => 600]);
    usleep(1_500_000);
    expect((string) $late->streamedContent())->toBe('');
});

it('checks access again if the token is revoked before the snapshot', function () {
    $response = ($this->getExport)()->assertOk();
    app(WorkspaceContext::class)->run($this->id, fn () => DB::table('api_tokens')
        ->where('workspace_id', $this->id)->where('id', $this->owner->tokenId)->update(['revoked_at' => now()]));
    expect((string) $response->streamedContent())->toBe('');
});

it('lets go of everything when a client hangs up or stalls', function (string $client) {
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $server = proc_open([PHP_BINARY, '-d', 'output_buffering=0', '-S', $address, __DIR__.'/export_server.php'], [
        0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
    ], $pipes, base_path(), array_merge(getenv(), concurrencyEnvironment(), ['EXPORT_IDLE_SECONDS' => '1']));
    try {
        expect(concurrencyLine($pipes[2], 10))->toContain('started');
        $reader = stream_socket_client('tcp://'.$address);
        stream_set_timeout($reader, 10);
        fwrite($reader, "GET {$this->uri} HTTP/1.1\r\nHost: {$address}\r\nAuthorization: Bearer {$this->owner->token}\r\nConnection: close\r\n\r\n");
        $received = '';
        while (! str_contains($received, 'README.txt') && ($block = fread($reader, 4096))) {
            $received .= $block;
        }
        expect($received)->toContain("PK\x03\x04", 'README.txt');
        if ($client === 'stalls') {
            // The server now stands still with its snapshot open, as it does behind a full socket.
            // The same role as the server's, since PostgreSQL hides another role's state.
            $snapshots = fn () => DB::scalar("select count(*) from pg_stat_activity where datname = current_database() and state = 'idle in transaction'");
            expect($snapshots())->toBe(1);
            $until = microtime(true) + 10;
            while ($snapshots() > 0 && microtime(true) < $until) {
                usleep(50_000);
            }
            expect($snapshots())->toBe(0);
            call($this->owner->token, 'PATCH', "/api/v1/workspaces/{$this->id}", ['name' => 'Renamed meanwhile'])->assertOk();
        } else {
            fclose($reader);
        }
        fwrite($pipes[0], "go on\n");
        expect(concurrencyLine($pipes[1], 10))->toBe($client === 'stalls' ? "broken off\n" : "released\n");
        if ($client === 'stalls') {
            expect(stream_get_contents($reader))->not->toContain("PK\x05\x06");
        }
        exportFiles(($this->getExport)()->assertOk()->streamedContent());
    } finally {
        proc_terminate($server);
        foreach ($pipes as $pipe) {
            fclose($pipe);
        }
        proc_close($server);
    }
})->with(['hangs up', 'stalls']);

it('refuses to start the snapshot after the owner loses the role', function () {
    $response = ($this->getExport)()->assertOk();
    inWorkspace($this->owner->workspace, fn () => DB::table('memberships')
        ->where('workspace_id', $this->id)->where('user_id', $this->owner->user->id)->update(['role' => 'editor']));
    expect((string) $response->streamedContent())->toBe('');
});

it('limits simultaneous exports across workspaces on separate sessions', function () {
    $second = actor();
    $third = actor();
    $download = fn ($owner) => call($owner->token, 'GET', "/api/v1/workspaces/{$owner->workspace->id}/export");
    $a = $download($this->owner)->assertOk();
    $b = $download($second)->assertOk();
    $download($third)->assertStatus(429)->assertHeader('Retry-After');
    exportFiles($a->streamedContent());
    exportFiles($download($third)->assertOk()->streamedContent());
    exportFiles($b->streamedContent());
});

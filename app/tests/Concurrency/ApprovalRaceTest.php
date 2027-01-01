<?php

use App\Enums\AgentRunStatus as Status;
use App\Enums\Role;
use App\Models\Source;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/server.php';
require_once __DIR__.'/../Support/tools.php';

function reviewWorker(string $token, array $request, Closure $exercise): void
{
    $process = proc_open([PHP_BINARY, __DIR__.'/tool_worker.php'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes, null, array_merge(getenv(), concurrencyEnvironment()));
    expect($process)->toBeResource();
    try {
        $pid = (int) concurrencyLine($pipes[1], 30);
        expect($pid)->toBeGreaterThan(0);
        fwrite($pipes[0], $token."\n".json_encode($request, JSON_THROW_ON_ERROR)."\n");
        $exercise($pid, fn () => trim((string) concurrencyLine($pipes[1], 30)), fn () => fwrite($pipes[0], "go\n"));
    } finally {
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        foreach ($pipes as $pipe) {
            fclose($pipe);
        }
        proc_close($process);
    }
}

beforeEach(function () {
    $this->artisan('migrate', ['--database' => 'migration'])->assertSuccessful();
});

afterEach(function () {
    asOwner()->statement('truncate table users, workspaces, models, jobs, failed_jobs restart identity cascade');
});

it('serialises a source deletion with recording an unrelated comment before the tool answers', function (bool $first) {
    $case = investigation();
    $source = sourceIn($case->workspace, 'Separate');
    $comment = commentIn($case->workspace, $source, 'Only here');
    $delete = fn () => call($case->owner->token, 'DELETE', "api/v1/workspaces/{$case->workspace->id}/sources/{$source->id}")->assertNoContent();
    reviewWorker($case->issued->plainText, ['POST', '/internal/v1/tools/get_comment', ['comment_id' => $comment->id]],
        function ($pid, $line, $release) use ($case, $source, $delete, $first) {
            expect($line())->toBe('read');
            if ($first) {
                $delete();
                $release();
                expect($line())->toBe('404')->and(json_decode($line(), true))->toBe(['message' => 'Not found.'])
                    ->and(everywhere('agent_runs')->value('status'))->toBe('running');
            } else {
                $release();
                expect($line())->toBe('recorded');
                inWorkspace($case->workspace, function () use ($source) {
                    expect(fn () => Source::query()->lock('for update nowait')->findOrFail($source->id))->toThrow(QueryException::class, '55P03');
                });
                $release();
                expect($line())->toBe('200');
                $delete();
                expect(everywhere('agent_runs')->value('status'))->toBe('cancelled');
            }
            expect(everywhere('agent_run_sources')->count())->toBe(0);
        });
})->with(['delete first' => true, 'insert first' => false]);

it('allows exactly one reviewer to commit against a revision on competing connections', function (string $first, string $second) {
    $owner = actor();
    $other = actor(Role::Editor, $owner->workspace);
    $theme = themeFrom($owner->workspace, [segmentIn($owner->workspace, 'First', axis(0)), segmentIn($owner->workspace, 'Second', axis(0))]);
    $run = reviewFixture($owner, $theme->id);
    $url = "/api/v1/workspaces/{$owner->workspace->id}/investigations/{$run}/";
    $request = fn ($action) => [$action === 'draft' ? 'PATCH' : 'POST', $url.$action,
        ['revision' => 1] + ($action === 'draft' ? ['type' => 'help_article'] : [])];
    DB::beginTransaction();
    call($owner->token, ...$request($first))->assertOk();
    reviewWorker($other->token, $request($second), function ($pid, $line) use ($first) {
        $until = microtime(true) + 10;
        do {
            $blocked = DB::scalar('select pg_backend_pid() = any(pg_blocking_pids(?))', [$pid]);
        } while (! $blocked && microtime(true) < $until);
        expect($blocked)->toBeTrue();
        DB::commit();
        expect($line())->toBe('409')->and(json_decode($line(), true))->toBe($first === 'draft'
            ? ['code' => 'stale_revision', 'revision' => 2] : ['code' => 'not_awaiting_approval']);
    });
    expect(everywhere('drafts')->value('revision'))->toBe($first === 'draft' ? 2 : 1)
        ->and(everywhere('agent_runs')->value('status'))->toBe(($first === 'draft' ? Status::AwaitingApproval : Status::Running)->value)
        ->and(everywhere('audit_log')->where('subject_type', 'agent_run')->count())->toBe(1);
})->with([['draft', 'draft'], ['draft', 'approve'], ['reject', 'draft'], ['approve', 'reject']]);

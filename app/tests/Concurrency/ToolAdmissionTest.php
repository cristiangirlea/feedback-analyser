<?php

use App\Models\AgentRun;
use App\Models\Membership;
use App\Services\RunTokens;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/server.php';
require_once __DIR__.'/../Support/tools.php';

it('admits one of two simultaneous calls only while the run still authorises them', function (string $change) {
    $this->artisan('migrate', ['--database' => 'migration'])->assertSuccessful();
    $workers = [];
    try {
        $case = investigation();
        $environment = array_merge(getenv(), concurrencyEnvironment());
        $pids = [];
        DB::beginTransaction();
        inWorkspace($case->workspace, fn () => AgentRun::query()->lockForUpdate()->findOrFail($case->run->id));
        foreach ([1, 2] as $n) {
            $process = proc_open([PHP_BINARY, __DIR__.'/tool_worker.php', (string) $case->theme], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment);
            expect($process)->toBeResource();
            $workers[] = [$process, $pipes];
            $pids[] = (int) concurrencyLine($pipes[1], 30);
            fwrite($pipes[0], $case->issued->plainText."\n");
        }
        // Both database sessions must be waiting for the run before either can finish.
        $until = microtime(true) + 10;
        do {
            $waiting = DB::scalar("select count(*) from pg_stat_activity where pid in (?, ?) and wait_event_type = 'Lock'", $pids);
            if ($waiting === 2) {
                break;
            }
            DB::statement('select pg_stat_clear_snapshot()');
        } while (microtime(true) < $until);
        expect($waiting)->toBe(2);
        inWorkspace($case->workspace, function () use ($change, $case) {
            match ($change) {
                'revoked' => app(RunTokens::class)->revokeFor($case->run),
                'expired' => $case->issued->token->update(['expires_at' => now()->subMinute()]),
                'removed' => Membership::query()->where('user_id', $case->owner->user->id)->delete(),
                'unchanged' => null,
            };
        });
        DB::commit();

        $answers = [];
        foreach ($workers as [, $pipes]) {
            $answers[] = (int) concurrencyLine($pipes[1], 30);
        }
        if ($change !== 'unchanged') {
            expect($answers)->toBe([401, 401])
                ->and(everywhere('agent_runs')->value('tool_calls'))->toBe(0)
                ->and(everywhere('audit_log')->count())->toBe(0);

            return;
        }

        expect($answers)->toEqualCanonicalizing([200, 429]);
        config(['agent.tool_calls_per_run' => 1]);
        invokeTool($case, 'theme_stats')->assertStatus(429)->assertHeaderMissing('Retry-After')
            ->assertJsonPath('code', 'call_limit')->assertJsonStructure(['message']);
        expect(everywhere('agent_runs')->value('tool_calls'))->toBe(1)
            ->and(everywhere('audit_log')->orderBy('id')->pluck('action')->all())->toBe(['tool.theme_stats', 'tool.refused']);
    } finally {
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        foreach ($workers as [$process, $pipes]) {
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            proc_close($process);
        }
        asOwner()->statement('truncate table users, workspaces, models restart identity cascade');
    }
})->with(['unchanged', 'revoked', 'expired', 'removed']);

it('keeps both simultaneous comment reads of the same source', function () {
    $this->artisan('migrate', ['--database' => 'migration'])->assertSuccessful();
    try {
        $case = investigation();
        invokeTool($case, 'get_comment')->assertOk();
        $request = fn ($index) => ['POST', '/internal/v1/tools/get_comment', ['comment_id' => $case->ids[$index]]];
        reviewWorker($case->issued->plainText, $request(1), function ($first, $line, $release) use ($case, $request) {
            expect($line())->toBe('read');
            reviewWorker($case->issued->plainText, $request(2), function ($second, $next, $resume) use ($first, $line, $release) {
                expect($next())->toBe('read');
                $release();
                expect($line())->toBe('recorded');
                $resume();
                $until = microtime(true) + 5;
                do {
                    $blocked = DB::scalar('select ?::int = any(pg_blocking_pids(?))', [$first, $second]);
                } while (! $blocked && microtime(true) < $until);
                expect($blocked)->toBeTrue();
                $release();
                expect($line())->toBe('200')->and($next())->toBe('recorded');
                $resume();
                expect($next())->toBe('200');
            });
        });
        expect(json_decode(everywhere('agent_run_sources')->get()->sole()->comment_ids, true))->toEqualCanonicalizing(array_slice($case->ids, 0, 3));
    } finally {
        asOwner()->statement('truncate table users, workspaces, models restart identity cascade');
    }
});

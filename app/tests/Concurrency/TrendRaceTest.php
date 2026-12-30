<?php

require_once __DIR__.'/server.php';
require_once __DIR__.'/../Support/trends.php';

it('stores one alert when two trend workers start together', function () {
    $this->artisan('migrate', ['--database' => 'migration'])->assertSuccessful();
    $workers = [];
    try {
        $workspace = actor()->workspace;
        $theme = themeIn($workspace, axis(0));
        trendWeek($workspace, '2027-01-25', 1, 0, $theme);
        trendWeek($workspace, '2027-02-01', 20, 20, $theme);
        $environment = array_merge(getenv(), concurrencyEnvironment());
        foreach ([1, 2] as $n) {
            $process = proc_open([PHP_BINARY, __DIR__.'/trend_worker.php', (string) $workspace->id], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $environment);
            expect($process)->toBeResource();
            $workers[] = [$process, $pipes];
            expect(concurrencyLine($pipes[1], 30))->toBe("ready\n");
        }
        foreach ($workers as [, $pipes]) {
            fwrite($pipes[0], "go\n");
        }
        foreach ($workers as [, $pipes]) {
            expect(concurrencyLine($pipes[1], 30))->toBe("done\n");
        }
        expect(everywhere('alerts')->count())->toBe(1)
            ->and(everywhere('analysis_runs')->where('kind', 'trend')->count())->toBe(1);
    } finally {
        foreach ($workers as [$process, $pipes]) {
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            proc_close($process);
        }
        asOwner()->statement('truncate table users, workspaces, models restart identity cascade');
    }
});

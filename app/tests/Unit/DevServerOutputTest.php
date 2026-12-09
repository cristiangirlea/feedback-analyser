<?php

use Symfony\Component\Process\Process;

/*
 * The development app server prints the address of each request; compose.dev.yaml sends its
 * output through docker/strip-query.php. The filter keeps every line and cuts each query string,
 * which can hold a search's words.
 */

it('copies the development server\'s lines without any query string', function () {
    $lines = implode("\n", [
        '  2026-12-08 10:00:01 /api/v1/workspaces/1/comments?q=private-sentinel&per_page=5 ~ 3ms',
        '[Tue Dec  8 10:00:02 2026] 172.18.0.4:51234 [404]: GET /api/v1/workspaces/1/comments?q=private%20sentinel',
        'URI: /api/v1/workspaces/1/comments?label[0][name]=product&q=private-sentinel',
        '{"message":"failed","context":{"url":"http://app:8000/api/v1/x?q=private-sentinel"}}',
        'Server running on [http://0.0.0.0:8000]. Is it? Yes.',
    ])."\n";

    $process = new Process([PHP_BINARY, base_path('docker/strip-query.php')]);
    $process->setInput($lines)->mustRun();
    $out = $process->getOutput();

    expect($out)->not->toContain('private')
        ->and(explode("\n", rtrim($out, "\n")))->toBe([
            '  2026-12-08 10:00:01 /api/v1/workspaces/1/comments ~ 3ms',
            '[Tue Dec  8 10:00:02 2026] 172.18.0.4:51234 [404]: GET /api/v1/workspaces/1/comments',
            'URI: /api/v1/workspaces/1/comments',
            '{"message":"failed","context":{"url":"http://app:8000/api/v1/x',
            'Server running on [http://0.0.0.0:8000]. Is it? Yes.',
        ]);
});

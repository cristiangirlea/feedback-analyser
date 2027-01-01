<?php

use App\Enums\AgentRunStatus;
use App\Exceptions\WorkspaceContextException;
use App\Models\AnalysisRun;
use App\Models\AuditEntry;
use App\Models\Comment;
use App\Models\Membership;
use App\Models\Segment;
use App\Models\Theme;
use App\Models\ThemeAssignment;
use App\Services\RunTokens;
use App\Support\WorkspaceContext;
use Citable\Retrieval\Exceptions\InvalidConfiguration;
use Citable\Retrieval\Retriever;
use Citable\Retrieval\Settings;
use Illuminate\Database\QueryException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

require_once __DIR__.'/../Support/tools.php';

beforeEach(function () {
    $this->artisan('migrate', ['--database' => 'migration'])->assertSuccessful();
    $this->case = investigation();
});

afterEach(function () {
    asOwner()->statement('truncate table users, workspaces, models restart identity cascade');
});

it('sweeps the internal routes and rejects run tokens on every API route', function () {
    config(['limits.api.failed_auth_per_address' => 200]);
    $case = $this->case;
    $outside = investigation('South');
    $routes = registeredRoutes();
    $tools = toolArguments($case);
    expect(array_map(fn ($name) => 'POST internal/v1/tools/'.$name, array_keys($tools)))->toBe(TOOL_ROUTES)
        ->and(array_values(array_filter($routes, fn ($route) => str_contains($route, ' internal/'))))->toBe(TOOL_ROUTES);

    foreach ($tools as $name => $arguments) {
        $path = 'internal/v1/tools/'.$name;
        call(null, 'POST', $path, $arguments)->assertUnauthorized();
        call($case->owner->token, 'POST', $path, $arguments)->assertUnauthorized();
        $foreign = invokeTool($outside, $name, $arguments)->assertNotFound();
        $id = $name === 'get_comment' ? 'comment_id' : 'theme_id';
        $missing = invokeTool($outside, $name, [$id => 999999999999999999] + $arguments)->assertNotFound();
        expect($foreign->getContent())->toBe($missing->getContent());
    }

    foreach ($routes as $route) {
        [$method, $path] = explode(' ', $route);
        if (str_starts_with($path, 'api/v1/')) {
            call($case->issued->plainText, $method, preg_replace('/[{][a-z]+[}]/', '1', $path))->assertUnauthorized();
        }
    }

    inWorkspace($case->workspace, fn () => Comment::query()->whereKey($case->ids[0])->delete());
    invokeTool($case, 'get_comment')->assertNotFound()->assertExactJson(['message' => 'Not found.']);
    inWorkspace($case->workspace, fn () => Theme::query()->whereKey($case->other)->delete());
    invokeTool($case, 'theme_stats', ['theme_id' => $case->other])->assertNotFound()->assertExactJson(['message' => 'Not found.']);
});

it('returns only masked evidence and figures from each planted workspace', function () {
    $a = $this->case;
    $b = investigation('South');
    foreach ([[$a, $b], [$b, $a]] as [$case, $other]) {
        foreach (toolArguments($case) as $tool => $arguments) {
            $response = invokeTool($case, $tool)->assertOk();
            $data = $response->json('data');
            expect($response->getContent())->not->toContain($other->tag, 'Company ', 'Person ', 'File ', 'external-', 'label-');
            $keys = array_keys(collect($data)->dot()->all());
            expect(implode('.', $keys))->not->toMatch('/workspace|source|dedup|external|label|import|file|user|named_by|ranking|score|mode|search_id|record_id|original/');
            match ($tool) {
                'theme_stats' => expect($data['name'])->toBe('Delivery '.$case->tag)->and($data['mentions'])->toBe(3),
                'compare_periods' => expect($data['first'])->toBe(['comments' => 2, 'mentions' => 1, 'negative' => 1, 'mixed' => 0, 'share' => 0.5]),
                'get_comment' => expect($data['text'])->toBe($case->text)->and($data['themes'])->toBe([
                    ['id' => $case->theme, 'name' => 'Delivery '.$case->tag], ['id' => $case->other, 'name' => 'Timing '.$case->tag],
                ]),
                'search_comments' => expect(array_column($data['comments'], 'id'))->toBe([$case->ids[1], $case->ids[0], $case->ids[2]])
                    ->and($data['comments'][1])->toBe(['id' => $case->ids[0], 'text' => mb_substr($case->text, 0, 500), 'date' => '2026-01-04T23:59:59Z', 'rating' => 1, 'language' => 'en', 'truncated' => true])
                    ->and($data['comments'][0]['truncated'])->toBeFalse(),
                'related_themes' => expect($data)->toHaveCount(1)->and($data[0]['name'])->toBe('Timing '.$case->tag)
                    ->and($data[0]['distance'])->toEqualWithDelta(0.2, 0.00001)->and($data[0]['shared_comments'])->toBe(1),
            };
        }
        expect(everywhere('audit_log')->where('workspace_id', $case->workspace->id)->orderBy('id')->pluck('action')->all())
            ->toBe(array_map(fn ($name) => 'tool.'.$name, array_keys(toolArguments($case))));
    }
});

it('matches the trend and list for whole UTC days, multiple segments, undated and merged comments', function () {
    $case = $this->case;
    $base = 'api/v1/workspaces/'.$case->workspace->id;
    $read = fn ($path) => call($case->owner->token, 'GET', $base.$path)->assertOk();
    $total = fn ($params) => $read('/comments?'.http_build_query($params))->json('meta.total');

    foreach ([$case->theme, $case->merged] as $theme) {
        $stats = invokeTool($case, 'theme_stats', ['theme_id' => $theme])->assertOk()->json('data');
        $trend = $read("/themes/{$theme}/trend")->json('data');
        foreach (['processing', 'alerts', 'weeks'] as $field) {
            expect($stats[$field])->toBe($trend[$field]);
        }
        expect($stats['merged_into_id'])->toBe($theme === $case->merged ? $case->theme : null);
        $args = ['theme_id' => $theme] + toolArguments($case)['compare_periods'];
        $comparison = invokeTool($case, 'compare_periods', $args)->assertOk()->json('data');
        foreach (['first', 'second'] as $period) {
            expect($comparison[$period]['comments'])->toBe($total($args[$period]));
        }
        foreach (['mentions' => [], 'negative' => ['theme_sentiment' => 'negative'], 'mixed' => ['theme_sentiment' => 'mixed']] as $key => $filter) {
            $filter['theme'] = $theme;
            expect($stats[$key])->toBe($total($filter));
            foreach (['first', 'second'] as $period) {
                expect($comparison[$period][$key])->toBe($total($args[$period] + $filter));
            }
        }
    }
});

it('preserves search order and list totals without the search record', function () {
    $case = $this->case;
    investigation('South');
    $url = 'api/v1/workspaces/'.$case->workspace->id.'/comments?';
    foreach ([
        [['words' => 'Parcel'], ['q' => 'Parcel']],
        [['words' => 'Parcel', 'rating' => 1, 'language' => 'en'], ['q' => 'Parcel', 'rating' => 1, 'language' => 'en']],
        [['theme_id' => $case->theme, 'theme_sentiment' => 'negative'], ['theme' => $case->theme, 'theme_sentiment' => 'negative']],
    ] as [$args, $filter]) {
        $period = ['from' => '2026-01-04', 'to' => '2026-01-05'];
        $list = call($case->owner->token, 'GET', $url.http_build_query($filter + $period))->assertOk()->json();
        $result = invokeTool($case, 'search_comments', $args + $period + ['limit' => 1])->assertOk()->json('data');
        expect(array_keys($result))->toBe(['comments', 'total', 'limited'])
            ->and($result['total'])->toBe($list['meta']['total'])
            ->and($result['limited'])->toBe($list['meta']['search']['limited'] ?? false)
            ->and($result['comments'])->toHaveCount(1)
            ->and($result['comments'][0]['id'])->toBe($list['data'][0]['id'])
            ->and($result['comments'][0]['text'])->toContain('North');
    }
});

it('issues only inside the run workspace and requires a positive lifetime', function () {
    $case = $this->case;
    $tokens = app(RunTokens::class);
    $issued = $case->issued;
    expect($issued->token->token_hash === hash('sha256', $issued->plainText))->toBeTrue()
        ->and($issued->token->toArray())->not->toHaveKey('token_hash')
        ->and($tokens->resolve($issued->plainText)?->agent_run_id)->toBe($case->run->id)
        ->and(fn () => $tokens->issue($case->run))->toThrow(WorkspaceContextException::class);
    inWorkspace(actor()->workspace, function () use ($tokens, $case) {
        expect(fn () => $tokens->issue($case->run))->toThrow(WorkspaceContextException::class)
            ->and(fn () => $tokens->revokeFor($case->run))->toThrow(WorkspaceContextException::class);
    });
    inWorkspace($case->workspace, function () use ($case, $tokens) {
        foreach ([0, -1] as $ttl) {
            config(['agent.token_ttl_seconds' => $ttl]);
            expect(fn () => $tokens->issue($case->run))->toThrow(InvalidArgumentException::class);
        }
        config(['agent.token_ttl_seconds' => 75]);
        $this->travelTo(now()->startOfSecond());
        $fresh = $tokens->issue($case->run);
        expect($fresh->token->expires_at->equalTo(now()->addSeconds(75)))->toBeTrue();
        $tokens->revokeFor($case->run);
        expect($tokens->resolve($case->issued->plainText))->toBeNull()->and($tokens->resolve($fresh->plainText))->toBeNull();
    });
});

it('rejects unusable credentials before admission', function (string $reason) {
    $case = $this->case;
    $bad = call(null, 'POST', 'internal/v1/tools/theme_stats')->assertUnauthorized()->getContent();
    inWorkspace($case->workspace, function () use ($case, $reason) {
        match ($reason) {
            'expired' => $this->travel(3601)->seconds(),
            'revoked' => app(RunTokens::class)->revokeFor($case->run),
            'queued' => $case->run->update(['status' => AgentRunStatus::Queued]),
            'approval' => $case->run->update(['status' => AgentRunStatus::AwaitingApproval]),
            'removed' => Membership::query()->where('user_id', $case->owner->user->id)->delete(),
            'forged' => null,
        };
    });
    $plain = $case->issued->plainText;
    if ($reason === 'forged') {
        $plain = substr($plain, 0, -1).(str_ends_with($plain, 'x') ? 'y' : 'x');
    }
    $refusal = call($plain, 'POST', 'internal/v1/tools/theme_stats', ['theme_id' => $case->theme])->assertUnauthorized();
    expect($refusal->getContent())->toBe($bad)
        ->and(everywhere('agent_runs')->value('tool_calls'))->toBe(0)
        ->and(everywhere('audit_log')->count())->toBe(0)
        ->and(app(WorkspaceContext::class)->id())->toBeNull();
})->with(['expired', 'revoked', 'queued', 'approval', 'removed', 'forged']);

it('shares the address failure budget and always lets a valid run through', function () {
    config(['limits.api.failed_auth_per_address' => 1]);
    call(null, 'GET', 'api/v1/me')->assertUnauthorized();
    call(null, 'POST', 'internal/v1/tools/get_comment')->assertStatus(429)->assertHeader('Retry-After');
    invokeTool($this->case, 'get_comment')->assertOk();
});

it('refuses unknown fields, wrong JSON types and bounds for each tool', function (string $name) {
    $case = $this->case;
    $valid = toolArguments($case)[$name];
    $id = $name === 'get_comment' ? 'comment_id' : 'theme_id';
    foreach (['private-sentinel', (string) $valid[$id], true, false, 0, -1, null, 1000000000000000000, [], ['x' => 1]] as $value) {
        invokeTool($case, $name, [$id => $value] + $valid)->assertUnprocessable()->assertJsonValidationErrors($id)->assertDontSee('private-sentinel');
    }
    invokeTool($case, $name, ['unexpected' => 'private-sentinel'] + $valid)->assertUnprocessable()
        ->assertJsonValidationErrors('unexpected')->assertDontSee('private-sentinel');

    $range = match ($name) {
        'theme_stats' => ['weeks', 52],
        'search_comments' => ['limit', 20],
        'related_themes' => ['limit', 10],
        default => null,
    };
    if ($range !== null) {
        [$key, $max] = $range;
        foreach ([0, $max + 1, '5', true, null] as $value) {
            invokeTool($case, $name, [$key => $value] + $valid)->assertUnprocessable()->assertJsonValidationErrors($key);
        }
        invokeTool($case, $name, [$key => $max] + $valid)->assertOk();
    }
})->with(['theme_stats', 'search_comments', 'get_comment', 'compare_periods', 'related_themes']);

it('takes only a JSON object and refuses a floating point id', function () {
    $case = $this->case;
    $this->withToken($case->issued->plainText);
    foreach (['[]', 'null', '5', 'false', '{', '{"comment_id":5.0}'] as $raw) {
        $this->call('POST', '/internal/v1/tools/get_comment?comment_id=1', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$case->issued->plainText,
        ], $raw)->assertUnprocessable()->assertJsonValidationErrors(str_contains($raw, '5.0') ? 'comment_id' : 'body');
    }
    $this->post('/internal/v1/tools/get_comment', ['comment_id' => 1])->assertUnprocessable();
    expect(invokeTool($case, 'get_comment', ['0' => 1, 'comment_id' => 1])->assertUnprocessable()->getContent())
        ->toBe('{"message":"Invalid tool arguments.","errors":{"0":["Invalid field."]}}');
});

it('filters word matches by theme before paging within the workspace', function () {
    $case = $this->case;
    $outside = investigation('South');
    $args = ['words' => 'Parcel', 'theme_id' => $case->other, 'limit' => 1];
    $result = invokeTool($case, 'search_comments', $args)->assertOk()->json('data');
    expect($result['total'])->toBe(1)
        ->and(array_column($result['comments'], 'id'))->toBe([$case->ids[0]]);
    invokeTool($outside, 'search_comments', $args)->assertOk()->assertJsonPath('data.total', 0)->assertJsonCount(0, 'data.comments');
    invokeTool($case, 'search_comments', ['words' => 'missing'] + $args)->assertOk()->assertJsonPath('data.total', 0);
    invokeTool($case, 'search_comments', ['theme_id' => $case->theme] + $args)->assertOk()
        ->assertJsonPath('data.total', 3)->assertJsonCount(1, 'data.comments');
});

it('checks search choices and the comment filter types', function () {
    $case = $this->case;
    foreach ([
        [['limit' => 1], 'words'],
        [['words' => '   '], 'words'], [['words' => 1], 'words'], [['words' => str_repeat('x', 1001)], 'words'],
        [['words' => 'parcel', 'theme_sentiment' => 'mixed'], 'theme_sentiment'],
        [['theme_id' => $case->theme, 'theme_sentiment' => 'positive'], 'theme_sentiment'],
        [['words' => 'parcel', 'rating' => '2'], 'rating'], [['words' => 'parcel', 'rating' => 32768], 'rating'],
        [['words' => 'parcel', 'language' => true], 'language'], [['words' => 'parcel', 'language' => "en\n"], 'language'], [['words' => 'parcel', 'from' => '2026-02-29'], 'from'],
        [['words' => 'parcel', 'to' => '2026-1-01'], 'to'], [['words' => 'parcel', 'from' => '0000-01-01'], 'from'],
        [['q' => 'parcel'], 'q'],
    ] as [$args, $field]) {
        invokeTool($case, 'search_comments', $args)->assertUnprocessable()->assertJsonValidationErrors($field);
    }
});

it('validates inclusive non-overlapping periods of up to 366 days', function () {
    $case = $this->case;
    $args = toolArguments($case)['compare_periods'];
    foreach ([
        ['first', []], ['first', '2026-01-02'], ['first.from', ['from' => true]], ['first.to', ['from' => '2026-01-01']],
        ['first.other', ['other' => 1]], ['first.to', ['to' => '2026-01-01']], ['first.from', ['from' => '2025-02-29']],
        ['first.to', ['from' => '2024-01-01', 'to' => '2025-01-01']], ['second', ['to' => '2026-01-05']],
    ] as [$field, $period]) {
        if (is_array($period) && $period !== [] && $period !== ['from' => '2026-01-01']) {
            $period += $args['first'];
        }
        invokeTool($case, 'compare_periods', ['first' => $period] + $args)->assertUnprocessable()->assertJsonValidationErrors($field);
    }
    invokeTool($case, 'compare_periods', ['first' => ['from' => '2024-01-01', 'to' => '2024-12-31']] + $args)
        ->assertOk()->assertJsonPath('data.first.share', null);
});

it('commits only run ids and actions before reading even on invalid or missing arguments', function () {
    $case = $this->case;
    $context = app(WorkspaceContext::class);
    $context->set(actor()->workspace->id);
    invokeTool($case, 'get_comment')->assertOk();
    expect($context->id())->toBeNull()->and(auth('api')->user())->toBeNull();
    invokeTool($case, 'get_comment', ['comment_id' => 'private-sentinel'])->assertUnprocessable();
    expect($context->id())->toBeNull();
    invokeTool($case, 'get_comment', ['comment_id' => 999999])->assertNotFound();
    expect($context->id())->toBeNull()
        ->and(DB::scalar("select current_setting('app.workspace_id')"))->toBe('')
        ->and(everywhere('agent_runs')->value('tool_calls'))->toBe(3);
    $rows = everywhere('audit_log')->get(['subject_type', 'subject_id', 'action', 'user_id'])->map(fn ($row) => (array) $row)->all();
    expect($rows)->toBe(array_fill(0, 3, ['subject_type' => 'agent_run', 'subject_id' => $case->run->id, 'action' => 'tool.get_comment', 'user_id' => null]));
});

it('stops before reading and rolls back the charge if the audit insert fails', function () {
    $reads = 0;
    DB::beforeExecuting(function ($sql) use (&$reads) {
        if (str_contains($sql, 'from "comments"')) {
            $reads++;
        }
        if (str_starts_with($sql, 'insert into "audit_log"')) {
            throw new RuntimeException('Audit unavailable.');
        }
    });
    invokeTool($this->case, 'get_comment')->assertStatus(500);
    expect($reads)->toBe(0)->and(everywhere('agent_runs')->value('tool_calls'))->toBe(0)
        ->and(everywhere('audit_log')->count())->toBe(0)->and(app(WorkspaceContext::class)->id())->toBeNull();
});

it('retains the audit on a thrown tool and logs no argument or comment id', function () {
    $logs = [];
    Event::listen(MessageLogged::class, function ($event) use (&$logs) {
        $logs[] = [$event->message, $event->context];
    });
    DB::beforeExecuting(function ($sql) {
        if (str_contains($sql, 'from "comments"')) {
            throw new RuntimeException('Private words 987654321');
        }
    });
    $response = invokeTool($this->case, 'get_comment', ['comment_id' => 987654321])->assertStatus(500);
    expect($response->getContent())->not->toContain('Private words', '987654321')
        ->and(json_encode($logs))->toContain('A tool call failed.')->not->toContain('Private words', '987654321')
        ->and(everywhere('audit_log')->value('action'))->toBe('tool.get_comment')
        ->and(everywhere('agent_runs')->value('tool_calls'))->toBe(1)
        ->and(app(WorkspaceContext::class)->id())->toBeNull()
        ->and(DB::scalar("select current_setting('app.workspace_id')"))->toBe('');
});

it('reports a wrong search setting by class and answers without its reason', function () {
    $logs = [];
    Event::listen(MessageLogged::class, function ($event) use (&$logs) {
        $logs[] = [$event->message, $event->context];
    });
    app()->forgetInstance(Retriever::class);
    app()->forgetInstance(Settings::class);
    config(['retrieval.query_digest' => true, 'retrieval.query_digest_key' => null]);

    invokeTool($this->case, 'search_comments', ['words' => 'Parcel'])->assertStatus(503)->assertExactJson(['message' => 'Search is unavailable.']);
    expect($logs)->toBe([['A tool call failed.', ['exception' => InvalidConfiguration::class]]]);
});

it('enforces a repeatable read snapshot and refuses writes in the database', function () {
    $case = $this->case;
    $checks = [];
    DB::beforeExecuting(function ($sql) use (&$checks) {
        if (preg_match('/from "(comments|themes)"/', $sql) && ! isset($checks[request()->route()->getName()])) {
            $name = request()->route()->getName();
            $checks[$name] = DB::scalar('show transaction_isolation');
            if ($name !== 'tool.search_comments') {
                try {
                    DB::update('update agent_runs set tool_calls = 0');
                } catch (QueryException $e) {
                    $checks[$name] .= ' '.$e->getCode();
                    throw $e;
                }
            }
        }
    });
    foreach (toolArguments($case) as $tool => $args) {
        $search = $tool === 'search_comments';
        invokeTool($case, $tool)->assertStatus($search ? 200 : 500);
        expect($checks['tool.'.$tool])->toBe($search ? 'repeatable read' : 'repeatable read 25006');
    }
    expect(everywhere('audit_log')->count())->toBe(5)->and(everywhere('agent_runs')->value('tool_calls'))->toBe(5);
});

it('bounds statements locally and gives a plain timeout without losing admission', function () {
    config(['agent.statement_timeout_ms' => 25]);
    $before = DB::scalar('show statement_timeout');
    DB::beforeExecuting(function ($sql) {
        if (str_contains($sql, 'from "comments"')) {
            DB::select('select pg_sleep(0.2)');
        }
    });
    invokeTool($this->case, 'get_comment')->assertStatus(503)->assertExactJson(['message' => 'The tool took too long.']);
    expect(DB::scalar('show statement_timeout'))->toBe($before)
        ->and(everywhere('agent_runs')->value('tool_calls'))->toBe(1)
        ->and(everywhere('audit_log')->count())->toBe(1)
        ->and(app(WorkspaceContext::class)->id())->toBeNull();
});

it('keeps the tool timeout inside the keyword search savepoint', function () {
    config(['agent.statement_timeout_ms' => 25, 'retrieval.timeout_ms' => 5000]);
    $before = DB::scalar('show statement_timeout');
    $slow = false;
    DB::beforeExecuting(function ($sql) use (&$slow) {
        if (str_contains($sql, 'comment_search')) {
            $slow = true;
            DB::select('select pg_sleep(0.2)');
        }
    });
    invokeTool($this->case, 'search_comments', ['words' => 'Parcel'])->assertStatus(503)
        ->assertExactJson(['message' => 'Search is unavailable.']);
    expect($slow)->toBeTrue()->and(DB::scalar('show statement_timeout'))->toBe($before)
        ->and(everywhere('audit_log')->value('action'))->toBe('tool.search_comments');
});

it('charges rejected method overrides as unknown arguments on the POST route', function () {
    $case = $this->case;
    foreach (['DELETE', ['PATCH'], 'not a method'] as $override) {
        invokeTool($case, 'get_comment', ['comment_id' => $case->ids[0], '_method' => $override])
            ->assertUnprocessable()->assertJsonValidationErrors('_method');
    }
    expect(everywhere('agent_runs')->value('tool_calls'))->toBe(3)
        ->and(everywhere('audit_log')->count())->toBe(3);
});

it('accepts only the actual development proxy as a peer even with spoofed headers', function () {
    $case = $this->case;
    config(['trustedproxy.tool_peers' => ['192.0.2.10']]);
    $this->withHeader('X-Forwarded-For', '192.0.2.10');
    invokeTool($case, 'get_comment')->assertNotFound();
    config(['trustedproxy.tool_peers' => []]);
    invokeTool($case, 'get_comment')->assertNotFound();
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.10']);
    config(['trustedproxy.tool_peers' => ['192.0.2.10']]);
    invokeTool($case, 'get_comment')->assertOk();
    expect(everywhere('agent_runs')->value('tool_calls'))->toBe(1);
});

it('names tool peers only for the development stack, and none when the proxy cannot be found', function () {
    $read = function (array $environment): array {
        $before = array_intersect_key($_SERVER, $environment);
        $_SERVER = $environment + $_SERVER;
        try {
            return require config_path('trustedproxy.php');
        } finally {
            $_SERVER = $before + array_diff_key($_SERVER, $environment);
        }
    };
    $proxies = ['TRUSTED_PROXIES' => '192.0.2.1, 192.0.2.2'];
    $known = ['192.0.2.1', '192.0.2.2'];

    // This machine has no host called tools, so nothing is a peer.
    expect($read($proxies + ['APP_ENV' => 'local', 'DEV_TOOLS_PROXY' => 'tools']))->toBe(['tool_peers' => [], 'proxies' => $known]);
    foreach ([['production', 'tools'], ['testing', 'tools'], ['local', ''], ['local', 'web']] as [$name, $proxy]) {
        expect($read($proxies + ['APP_ENV' => $name, 'DEV_TOOLS_PROXY' => $proxy]))->toBe(['tool_peers' => null, 'proxies' => $known]);
    }
});

it('bounds the admission lock wait without charging or reading', function () {
    $case = $this->case;
    config(['agent.statement_timeout_ms' => 50]);
    $before = DB::scalar('show statement_timeout');
    // Keep even a missing statement timeout from hanging the suite.
    DB::statement("set lock_timeout = '2s'");
    try {
        asOwner()->transaction(function () use ($case) {
            asOwner()->select("select set_config('app.workspace_id', ?, true)", [(string) $case->workspace->id]);
            expect(asOwner()->select('select id from agent_runs where id = ? for update', [$case->run->id]))->toHaveCount(1);
            invokeTool($case, 'get_comment')->assertStatus(503)->assertExactJson(['message' => 'The tool took too long.']);
        });
    } finally {
        DB::statement('reset lock_timeout');
    }
    expect(DB::scalar('show statement_timeout'))->toBe($before)
        ->and(everywhere('agent_runs')->value('tool_calls'))->toBe(0)
        ->and(everywhere('audit_log')->count())->toBe(0)
        ->and(app(WorkspaceContext::class)->id())->toBeNull();
});

it('shares the forty calls across tokens and tools on one run', function () {
    $case = $this->case;
    $other = clone $case;
    $other->issued = inWorkspace($case->workspace, fn () => app(RunTokens::class)->issue($case->run));
    for ($n = 0; $n < 20; $n++) {
        invokeTool($case, 'get_comment')->assertOk();
        invokeTool($other, 'related_themes')->assertOk();
    }
    foreach ([$case, $other] as $caller) {
        invokeTool($caller, 'theme_stats')->assertStatus(429)->assertHeaderMissing('Retry-After')->assertJsonPath('code', 'call_limit');
    }
    expect(everywhere('agent_runs')->value('tool_calls'))->toBe(40)
        ->and(everywhere('audit_log')->count())->toBe(41)
        ->and(everywhere('audit_log')->where('action', 'tool.refused')->count())->toBe(1);
});

it('keeps exactly five hundred code points and marks only longer previews', function () {
    $case = $this->case;
    $text = str_repeat('猫', 500);
    inWorkspace($case->workspace, function () use ($case, $text) {
        Comment::query()->whereKey($case->ids[0])->update(['masked_text' => $text.'猫']);
        Comment::query()->whereKey($case->ids[1])->update(['masked_text' => $text]);
    });
    $rows = invokeTool($case, 'search_comments')->assertOk()->json('data.comments');
    expect($rows[0]['text'])->toBe($text)->and($rows[0]['truncated'])->toBeFalse()
        ->and($rows[1]['text'])->toBe($text)->and($rows[1]['truncated'])->toBeTrue();
});

it('orders equal distances by id and skips themes without a centre and model', function () {
    $case = $this->case;
    $tie = themeIn($case->workspace, axis(0, 0.75));
    $empty = themeIn($case->workspace, axis(0));
    inWorkspace($case->workspace, fn () => Theme::query()->whereKey($empty)->update(['centre' => null, 'centre_model_id' => null, 'member_count' => 0]));
    // A comment that mentions the neighbour alone is not shared.
    inWorkspace($case->workspace, function () use ($case, $tie) {
        $part = Segment::query()->create(['comment_id' => $case->ids[3], 'ordinal' => 0, 'start_offset' => 0, 'end_offset' => 6, 'masked_text' => 'Parcel']);
        ThemeAssignment::query()->create(['segment_id' => $part->id, 'theme_id' => $tie, 'analysis_run_id' => AnalysisRun::query()->value('id')]);
    });
    $data = invokeTool($case, 'related_themes')->assertOk()->json('data');
    expect(array_column($data, 'id'))->toBe([$case->other, $tie])
        ->and(array_column($data, 'shared_comments'))->toBe([1, 0]);
    invokeTool($case, 'related_themes', ['theme_id' => $empty])->assertOk()->assertExactJson(['data' => []]);
});

it('refuses to read if a model event cancels the audit insert', function () {
    AuditEntry::creating(fn () => false);
    invokeTool($this->case, 'get_comment')->assertStatus(500);
    expect(everywhere('agent_runs')->value('tool_calls'))->toBe(0)
        ->and(everywhere('audit_log')->count())->toBe(0);
});

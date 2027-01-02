<?php

use App\Enums\AgentRunStatus;
use App\Investigations\Brief;
use App\Models\AuditEntry;
use App\Models\Comment;
use App\Models\Question;
use App\Workspaces\ZipStream;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../Support/export.php';
require_once __DIR__.'/../Support/tools.php';

it('downloads a private empty archive by workspace id and UTC date and only audits a GET', function () {
    $this->freezeTime();
    $owner = actor();
    inWorkspace($owner->workspace, fn () => $owner->workspace->update([
        'name' => 'Never in a file name', 'trend_factor' => 3.25, 'trend_minimum' => 19, 'retention_months' => 24,
    ]));
    $id = $owner->workspace->id;
    $uri = "api/v1/workspaces/{$id}/export";
    call($owner->token, 'HEAD', $uri)->assertOk()->assertContent('');
    expect(everywhere('audit_log')->count())->toBe(0);
    $response = call($owner->token, 'GET', $uri)->assertOk()
        ->assertHeader('Content-Type', 'application/zip')
        ->assertHeader('Content-Disposition', 'attachment; filename="workspace-'.$id.'-'.now('UTC')->toDateString().'.zip"')
        ->assertHeader('X-Content-Type-Options', 'nosniff');
    foreach (['private', 'no-store', 'no-cache', 'max-age=0'] as $directive) {
        expect($response->headers->get('Cache-Control'))->toContain($directive);
    }
    $files = exportFiles($response->streamedContent());
    expect($files['README.txt'])->toContain('UTF-8');
    expect(json_decode($files['workspace.jsonl'], true))->toBe([
        'id' => $id, 'name' => 'Never in a file name', 'trend_factor' => (float) $owner->workspace->trend_factor,
        'trend_minimum' => $owner->workspace->trend_minimum, 'retention_months' => 24,
    ]);
    unset($files['README.txt'], $files['workspace.jsonl']);
    expect(implode('', $files))->toBe('');
});

it('limits exports across tokens on top of the API budget', function () {
    config(['limits.exports.per_user' => 1, 'limits.api.per_token' => 2]);
    $owner = actor();
    $second = tokenFor($owner->workspace, $owner->user, canWrite: true);
    $uri = "api/v1/workspaces/{$owner->workspace->id}/export";
    call($owner->token, 'GET', $uri)->assertOk()->streamedContent();
    call($second->plainText, 'GET', $uri)->assertStatus(429)->assertHeader('Retry-After');
    call($owner->token, 'GET', 'api/v1/me')->assertOk();
    call($owner->token, 'GET', 'api/v1/me')->assertStatus(429);
    expect(everywhere('audit_log')->count())->toBe(1);
});

it('keeps secrets, people and foreign ids out of every unpacked file', function () {
    $foreign = actor();
    $marker = 987654321012345;
    inWorkspace($foreign->workspace, fn () => DB::table('sources')->insert([
        'workspace_id' => $foreign->workspace->id, 'id' => $marker, 'name' => 'Foreign marker',
    ]));
    commentIn($foreign->workspace, $marker, 'Foreign words');
    $case = investigation('Local');
    $owner = $case->owner;
    $invite = inviteTo($case->workspace, 'invited@example.test');
    $files = exportFiles(call($owner->token, 'GET', "api/v1/workspaces/{$case->workspace->id}/export")->assertOk()->streamedContent());
    $bytes = implode('', $files);
    expect($bytes)->toContain('Parcel Local', 'Delivery Local');
    $private = [
        (string) $marker, 'Foreign marker', 'Foreign words', 'external-Local', $owner->user->name,
        $owner->user->email, $owner->user->password, 'invited@example.test', $invite['plainText'],
        $invite['invitation']->prefix, $owner->token, $owner->prefix, $case->issued->plainText,
        $case->issued->token->token_hash, $case->issued->token->prefix,
        ...everywhere('comments')->pluck('dedup_key')->all(),
        ...everywhere('api_tokens')->pluck('token_hash')->all(),
    ];
    foreach ($private as $value) {
        expect(str_contains($bytes, $value))->toBeFalse();
    }
});

it('keeps deleted quotes out of both answers and drafts', function () {
    $case = investigation('Disappeared');
    $source = inWorkspace($case->workspace, function () use ($case) {
        $brief = exampleBrief($case);
        expect(Brief::store($case->run, $brief))->toBe(AgentRunStatus::AwaitingApproval);
        Question::query()->create([
            'masked_question' => 'What happened?', 'retrieval_mode' => 'keyword', 'outcome' => 'answered',
            'answer' => 'A delay.', 'citations' => [['claim' => 0] + $brief['evidence'][0]],
        ]);

        return Comment::query()->findOrFail($case->ids[0])->source_id;
    });
    $base = "api/v1/workspaces/{$case->workspace->id}";
    call($case->owner->token, 'DELETE', $base.'/sources/'.$source)->assertNoContent();
    $files = exportFiles(call($case->owner->token, 'GET', $base.'/export')->assertOk()->streamedContent());
    foreach (['questions.jsonl', 'investigations.jsonl'] as $file) {
        expect($files[$file])->toContain('"quote":null,"deleted":true')->not->toContain('Parcel Disappeared');
    }
});

it('fails before streaming if the audit is refused', function () {
    $owner = actor();
    AuditEntry::creating(fn () => false);
    call($owner->token, 'GET', "api/v1/workspaces/{$owner->workspace->id}/export")->assertServerError();
    expect(everywhere('audit_log')->count())->toBe(0);
});

it('omits the ZIP directory on a midstream error and releases the slot', function () {
    $owner = actor();
    $uri = "api/v1/workspaces/{$owner->workspace->id}/export";
    $failed = false;
    DB::listen(function (QueryExecuted $query) use (&$failed) {
        if (! $failed && str_contains($query->sql, 'from "themes"')) {
            $failed = true;
            throw new RuntimeException('fixture error');
        }
    });
    $bytes = call($owner->token, 'GET', $uri)->assertOk()->streamedContent();
    expect($failed)->toBeTrue()
        ->and($bytes)->toContain('comments.jsonl')->not->toContain("PK\x05\x06")->not->toContain('fixture error');
    exportFiles(call($owner->token, 'GET', $uri)->assertOk()->streamedContent());
});

it('breaks off at its deadline', function () {
    config(['limits.exports.seconds' => 1]);
    $owner = actor();
    $uri = "api/v1/workspaces/{$owner->workspace->id}/export";
    $slow = true;
    DB::listen(function (QueryExecuted $query) use (&$slow) {
        if ($slow && str_contains($query->sql, 'from "themes"')) {
            $slow = false;
            usleep(1_100_000);
        }
    });
    $limit = ini_get('max_execution_time');
    expect(call($owner->token, 'GET', $uri)->assertOk()->streamedContent())->toContain('comments.jsonl')->not->toContain("PK\x05\x06")
        ->and(ini_get('max_execution_time'))->toBe($limit);
    exportFiles(call($owner->token, 'GET', $uri)->assertOk()->streamedContent());
});

it('stops before an archive outgrows the classic format', function () {
    $later = hrtime(true) + 60_000_000_000;
    $write = function (ZipStream $zip, array $chunks): string {
        ob_start();
        try {
            $zip->file('a.txt', $chunks);
            $zip->finish();
        } finally {
            $bytes = ob_get_clean();
        }

        return $bytes;
    };
    expect($write(new ZipStream($later, 1000), ['short']))->toContain("PK\x05\x06");
    // One is too long before compression, the other after it.
    expect(fn () => $write(new ZipStream($later, 1000), array_fill(0, 11, str_repeat('a', 100))))->toThrow(RuntimeException::class, 'ZIP64')
        ->and(fn () => $write(new ZipStream($later, 1000), [random_bytes(990)]))->toThrow(RuntimeException::class, 'Cannot write');
});

it('gives every row once over several pages without a query for each', function () {
    $owner = actor();
    $workspace = $owner->workspace;
    $source = sourceIn($workspace);
    inWorkspace($workspace, function () use ($workspace, $source) {
        $id = $workspace->id;
        $models = [];
        foreach (['old', 'current'] as $revision) {
            $models[] = DB::table('models')->insertGetId(['task' => 'classify', 'name' => 'fixture', 'revision' => $revision, 'file_hash' => str_repeat('c', 64)]);
        }
        DB::table('workspaces')->where('id', $id)->update(['sentiment_model_id' => $models[1]]);
        $imports = [];
        foreach (['a', 'b'] as $hash) {
            $imports[] = DB::table('imports')->insertGetId(['workspace_id' => $id, 'source_id' => $source->id, 'file_hash' => str_repeat($hash, 64), 'status' => 'done']);
        }
        $rows = range(1, 401);
        $key = fn (int $n): string => hash('sha256', (string) $n);
        DB::table('comments')->insert(array_map(fn ($n) => ['workspace_id' => $id, 'source_id' => $source->id, 'masked_text' => "Comment {$n}", 'dedup_key' => $key($n)], $rows));
        $comments = DB::table('comments')->where('workspace_id', $id)->orderBy('id')->pluck('id')->all();
        foreach ($imports as $import) {
            DB::table('import_rows')->insert(array_map(fn ($n) => ['workspace_id' => $id, 'import_id' => $import, 'line_number' => $n, 'dedup_key' => $key($n), 'status' => 'stored'], $rows));
        }
        DB::table('segments')->insert(array_map(fn ($comment) => ['workspace_id' => $id, 'comment_id' => $comment, 'ordinal' => 0, 'start_offset' => 0, 'end_offset' => 7, 'masked_text' => 'Comment'], $comments));
        $segments = DB::table('segments')->where('workspace_id', $id)->pluck('id')->all();
        foreach ([['negative', $models[0]], ['positive', $models[1]]] as [$label, $model]) {
            $score = fn (array $of) => ['workspace_id' => $id, 'model_id' => $model, 'label' => $label, 'score' => 0.5] + $of;
            DB::table('sentiments')->insert(array_map(fn ($comment) => $score(['comment_id' => $comment]), $comments));
            DB::table('sentiments')->insert(array_map(fn ($segment) => $score(['segment_id' => $segment]), $segments));
        }
        DB::table('questions')->insert(array_map(fn ($n) => ['workspace_id' => $id, 'masked_question' => "Question {$n}", 'retrieval_mode' => 'keyword', 'outcome' => 'nothing_found'], $rows));
    });
    $first = inWorkspace($workspace, fn () => DB::table('imports')->where('workspace_id', $workspace->id)->min('id'));

    $response = call($owner->token, 'GET', "api/v1/workspaces/{$workspace->id}/export")->assertOk();
    $queries = 0;
    DB::listen(function () use (&$queries) {
        $queries++;
    });
    $files = exportFiles($response->streamedContent());
    expect($queries)->toBeLessThan(40);
    foreach (['comments', 'segments', 'questions'] as $name) {
        $ids = inWorkspace($workspace, fn () => DB::table($name)->where('workspace_id', $workspace->id)->orderBy('id')->pluck('id')->all());
        expect($ids)->toHaveCount(401)->and(array_column(exportRows($files, $name), 'id'))->toBe($ids);
    }
    expect(array_unique(array_column(exportRows($files, 'comments'), 'import_id')))->toBe([$first]);
    foreach (['comments', 'segments'] as $name) {
        expect(array_unique(array_column(array_column(exportRows($files, $name), 'sentiment'), 'label')))->toBe(['positive']);
    }
});

<?php

use App\Ask\AnswerAgent;
use App\Masking\ModelProvenance;
use App\Models\Comment;
use App\Models\Question;
use App\Models\Workspace;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Event;
use Tests\Support\StubModel;

beforeEach(function () {
    $this->artisan('migrate', ['--database' => 'migration'])->assertSuccessful();
    $this->bridge = stubBridge($transport);
    $this->transport = $transport;
    config(['embedding.model_manifest_dir' => embeddingManifest(), 'masking.retries' => 0]);
    $this->server = new StubModel;
    putenv('LLM_MODEL_REVISION='.str_repeat('1', 40));
    putenv('LLM_MODEL_SHA256='.str_repeat('2', 64));
    $this->folder = sys_get_temp_dir().'/answers-'.bin2hex(random_bytes(6));
    mkdir($this->folder);
    $this->output = $this->folder.'/out';
    foreach (['texts' => 'review', 'questions' => 'query', 'references' => 'query:0'] as $name => $id) {
        file_put_contents($this->folder.'/'.$name, json_encode(['id' => $id, 'text' => 'Parcel for Ada Lovelace']));
    }
    $this->answers = fn () => Artisan::call('evaluation:answer', [
        '--texts' => $this->folder.'/texts', '--questions' => $this->folder.'/questions',
        '--references' => $this->folder.'/references', '--output' => $this->output, '--model' => 'requested', '--scratch' => true,
    ]);
    $this->rows = fn () => array_map(fn ($line) => json_decode($line, true), file($this->output));
    $this->logs = [];
    Event::listen(MessageLogged::class, function ($event) {
        $this->logs[] = [$event->message, $event->context];
    });
});

afterEach(function () {
    $this->server->stop();
    putenv('LLM_MODEL_REVISION');
    putenv('LLM_MODEL_SHA256');
    asOwner()->statement('truncate table users, workspaces, models, jobs, failed_jobs restart identity cascade');
    foreach (glob($this->folder.'/*') as $path) {
        unlink($path);
    }
    rmdir($this->folder);
    expect(Artisan::output().json_encode($this->logs))->not->toMatch('/Parcel|Lovelace|PER\]|Mongoose|First claim|wrong quote/');
});

it('commits one masked corpus and records both forms in question order', function () {
    file_put_contents($this->folder.'/questions', "\n".json_encode(['id' => 'other', 'text' => 'Mongoose']), FILE_APPEND);
    Comment::created(function ($comment) {
        $claim = fn ($text, $quote) => ['text' => $text, 'citations' => [['id' => (string) $comment->id, 'quote' => $quote]]];
        $reply = StubModel::reply(['answered' => true, 'claims' => [
            $claim('First claim', 'Parcel'), $claim('Second claim', 'wrong quote'),
        ]], model: 'requested');
        $this->server->script($reply, $reply, $reply);
    });
    expect(($this->answers)())->toBe(0);
    $rows = ($this->rows)();
    $record = json_decode(file_get_contents($this->output.'.json'), true);
    expect(array_column($rows, 'id'))->toBe(['query', 'other', 'query', 'other', 'query', 'other'])
        ->and(array_column($rows, 'round'))->toBe([1, 1, 2, 2, 3, 3])
        ->and($rows[0]['score'])->toBeGreaterThan(0.99)
        ->and($rows[0]['read'])->toBe(['review'])
        ->and($rows[0]['writer'])->toBe('requested / '.AnswerAgent::VERSION)
        ->and($rows[0]['shown'])->toBe([['text' => 'First claim', 'citations' => [['id' => 'review', 'quote' => 'Parcel']]]])
        ->and($rows[0]['written'])->toBe([...$rows[0]['shown'], ['text' => 'Second claim', 'citations' => [['id' => 'review', 'quote' => 'wrong quote']]]])
        ->and($rows[0]['dropped'])->toBe(['invalid_quote' => 1])
        ->and($rows[1])->toMatchArray(['outcome' => 'nothing_found', 'score' => null, 'writer' => null, 'read' => [], 'shown' => [], 'written' => [], 'failure' => null])
        ->and($rows[0]['outcome'])->toBe('answered')
        ->and($record['models']['embed'])->toMatchArray(ModelProvenance::embed())
        ->and($record['models']['writer']['file_hash'])->toBe(str_repeat('2', 64))
        ->and($record['settings']['threshold'])->toBe(config('ask.thresholds.vector'))
        ->and($record['seconds']['rounds'])->toHaveCount(3)
        ->and($record['sha256']['answers'])->toBe(hash_file('sha256', $this->output))
        ->and(array_merge(...embedTextsSent($this->transport)))->toHaveCount(7)
        ->and(everywhere('questions')->count())->toBe(6);
    foreach (['.corpus' => 'review', '.references' => 'query:0'] as $suffix => $id) {
        expect(json_decode(file_get_contents($this->output.$suffix), true))->toBe(['id' => $id, 'text' => 'Parcel for [PER]']);
    }
});

it('keeps reader errors and continues', function (int $status, string $reason) {
    $ok = StubModel::reply(['answered' => false, 'claims' => []], model: 'requested');
    $bad = $status === 200 ? StubModel::reply(['answered' => true, 'claims' => []]) : ['status' => $status];
    $this->server->script($ok, $bad, $ok);
    expect(($this->answers)())->toBe(0);
    $rows = ($this->rows)();
    expect(array_column($rows, 'outcome'))->toBe(['no_claims', 'failed', 'no_claims'])
        ->and(array_column($rows, 'failure'))->toBe([null, $reason, null])
        ->and($rows[1]['score'])->toBeGreaterThan(0.99)
        ->and($rows[1]['written'])->toBe([])
        ->and($rows[1]['shown'])->toBe([]);
})->with([[408, 'model_slow'], [403, 'model_refused'], [200, 'model_invalid_answer']]);

it('stops without publishing on a service or storage failure and says why', function (string $stage, string $reason) {
    $ok = StubModel::reply(['answered' => false, 'claims' => []], model: 'requested');
    $this->server->script($ok, ['status' => $stage === 'busy' ? 503 : 500], $ok);
    match ($stage) {
        'not configured' => config(['ai.providers.openai-compatible.url' => '']),
        'mask' => $this->bridge->script(['ok', 'bad_span']),
        'embedding' => $this->bridge->embedScript(['ok', 'zero_vector']),
        'storage' => Question::saving(fn () => false),
        default => null,
    };
    expect(($this->answers)())->toBe(1)
        ->and(trim(Artisan::output()))->toBe($reason)
        ->and(glob($this->output.'*'))->toBe([])
        ->and(glob($this->folder.'/.answers-*'))->toBe([]);
})->with([
    ['unreachable', 'answer_failed model_unreachable round 2 query'],
    ['busy', 'answer_failed model_busy round 2 query'],
    ['not configured', 'answer_failed model_not_configured round 1 query'],
    ['mask', 'mask_failed RuntimeException query:0'],
    ['embedding', 'answer_failed InvalidVector round 1 query'],
    ['storage', 'answer_failed AnswerNotStored round 1 query'],
]);

it('refuses another workspace before sending text', function () {
    Workspace::factory()->create();
    expect(($this->answers)())->toBe(1)
        ->and(Artisan::output())->toContain('unsafe_database')
        ->and($this->transport->bodies)->toBe([])
        ->and(glob($this->output.'*'))->toBe([]);
});

it('withdraws companion files if the last name is taken', function () {
    Question::created(fn () => file_put_contents($this->output, 'existing'));
    $this->server->script(...array_fill(0, 3, StubModel::reply(['answered' => false, 'claims' => []])));
    expect(($this->answers)())->toBe(1)
        ->and(Artisan::output())->toContain('output_failed')
        ->and(file_get_contents($this->output))->toBe('existing')
        ->and(glob($this->output.'.*'))->toBe([]);
});

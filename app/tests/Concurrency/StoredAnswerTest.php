<?php

use App\Ask\AnswerNotStored;
use App\Ask\Ask;
use App\Ask\AskPlaces;
use App\Ask\MaskingFailed;
use App\Ask\ModelFailure;
use App\Comments\CommentFilter;
use App\Embedding\EmbeddingProcessor;
use App\Enums\Role;
use App\Jobs\RetainCommentsJob;
use App\Models\AnalysisRun;
use App\Models\AuditEntry;
use App\Models\Comment;
use App\Models\Question;
use App\Models\RegisteredModel;
use App\Models\Segment;
use App\Models\Sentiment;
use App\Models\ThemeAssignment;
use App\Support\WorkspaceContext;
use Carbon\CarbonImmutable;
use Citable\Retrieval\Answer\AnswerOutcome;
use Citable\Retrieval\Answer\Citation;
use Citable\Retrieval\Answer\Claim;
use Citable\Retrieval\Answer\Writer;
use Citable\Retrieval\Answer\WrittenAnswer;
use Citable\Retrieval\Exceptions\InvalidQuery;
use Citable\Retrieval\Exceptions\InvalidScope;
use Citable\Retrieval\Exceptions\InvalidVector;
use Citable\Retrieval\Exceptions\RerankFailed;
use Citable\Retrieval\Mode;
use Citable\Retrieval\Record\SearchRecord;
use Citable\Retrieval\Record\SearchRecorder;
use Citable\Retrieval\Retriever;
use Citable\Retrieval\Settings;
use Citable\Retrieval\Testing\ScriptedWriter;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Laravel\Ai\Events\AgentPrompted;
use Tests\Support\StubBridge;
use Tests\Support\StubModel;

require_once __DIR__.'/server.php';
require_once __DIR__.'/../Support/themes.php';

const RAW_ASK = 'Parcel questionMarker for privateMarker@example.test?';
const MASKED_ASK = 'Parcel questionMarker for [EMAIL]?';

beforeEach(function () {
    $this->artisan('migrate', ['--database' => 'migration'])->assertSuccessful();
    $this->owner = actor();
    $workspace = $this->owner->workspace;
    $this->questions = "api/v1/workspaces/{$workspace->id}/questions";
    $this->context = app(WorkspaceContext::class);
    $this->context->set($workspace->id);
    $this->bridge = stubBridge($transport);
    $this->transport = $transport;
    config(['embedding.model_manifest_dir' => embeddingManifest(), 'ask.search' => 'fused', 'ask.rerank' => true]);
    $this->source = sourceIn($workspace);
    $this->id = commentIn($workspace, $this->source, 'Parcel commentMarker was late.', attributes: ['rating' => 2, 'language' => 'en', 'labels' => ['channel' => 'post']])->id;
    $this->other = commentIn($workspace, sourceIn($workspace, 'Elsewhere'), 'Another parcel was damaged.', attributes: ['rating' => 3])->id;
    $result = app(EmbeddingProcessor::class)->run($workspace->id, microtime(true) + 30, microtime(true) + 50);
    expect($result[0])->toBe(EmbeddingProcessor::DONE);
    $transport->bodies = [];
    $this->server = new StubModel;
    $this->claim = ['citations' => [['id' => (string) $this->id, 'quote' => 'commentMarker was late']], 'text' => 'Delivery was late.'];
    $this->answer = ['answered' => true, 'claims' => [$this->claim]];
    $this->logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) {
        $this->logged[] = $event->message.' '.json_encode($event->context);
    });
});

afterEach(function () {
    if (isset($this->server)) {
        $this->server->stop();
    }
    asOwner()->statement('truncate table retrieval_searches, users, workspaces, models, jobs, failed_jobs restart identity cascade');
});

it('masks before every downstream call and stores only checked claims in one row', function () {
    $answer = $this->answer;
    $answer['claims'][] = ['citations' => [['id' => (string) $this->id, 'quote' => 'CommentMarker was late']], 'text' => 'discardMarker'];
    $answer['claims'][] = ['citations' => [['id' => (string) $this->id, 'quote' => 'Parcel']], 'text' => "Sent\r\nby\u{2028}post.\x01"];
    $this->server->script(StubModel::reply($answer));
    $levels = [];
    $this->transport->beforeSend(function () use (&$levels) {
        $levels['bridge'][] = DB::transactionLevel();
    });
    Event::listen(RequestSending::class, function () use (&$levels) {
        $levels['model'][] = DB::transactionLevel();
    });

    $filter = CommentFilter::fromValues(['rating' => '2', 'language' => 'en'], [['name' => 'channel', 'value' => 'post']]);
    $row = app(Ask::class)->answer(RAW_ASK, $filter);
    $record = DB::table('retrieval_searches')->sole();
    $hits = json_decode($record->results, true);
    $jobs = array_column(array_map(fn ($body) => json_decode($body, true), $this->transport->bodies), 'input', 'task');
    expect($levels['model'])->toBe([0])
        ->and(array_unique($levels['bridge']))->toBe([0])
        ->and(json_encode($jobs['redact']))->toContain('privateMarker')
        ->and($jobs['embed']['texts'])->toBe([MASKED_ASK])
        ->and($jobs['rerank']['query'])->toBe(MASKED_ASK)
        ->and($this->server->requests()[0]['body']['messages'][1]['content'])->toContain(MASKED_ASK)->not->toMatch('/privateMarker|damaged/')
        ->and($row->getAttributes())->toEqual(Question::query()->sole()->getAttributes())
        ->and($row->masked_question)->toBe(MASKED_ASK)
        ->and($row->filters)->toEqual($filter->applied())
        ->and($row->outcome)->toBe(AnswerOutcome::Answered)
        ->and($row->retrieval_mode)->toBe(Mode::FusedRerank)
        ->and($row->ranking_version)->toBe($record->ranking_version)
        ->and($row->retrieved_ids)->toBe([$this->id])->toBe(array_column($hits, 'key'))
        ->and($row->scores)->toBe(array_column($hits, 'score'))
        ->and($row->writer)->toBe('reported / ask-v1')
        ->and($row->answer)->toBe("Delivery was late.\nSent by post.")
        ->and($row->citations)->toEqual([
            ['claim' => 0, 'comment_id' => $this->id, 'quote' => 'commentMarker was late'],
            ['claim' => 1, 'comment_id' => $this->id, 'quote' => 'Parcel'],
        ])->and($row->check_results)->toEqual([
            'claim_bytes' => [18, 13], 'citation_numbers' => [1, 2], 'read_ids' => [$this->id],
            'dropped' => ['invalid_quote' => 1], 'threshold' => -3.347517967224121, 'deciding_score' => 1,
        ])
        ->and(substr_count($row->toJson(), 'commentMarker'))->toBe(1)
        ->and($row->toJson())->not->toMatch('/privateMarker|discardMarker/')
        ->and(json_encode([$record, $this->logged], JSON_THROW_ON_ERROR))->not->toMatch('/privateMarker|questionMarker|commentMarker|discardMarker/')
        ->and(DB::scalar("select to_regclass('retrieval_answers')"))->toBeNull();
});

it('keeps unmatched filter text out of every stored field', function (array $values, array $pairs) {
    $row = app(Ask::class)->answer(RAW_ASK, CommentFilter::fromValues($values, $pairs));
    expect($row->outcome)->toBe(AnswerOutcome::NothingFound)
        ->and($row->filters['label'])->toBe($pairs === [] ? [] : null)
        ->and($row->filters['language'])->toBeNull()
        ->and(json_encode([DB::table('questions')->sole(), DB::table('retrieval_searches')->sole()], JSON_THROW_ON_ERROR))->not->toContain('filterMarker')
        ->and($this->server->requests())->toBe([]);
})->with([
    'name' => [[], [['name' => 'filterMarker@example.test', 'value' => 'post']]],
    'value' => [[], [['name' => 'channel', 'value' => 'filterMarker@example.test']]],
    'case' => [[], [['name' => 'channel', 'value' => 'POST']]],
    'combined' => [['language' => 'filterMarker'], [['name' => 'channel', 'value' => 'post']]],
    'language alone' => [['language' => 'filterMarker'], []],
]);

it('records each decision including the threshold itself', function (string $case, AnswerOutcome $outcome, bool $called) {
    $data = $this->answer;
    $filter = null;
    if ($case === 'empty') {
        $filter = CommentFilter::fromValues([], [['name' => 'channel', 'value' => 'missing']]);
    } elseif ($case === 'under' || $case === 'equal') {
        config(['ask.thresholds.fused_rerank' => $case === 'under' ? 1.01 : 1.0]);
    } elseif ($case === 'declined') {
        $data['answered'] = false;
    } elseif ($case === 'dropped') {
        $data['claims'][0]['citations'][0]['quote'] = 'commentMarker  was late';
    }
    $this->server->script(StubModel::reply($data, model: null));
    $row = app(Ask::class)->answer(RAW_ASK, $filter);
    expect(Question::query()->sole()->id)->toBe($row->id)
        ->and($row->outcome)->toBe($outcome)
        ->and($row->writer)->toBe($called ? 'requested / ask-v1' : null)
        ->and($row->answer)->toBe($case === 'equal' ? 'Delivery was late.' : null)
        ->and($row->check_results['dropped'])->toBe($case === 'dropped' ? ['invalid_quote' => 1] : [])
        ->and($row->citations)->toHaveCount((int) ($case === 'equal'))
        ->and($row->lostEvidence())->toBeFalse()
        ->and($this->server->requests())->toHaveCount((int) $called);
})->with([
    'nothing' => ['empty', AnswerOutcome::NothingFound, false],
    'below' => ['under', AnswerOutcome::BelowThreshold, false],
    'at threshold' => ['equal', AnswerOutcome::Answered, true],
    'answered false' => ['declined', AnswerOutcome::NoClaims, true],
    'all dropped' => ['dropped', AnswerOutcome::NoClaims, true],
]);

it('uses the pinned thresholds, and answers from a vector search or a fused one without reranking', function (string $search, Mode $mode) {
    expect(config('ask.thresholds'))->toBe([
        'keyword' => null, 'vector' => 0.5441663484278704, 'fused' => 0.5441663484278704, 'fused_rerank' => -3.347517967224121,
    ])->and(config('retrieval.answer_timeout_ms'))->toBe(120000);
    // The web process has the registry and bridge, without the worker's model volume.
    config(['ask.search' => $search, 'ask.rerank' => $mode === Mode::Vector, 'embedding.model_manifest_dir' => '']);
    $this->server->script(StubModel::reply($this->answer));
    $row = app(Ask::class)->answer(RAW_ASK, CommentFilter::fromValues(['source' => (string) $this->source->id]));
    expect($row->retrieval_mode)->toBe($mode)
        ->and($row->check_results['threshold'])->toBe(0.5441663484278704)
        ->and($row->retrieved_ids)->toBe([$this->id])
        ->and($this->bridge->rerankSubmissions())->toBe(0);
})->with(['vector' => ['vector', Mode::Vector], 'fused' => ['fused', Mode::Fused]]);

it('decides a vector search by its own threshold and the similarity of the nearest comment', function (float $threshold, AnswerOutcome $outcome, int $calls) {
    // The other modes' thresholds would each decide the opposite.
    config(['ask.search' => 'vector', 'ask.thresholds' => ['vector' => $threshold, 'fused' => 1 - $threshold, 'fused_rerank' => 1 - $threshold]]);
    $this->server->script(StubModel::reply($this->answer));
    $row = app(Ask::class)->answer(RAW_ASK, CommentFilter::fromValues(['source' => (string) $this->source->id]));
    $record = DB::table('retrieval_searches')->sole();

    expect($row->outcome)->toBe($outcome)
        ->and($row->retrieved_ids)->toBe([$this->id])
        ->and($row->ranking_version)->toStartWith('vec-v1-')
        ->and($row->ranking_version)->toBe($record->ranking_version)
        ->and($row->check_results['threshold'])->toBe($threshold)
        ->and($row->check_results['deciding_score'])->toBe(json_decode($record->results, true)[0]['score'])
        ->and($row->check_results['deciding_score'])->toBeGreaterThan(0.05)->toBeLessThan(0.95)
        ->and($this->server->requests())->toHaveCount($calls);
})->with(['at or above' => [0.05, AnswerOutcome::Answered, 1], 'below' => [0.95, AnswerOutcome::BelowThreshold, 0]]);

it('refuses an outer transaction before masking', function () {
    expect(fn () => DB::transaction(fn () => app(Ask::class)->answer(RAW_ASK)))->toThrow(LogicException::class, 'inside a transaction')
        ->and($this->bridge->submissions())->toBe(0)
        ->and(Question::query()->count())->toBe(0);
});

it('leaves no question when the bridge or input fails', function (string $case, string $exception) {
    $filter = null;
    match ($case) {
        'missing' => $this->owner->workspace->forceFill(['embedding_model_id' => null])->save(),
        'wrong' => $this->bridge->reportEmbedModel('another'),
        'files' => config(['embedding.model_manifest_dir' => embeddingManifest('2')]),
        'mask' => $this->bridge->otherwise('bad_span'),
        'embed' => $this->bridge->embedScript(['wrong_dimensions']),
        'rerank' => $this->bridge->rerankScript(['refuse']),
        'words' => $filter = CommentFilter::fromValues(['q' => 'privateMarker']),
    };
    expect(fn () => app(Ask::class)->answer(RAW_ASK, $filter))->toThrow($exception)
        ->and($this->server->requests())->toBe([])
        ->and(Question::query()->count())->toBe(0)
        ->and(json_encode($this->logged, JSON_THROW_ON_ERROR))->not->toMatch('/privateMarker|questionMarker|commentMarker/');
})->with([
    ['missing', InvalidVector::class], ['wrong', InvalidVector::class], ['files', InvalidVector::class],
    ['mask', InvalidQuery::class], ['embed', InvalidVector::class], ['rerank', RerankFailed::class], ['words', InvalidScope::class],
]);

it('distinguishes a masking outage from invalid input', function (string $step) {
    if ($step === 'later') {
        config(['masking.job_timeout' => 0]);
    } else {
        $this->bridge->otherwise($step);
    }
    expect(fn () => app(Ask::class)->answer(RAW_ASK))->toThrow(MaskingFailed::class, 'The masking service is unavailable.')
        ->and(embedTextsSent($this->transport))->toBe([])
        ->and($this->server->requests())->toBe([])
        ->and(Question::query()->count())->toBe(0);
})->with(['busy', 'later', 'crashed', 'start_failed']);

it('reports a clean model failure and stores nothing', function (string $case, string $reason, int $calls) {
    $data = $this->answer;
    $data['claims'][0]['text'] = 'answerMarker';
    $step = StubModel::reply($data);
    switch ($case) {
        case 'unset':
            config(['ai.providers.openai-compatible.url' => '']);
            break;
        case 'timeout':
            config(['retrieval.answer_timeout_ms' => 200]);
            app()->forgetInstance(Settings::class);
            $step['delay'] = 1200;
            break;
        case 'cap':
            $step = StubModel::reply($data, 'length');
            break;
        case 'invalid':
            $step = StubModel::reply('{"answered":true,"claims":[{"text":"answerMarker"');
            break;
        case 'null':
            $step = StubModel::reply(null);
            break;
        case 'empty':
            $step = StubModel::reply([]);
            break;
        case 'contradiction':
            $step = StubModel::reply(['answered' => true, 'claims' => []]);
            break;
        case 'schema':
            $data['claims'][0]['citations'][0]['id'] = '99999999';
            $step = StubModel::reply($data);
            break;
        case 'refusal':
            $step['body']['choices'][0]['message']['refusal'] = 'answerMarker';
            break;
        default:
            $step = ['status' => (int) $case, 'headers' => ['Retry-After: 0']];
    }
    $this->server->script($step, $step);
    $before = ini_set('zend.exception_ignore_args', '0');
    try {
        expect(ini_get('zend.exception_ignore_args'))->toBe('0');
        app(Ask::class)->answer(RAW_ASK);
        $this->fail('Expected a model failure.');
    } catch (ModelFailure $failure) {
        expect($failure->reason)->toBe($reason)
            ->and($failure->getPrevious())->toBeNull()
            ->and($failure->getMessage())->toBe($reason);
        // PHPUnit passes this test and its raw fixtures to the runner.
        $trace = array_filter($failure->getTrace(), fn (array $frame): bool => ! in_array($this, $frame['args'] ?? [], true));
        $output = (string) $failure.json_encode($trace, JSON_THROW_ON_ERROR)
            .json_encode([$this->logged, DB::table('retrieval_searches')->get()], JSON_THROW_ON_ERROR);
        foreach (['privateMarker', 'questionMarker', 'commentMarker', 'answerMarker', 'invented-for-test', '127.0.0.1'] as $marker) {
            expect($output)->not->toContain($marker);
        }
    } finally {
        ini_set('zend.exception_ignore_args', $before);
    }
    expect($this->server->requests())->toHaveCount($calls)
        ->and(Question::query()->count())->toBe(0);
})->with([
    'no server' => ['unset', 'model_not_configured', 0],
    'http failure' => ['500', 'model_unreachable', 1],
    'busy' => ['429', 'model_busy', 1],
    'overloaded' => ['503', 'model_busy', 1],
    'slow' => ['timeout', 'model_slow', 1],
    'refused' => ['422', 'model_refused', 1],
    'too large twice' => ['413', 'model_refused', 2],
    'explicit refusal' => ['refusal', 'model_refused', 1],
    'cut short' => ['cap', 'model_invalid_answer', 1],
    'truncated' => ['invalid', 'model_invalid_answer', 1],
    'null' => ['null', 'model_invalid_answer', 1],
    'empty' => ['empty', 'model_invalid_answer', 1],
    'answered without claims' => ['contradiction', 'model_invalid_answer', 1],
    'unknown id' => ['schema', 'model_invalid_answer', 1],
]);

it('confines the stored row and rejects other outcomes', function () {
    $this->server->script(StubModel::reply($this->answer));
    $row = app(Ask::class)->answer(RAW_ASK);
    expect(fn () => DB::table('questions')->update(['outcome' => 'failed']))->toThrow(QueryException::class, '23514');
    $this->context->set(actor()->workspace->id);
    expect(Question::query()->find($row->id))->toBeNull()
        ->and(DB::table('questions')->count())->toBe(0)
        ->and(DB::table('questions')->where('id', $row->id)->update(['answer' => 'changed']))->toBe(0)
        ->and(fn () => DB::table('questions')->insert([
            'workspace_id' => $row->workspace_id, 'masked_question' => 'Test?', 'outcome' => 'nothing_found', 'retrieval_mode' => 'keyword',
        ]))->toThrow(QueryException::class, '42501');
});

it('removes just the deleted quotes and retains the words and surviving evidence', function () {
    $both = $this->answer;
    $both['claims'][0]['citations'][] = ['id' => (string) $this->other, 'quote' => 'Another parcel'];
    $this->server->script(StubModel::reply($this->answer), StubModel::reply($both));
    $lost = app(Ask::class)->answer(RAW_ASK);
    $kept = app(Ask::class)->answer(RAW_ASK);
    expect($lost->lostEvidence())->toBeFalse()->and($kept->citationDeleted(0))->toBeFalse();
    call($this->owner->token, 'DELETE', "api/v1/workspaces/{$this->owner->workspace->id}/sources/{$this->source->id}")->assertNoContent();
    $this->context->set($this->owner->workspace->id);
    expect($lost->refresh()->lostEvidence())->toBeTrue()
        ->and($lost->answer)->toBe('Delivery was late.')
        ->and($lost->citations)->toEqual([['claim' => 0, 'comment_id' => $this->id, 'quote' => null]])
        ->and($kept->refresh()->lostEvidence())->toBeFalse()
        ->and($kept->citationDeleted(0))->toBeTrue()
        ->and($kept->citationDeleted(1))->toBeFalse()
        ->and($kept->citations[1]['quote'])->toBe('Another parcel')
        ->and(Question::query()->get()->toJson())->not->toContain('commentMarker');
});

it('reads each question once when none of its citations belongs to the source', function () {
    $id = $this->owner->workspace->id;
    DB::insert("insert into comments (workspace_id, source_id, masked_text, dedup_key)
        select ?, ?, 'Parcel', lpad(n::text, 64, '0') from generate_series(1, 1000) n", [$id, $this->source->id]);
    DB::insert("insert into questions (workspace_id, masked_question, retrieval_mode, outcome, citations, answer)
        select ?, 'Parcel?', 'keyword', 'answered', ?::jsonb, 'Damaged' from generate_series(1, 100)",
        [$id, json_encode([['claim' => 0, 'comment_id' => $this->other, 'quote' => 'damaged']])]);
    asOwner()->statement('analyze comments, questions');
    $plan = '';
    DB::listen(function ($query) use (&$plan) {
        if (str_starts_with($query->sql, 'select * from "questions"') && str_contains($query->sql, 'for update')) {
            $plan = implode("\n", array_column(DB::select('explain (analyze, timing off) '.$query->sql, $query->bindings), 'QUERY PLAN'));
        }
    });
    call($this->owner->token, 'DELETE', "api/v1/workspaces/{$id}/sources/{$this->source->id}")->assertNoContent();
    expect($plan)->toMatch('/Function Scan on jsonb_.*loops=100[)]/')
        ->and($plan)->toMatch('/Index (Only )?Scan using [^ ]+ on comments .*loops=100[)]/')
        ->and($plan)->toContain('id = citation.comment_id');
});

it('clears two quotes from distinct comments of one deleted source', function () {
    $workspace = $this->owner->workspace;
    $second = commentIn($workspace, $this->source, 'Parcel arrived late again.');
    app(EmbeddingProcessor::class)->run($workspace->id, microtime(true) + 30, microtime(true) + 50);
    $answer = $this->answer;
    $answer['claims'][0]['citations'][] = ['id' => (string) $second->id, 'quote' => 'late again'];
    $this->server->script(StubModel::reply($answer));
    $row = app(Ask::class)->answer(RAW_ASK);
    expect(array_column($row->citations, 'quote'))->toBe(['commentMarker was late', 'late again']);
    call($this->owner->token, 'DELETE', "api/v1/workspaces/{$workspace->id}/sources/{$this->source->id}")->assertNoContent();
    $this->context->set($workspace->id);
    expect($row->refresh()->citations)->toEqual([
        ['claim' => 0, 'comment_id' => $this->id, 'quote' => null],
        ['claim' => 0, 'comment_id' => $second->id, 'quote' => null],
    ])->and($row->lostEvidence())->toBeTrue();
});

it('reports a storage failure without text when the workspace remains locked', function () {
    $this->server->script(StubModel::reply($this->answer));
    $owner = asOwner();
    Event::listen(AgentPrompted::class, function () use ($owner) {
        $owner->beginTransaction();
        $owner->select("select set_config('app.workspace_id', ?, true)", [(string) $this->owner->workspace->id]);
        $owner->select('select id from workspaces where id = ? for update', [$this->owner->workspace->id]);
    });
    $before = ini_set('zend.exception_ignore_args', '0');
    DB::statement("set lock_timeout = '50ms'");
    try {
        app(Ask::class)->answer(RAW_ASK);
        $this->fail('Expected the workspace lock to time out.');
    } catch (AnswerNotStored $failure) {
        $trace = array_filter($failure->getTrace(), fn (array $frame): bool => ! in_array($this, $frame['args'] ?? [], true));
        expect($failure->getMessage())->toBe('The answer could not be stored.')
            ->and($failure->getPrevious())->toBeNull()
            ->and((string) $failure.json_encode($trace, JSON_THROW_ON_ERROR))->not->toMatch('/privateMarker|questionMarker|commentMarker|Delivery was late/');
    } finally {
        ini_set('zend.exception_ignore_args', $before);
        $owner->rollBack();
        DB::statement('reset lock_timeout');
    }
    expect(Question::query()->count())->toBe(0)
        ->and(DB::transactionLevel())->toBe(0);
});

it('serialises recording and deletion in both orders', function (bool $deleteFirst) {
    $this->server->script(StubModel::reply($this->answer));
    $budget = 500;
    config(['retrieval.timeout_ms' => $budget]);
    app()->forgetInstance(Settings::class);
    $before = DB::scalar('show statement_timeout');
    Question::saving(function () {
        expect(DB::scalar('show statement_timeout'))->toBe('30s');
    });
    $process = proc_open([
        PHP_BINARY, __DIR__.'/delete_source_worker.php', $this->owner->workspace->id, $this->source->id,
        $deleteFirst ? DB::scalar('select pg_backend_pid()') : 0, $budget + 100,
    ], [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pipes, base_path(), concurrencyEnvironment() + getenv());
    try {
        $line = fn () => trim((string) concurrencyLine($pipes[1], 10));
        $worker = (int) $line();
        expect($worker)->toBeGreaterThan(0);
        if ($deleteFirst) {
            Event::listen(AgentPrompted::class, function () use ($pipes, $line) {
                fwrite($pipes[0], "delete\n");
                expect($line())->toBe('deleted');
            });
        } else {
            DB::listen(function ($query) use ($pipes, $worker) {
                if (! str_contains($query->sql, 'from "retrieval_searches"')) {
                    return;
                }
                fwrite($pipes[0], "delete\n");
                $until = microtime(true) + 3;
                do {
                    $waiting = DB::scalar('select pg_backend_pid() = any(pg_blocking_pids(?))', [$worker]);
                } while (! $waiting && microtime(true) < $until);
                expect($waiting)->toBeTrue();
            });
        }

        $row = app(Ask::class)->answer(RAW_ASK);
        if ($deleteFirst) {
            expect($line())->toBe('blocked')
                ->and($row->lostEvidence())->toBeTrue()
                ->and($row->toJson())->not->toContain('commentMarker');
        }
        expect(DB::scalar('show statement_timeout'))->toBe($before)
            ->and($line())->toBe('committed')
            ->and($row->refresh()->lostEvidence())->toBeTrue()
            ->and($row->answer)->toBe('Delivery was late.');
    } finally {
        foreach ($pipes as $pipe) {
            fclose($pipe);
        }
        proc_close($process);
    }
})->with(['deletion first' => true, 'recording first' => false]);

// The shipped default and its threshold. The stub's vectors are noise, so both comments get the question's own.
function askByVector(object $test): void
{
    config(['ask.search' => 'vector']);
    expect(DB::table('embeddings')->whereIn('comment_id', [$test->id, $test->other])
        ->update(['embedding' => '['.implode(',', StubBridge::vectorOf(MASKED_ASK)).']']))->toBe(2);
}

function checkQuestionFigures(object $actor, array $data, array $cited, array $read, ?array $inFilters): void
{
    $base = "api/v1/workspaces/{$actor->workspace->id}/comments";
    foreach (['cited' => $cited, 'read' => $read, 'in_filters' => $inFilters] as $part => $expected) {
        $figure = $data['figures'][$part];
        if ($expected === null) {
            expect($figure)->toBe(['count' => 0, 'query' => null]);

            continue;
        }
        expect($figure['count'])->toBe(count($expected), $part)
            ->and($figure['query'])->toBeString();
        $ids = [];
        $cursor = null;
        do {
            $page = call($actor->token, 'GET', $base.'?'.$figure['query'].'&per_page=1&cursor='.urlencode((string) $cursor))->assertOk();
            $page->assertJsonPath('meta.total', count($expected));
            if ($part !== 'in_filters') {
                $page->assertJsonPath('meta.query.question', $data['id'])->assertJsonPath('meta.query.part', $part);
            }
            array_push($ids, ...array_column($page->json('data'), 'id'));
            $cursor = $page->json('meta.next_cursor');
        } while ($cursor !== null && count($ids) <= count($expected));
        expect($ids)->toBe($expected, $part);
    }
}

it('serves exact claims and shared citations through deletion', function () {
    askByVector($this);
    $viewer = actor(Role::Viewer, $this->owner->workspace);
    $editor = actor(Role::Editor, $this->owner->workspace);
    $this->context->set($viewer->workspace->id);
    Comment::query()->whereKey($this->id)->update(['commented_at' => '2026-11-02 09:00:00']);
    $late = new Citation($this->id, 'commentMarker was late');
    $parcel = new Citation($this->id, 'Parcel');
    $writer = new ScriptedWriter(new WrittenAnswer('scripted', [
        new Claim("Târziu.\nAgain.", [$late, $parcel, $late]),
        new Claim("  A second\r\nclaim. ", [$late]),
    ]));
    $this->app->instance(Writer::class, $writer);
    $post = call($editor->token, 'POST', $this->questions, ['question' => RAW_ASK])->assertCreated();
    $data = $post->json('data');
    $url = $this->questions.'/'.$data['id'];
    $claims = [
        ['text' => "Târziu.\nAgain.", 'citations' => [1, 2]],
        ['text' => "  A second\r\nclaim. ", 'citations' => [1]],
    ];
    $citation = ['comment_id' => $this->id, 'date' => '2026-11-02T09:00:00Z', 'rating' => 2, 'source_name' => 'Reviews', 'deleted' => false];
    expect($data['claims'])->toBe($claims)
        ->and($data['citations'])->toEqual([['number' => 1, 'quote' => 'commentMarker was late'] + $citation, ['number' => 2, 'quote' => 'Parcel'] + $citation])
        ->and($data['masked_question'])->toBe(MASKED_ASK)
        ->and($data['retrieval_mode'])->toBe('vector')
        ->and($data['outcome'])->toBe('answered')
        ->and($data['confidence'])->toBe('high')
        ->and($data['lost_evidence'])->toBeFalse()
        ->and($writer->calls()[0]['question'])->toBe(MASKED_ASK)
        ->and($post->getContent())->not->toContain('privateMarker');
    call($viewer->token, 'GET', $url)->assertOk()->assertExactJson(['data' => $data]);
    $row = inWorkspace($viewer->workspace, fn () => Question::query()->sole());
    $audit = inWorkspace($viewer->workspace, fn () => AuditEntry::query()->where('action', 'question.asked')->sole());
    expect([$audit->subject_type, $audit->subject_id, $audit->user_id])->toBe(['question', $row->id, $editor->user->id]);
    expect($row->id)->toBe($data['id'])->and($row->masked_question)->toBe(MASKED_ASK)
        ->and($row->toJson())->not->toContain('privateMarker');
    checkQuestionFigures($viewer, $data, [$this->id], [$this->id, $this->other], [$this->id, $this->other]);

    call($this->owner->token, 'DELETE', "api/v1/workspaces/{$viewer->workspace->id}/sources/{$this->source->id}")->assertNoContent();
    $after = call($viewer->token, 'GET', $url)->assertOk()->json('data');
    expect($after['claims'])->toBe($claims)->and($after['lost_evidence'])->toBeTrue()
        ->and(array_column($after['citations'], 'number'))->toBe([1, 2])
        ->and(array_column($after['citations'], 'quote'))->toBe([null, null])
        ->and(array_column($after['citations'], 'deleted'))->toBe([true, true])
        ->and(json_encode([$after, $this->logged]))->not->toMatch('/privateMarker|commentMarker/');
    checkQuestionFigures($viewer, $after, [], [$this->other], [$this->other]);
});

it('opens every cited comment and keeps the rest of an answer that loses one source', function () {
    askByVector($this);
    $this->app->instance(Writer::class, new ScriptedWriter(new WrittenAnswer('scripted', [
        new Claim('Parcels were late and damaged.', [new Citation($this->id, 'late'), new Citation($this->other, 'damaged')]),
    ])));
    $data = call($this->owner->token, 'POST', $this->questions, ['question' => RAW_ASK])->assertCreated()->json('data');
    $comments = "api/v1/workspaces/{$this->owner->workspace->id}/comments/";
    expect(array_column($data['citations'], 'comment_id'))->toBe([$this->id, $this->other]);
    foreach ($data['citations'] as $citation) {
        $text = call($this->owner->token, 'GET', $comments.$citation['comment_id'])->assertOk()->getContent();
        expect($text)->toContain($citation['quote']);
    }

    call($this->owner->token, 'DELETE', "api/v1/workspaces/{$this->owner->workspace->id}/sources/{$this->source->id}")->assertNoContent();
    $after = call($this->owner->token, 'GET', $this->questions.'/'.$data['id'])->assertOk()->json('data');
    expect($after['lost_evidence'])->toBeFalse()
        ->and($after['claims'])->toBe($data['claims'])
        ->and(array_column($after['citations'], 'number'))->toBe([1, 2])
        ->and(array_column($after['citations'], 'deleted'))->toBe([true, false])
        ->and(array_column($after['citations'], 'quote'))->toBe([null, 'damaged']);
    checkQuestionFigures($this->owner, $after, [$this->other], [$this->other], [$this->other]);
});

it('follows the filtered comments after an import and a theme edit', function () {
    askByVector($this);
    config(['limits.api.per_token' => 200, 'limits.api.per_user' => 200]);
    $workspace = $this->owner->workspace;
    $this->app->instance(Writer::class, new ScriptedWriter);
    $model = DB::table('workspaces')->where('id', $workspace->id)->value('embedding_model_id');
    $part = segmentIn($workspace, 'Parcel', axis(0));
    $theme = themeFrom($workspace, [$part]);
    $about = DB::table('segments')->where('id', $part)->value('comment_id');
    $into = themeFrom($workspace, [segmentIn($workspace, 'Desk', axis(1))]);
    // The helpers place themes under a model of their own; the question needs the one the bridge serves.
    DB::table('workspaces')->where('id', $workspace->id)->update(['embedding_model_id' => $model]);
    // The search compares whole comments, and the helper gives this one a vector for its part only.
    DB::insert('insert into embeddings (workspace_id, comment_id, window_ordinal, model_id, embedding)
        select workspace_id, ?, 0, model_id, embedding from embeddings where comment_id = ?', [$about, $this->id]);
    $ask = fn (array $filter) => call($this->owner->token, 'POST', $this->questions, ['question' => RAW_ASK] + $filter)->assertCreated()->json('data');
    $listed = fn (string $query) => array_column(call($this->owner->token, 'GET', "api/v1/workspaces/{$workspace->id}/comments?{$query}")->assertOk()->json('data'), 'id');
    $follow = function (array $data) use ($listed): array {
        $now = call($this->owner->token, 'GET', $this->questions.'/'.$data['id'])->assertOk()->json('data');
        $ids = $listed($data['figures']['in_filters']['query']);
        checkQuestionFigures($this->owner, $now, [], $listed($data['figures']['read']['query']), $ids);

        return $ids;
    };
    $rated = $ask(['rating' => 2]);
    $themed = $ask(['theme' => $theme->id]);
    expect($follow($rated))->toBe([$this->id])->and($follow($themed))->toBe([$about])
        ->and($listed($rated['figures']['read']['query']))->toBe([$this->id])
        ->and($listed($themed['figures']['read']['query']))->toBe([$about]);

    $later = commentIn($workspace, $this->source, 'Parcel came later.', attributes: ['rating' => 2])->id;
    expect($follow($rated))->toEqualCanonicalizing([$this->id, $later]);

    embeddingModelOf($workspace);
    call($this->owner->token, 'POST', themeUrl($this->owner, $theme->id).'/merge', ['version' => $theme->version, 'into' => $into->id, 'into_version' => $into->version])->assertOk();
    expect($follow($themed))->toBe([])
        ->and($listed($themed['figures']['read']['query']))->toBe([$about]);
});

it('pages decisions newest first and distinguishes a skipped writer from a refusal', function () {
    askByVector($this);
    $writer = new ScriptedWriter;
    $this->app->instance(Writer::class, $writer);
    $editor = actor(Role::Editor, $this->owner->workspace);
    $post = fn () => call($editor->token, 'POST', $this->questions, ['question' => RAW_ASK])->assertCreated()->json('data');
    config(['ask.thresholds.vector' => 1.01, 'ask.bands.vector' => [1.1, 1.2]]);
    $below = $post();
    expect($below['outcome'])->toBe('below_threshold')->and($writer->calls())->toBe([]);
    $both = [$this->id, $this->other];
    checkQuestionFigures($this->owner, $below, [], [], $both);
    config(['ask.thresholds.vector' => 0.5]);
    $declined = $post();
    expect($declined['outcome'])->toBe('no_claims')->and($writer->calls())->toHaveCount(1);
    checkQuestionFigures($this->owner, $declined, [], $both, $both);
    $cursor = '';
    foreach ([$declined, $below] as $index => $question) {
        $row = array_intersect_key($question, array_flip(['id', 'masked_question', 'outcome', 'feedback', 'created_at']));
        $page = call($this->owner->token, 'GET', $this->questions.'?per_page=1'.$cursor)->assertOk()
            ->assertJsonPath('meta.total', 2)->assertJsonPath('meta.per_page', 1);
        expect($page->json('data'))->toEqual([$row])->and($row['created_at'])->toEndWith('Z')
            ->and($question['claims'])->toBe([])->and($question['citations'])->toBe([])
            ->and($question['confidence'])->toBeNull()->and($question['lost_evidence'])->toBeFalse()
            ->and($page->json('meta.next_cursor') === null)->toBe($index === 1);
        $cursor = '&cursor='.urlencode((string) $page->json('meta.next_cursor'));
    }
    call($this->owner->token, 'GET', $this->questions.'?cursor=bad')->assertJsonValidationErrors('cursor');
});

it('links every applied question filter to the current comments', function () {
    askByVector($this);
    config(['limits.api.per_token' => 200, 'limits.api.per_user' => 200]);
    $workspace = $this->owner->workspace;
    $comment = Comment::query()->findOrFail($this->id);
    $comment->update(['commented_at' => '2026-11-02 23:59:59', 'labels' => ['a]b' => ' post & + ']]);
    $import = DB::table('imports')->insertGetId([
        'workspace_id' => $workspace->id, 'source_id' => $this->source->id, 'file_hash' => str_repeat('a', 64), 'status' => 'done',
    ]);
    DB::table('import_rows')->insert([
        'workspace_id' => $workspace->id, 'import_id' => $import, 'line_number' => 1, 'dedup_key' => $comment->dedup_key, 'status' => 'stored',
    ]);
    $theme = DB::table('themes')->insertGetId(['workspace_id' => $workspace->id, 'name' => 'Delivery', 'status' => 'active', 'named_by' => 'model']);
    $model = RegisteredModel::query()->create(['task' => 'classify', 'name' => 'test', 'revision' => 'r', 'file_hash' => 'h']);
    $workspace->forceFill(['sentiment_model_id' => $model->id])->save();
    $run = AnalysisRun::query()->create(['kind' => 'themes_group', 'status' => 'succeeded']);
    $part = Segment::query()->create(['comment_id' => $comment->id, 'ordinal' => 0, 'start_offset' => 0, 'end_offset' => 6, 'masked_text' => 'Parcel']);
    ThemeAssignment::query()->create(['theme_id' => $theme, 'segment_id' => $part->id, 'analysis_run_id' => $run->id]);
    Sentiment::query()->create(['segment_id' => $part->id, 'model_id' => $model->id, 'label' => 'negative', 'score' => 1]);
    $this->app->instance(Writer::class, new ScriptedWriter(new WrittenAnswer('scripted', [new Claim('Late.', [new Citation($this->id, 'late')])])));
    $filters = [
        'source' => $this->source->id, 'import' => $import, 'from' => '2026-11-02', 'to' => '2026-11-02',
        'rating' => 2, 'language' => 'en', 'theme' => $theme, 'theme_sentiment' => 'negative',
        'label' => [['name' => 'a]b', 'value' => ' post & + ']],
    ];
    $only = [$this->id];
    foreach ([...array_keys($filters), 'all'] as $key) {
        $sent = $key === 'all' ? $filters : [$key => $filters[$key]];
        if ($key === 'theme_sentiment') {
            $sent['theme'] = $theme;
        }
        $data = call($this->owner->token, 'POST', $this->questions, ['question' => RAW_ASK] + $sent)->assertCreated()->json('data');
        expect(array_intersect_key($data['filters'], $sent))->toEqual($sent);
        checkQuestionFigures($this->owner, $data, $only, $only, $only);
    }
    inWorkspace($workspace, fn () => Comment::query()->whereKey($this->id)->update(['rating' => 5]));
    $after = call($this->owner->token, 'GET', $this->questions.'/'.$data['id'])->assertOk()->json('data');
    checkQuestionFigures($this->owner, $after, $only, $only, []);
});

it('never widens an unmatched typed filter or stores its text', function () {
    askByVector($this);
    foreach ([['language' => 'hiddenMarker'], ['labels' => [['name' => 'channel', 'value' => 'hiddenMarker']]]] as $filter) {
        $post = call($this->owner->token, 'POST', $this->questions, ['question' => RAW_ASK] + $filter)->assertCreated();
        $data = $post->json('data');
        expect($data['outcome'])->toBe('nothing_found')->and($data['filters']['language'])->toBeNull()
            ->and($data['filters']['label'])->toBe(isset($filter['labels']) ? null : []);
        checkQuestionFigures($this->owner, $data, [], [], null);
        call($this->owner->token, 'GET', $this->questions.'/'.$data['id'])->assertExactJson(['data' => $data]);
        $stored = inWorkspace($this->owner->workspace, fn () => [DB::table('questions')->get(), DB::table('retrieval_searches')->get()]);
        expect(json_encode([$stored, $data, $this->logged]))->not->toMatch('/hiddenMarker|privateMarker/');
    }
});

it('limits read to the comments in the successful prompt', function () {
    askByVector($this);
    Comment::query()->whereKey($this->other)->update(['masked_text' => str_repeat('x', 3000).' Parcel']);
    $this->server->script(['status' => 413], StubModel::reply($this->answer));
    $data = call($this->owner->token, 'POST', $this->questions, ['question' => RAW_ASK])->assertCreated()->json('data');
    $requests = $this->server->requests();
    expect($requests)->toHaveCount(2)
        ->and($requests[0]['body']['messages'][1]['content'])->toContain(str_repeat('x', 3000))
        ->and($requests[1]['body']['messages'][1]['content'])->not->toContain('xxxx');
    checkQuestionFigures($this->owner, $data, [$this->id], [$this->id], [$this->id, $this->other]);
});

function expectQuestionFailure(object $test, string $code, int $status = 503, array $fields = []): void
{
    $before = count($test->logged);
    $response = call($test->owner->token, 'POST', $test->questions, $fields + ['question' => RAW_ASK]);
    $response->assertStatus($status)->assertExactJson(['code' => $code]);
    $lines = array_filter(array_slice($test->logged, $before), fn (string $line): bool => str_contains($line, '"code":"'.$code.'"'));
    expect($lines)->toHaveCount($status === 503 ? 1 : 0);
    $test->context->set($test->owner->workspace->id);
    expect(Question::query()->count())->toBe(0)
        ->and(json_encode([$test->logged, $response->json()]))->not->toMatch('/privateMarker|questionMarker|commentMarker|answerMarker/');
}

it('rejects invalid questions and wide filters before masking', function () {
    foreach ([" \u{2004}", "bad\0text", 7] as $input) {
        expectQuestionFailure($this, 'invalid_question', 422, ['question' => $input]);
    }
    foreach ([['q' => 'privateMarker'], ['part' => 'read'], ['theme_sentiment' => 'mixed'], ['from' => 'tomorrow'],
        ['label' => [['name' => 'secret', 'value' => []]]], ['source' => [1]], ['rating' => true]] as $fields) {
        expectQuestionFailure($this, 'invalid_fields', 422, $fields);
    }
    expectQuestionFailure($this, 'question_too_long', 422, ['question' => str_repeat('é', 513)]);
    config(['masking.max_text_chars' => 100]);
    expectQuestionFailure($this, 'question_too_long', 422, ['question' => str_repeat('é', 101)]);
    DB::insert("insert into comments (workspace_id, source_id, masked_text, dedup_key, labels)
        select ?, ?, 'Parcel', lpad(n::text, 64, '0'), ?::jsonb from generate_series(1, 100) n",
        [$this->owner->workspace->id, $this->source->id, '{"channel":"post"}']);
    expectQuestionFailure($this, 'filter_too_broad', 422, ['label' => [['name' => 'channel', 'value' => 'post']]]);
    DB::insert("insert into segments (workspace_id, comment_id, ordinal, start_offset, end_offset, masked_text)
        select workspace_id, id, 0, 0, 6, 'Parcel' from comments where workspace_id = ? and source_id = ?",
        [$this->owner->workspace->id, $this->source->id]);
    expectQuestionFailure($this, 'filter_too_broad', 422, ['theme' => 'none']);
    expect($this->bridge->submissions())->toBe(0);
    $this->app->instance(Writer::class, new ScriptedWriter);
    call($this->owner->token, 'POST', $this->questions, ['question' => str_repeat('é', 100)])->assertCreated();
});

it('maps bridge and search failures without leaking the request', function () {
    $this->bridge->otherwise('bad_span');
    expectQuestionFailure($this, 'question_unmaskable', 422);
    $this->bridge->otherwise('crashed');
    expectQuestionFailure($this, 'masking_failed');
    $this->bridge->otherwise('ok');
    $this->bridge->embedScript(['wrong_dimensions']);
    expectQuestionFailure($this, 'embedding_failed');
    $this->bridge->rerankScript(['refuse']);
    expectQuestionFailure($this, 'rerank_failed');
    $this->app->instance(SearchRecorder::class, new class implements SearchRecorder
    {
        public function record(SearchRecord $record): void
        {
            throw new PDOException('questionMarker');
        }
    });
    app()->forgetInstance(Retriever::class);
    expectQuestionFailure($this, 'search_failed');
    $this->owner->workspace->forceFill(['embedding_model_id' => null])->save();
    expectQuestionFailure($this, 'no_embedding_model', 409);
    config(['retrieval.timeout_ms' => 0]);
    app()->forgetInstance(Settings::class);
    app()->forgetInstance(Retriever::class);
    expectQuestionFailure($this, 'search_not_configured');
});

it('gives up on a blocked read before masking and logs only its state', function () {
    config(['retrieval.timeout_ms' => 200]);
    app()->forgetInstance(Settings::class);
    // On the driver, so the application's own count of open transactions stays at none.
    $owner = asOwner()->getPdo();
    $owner->beginTransaction();
    $started = microtime(true);
    try {
        $owner->exec('lock table comments in access exclusive mode');
        expectQuestionFailure($this, 'search_failed', fields: ['language' => 'hiddenMarker']);
    } finally {
        $owner->rollBack();
    }
    expect(microtime(true) - $started)->toBeLessThan(3.0)
        ->and($this->bridge->submissions())->toBe(0)
        ->and(implode("\n", $this->logged))->toContain('"sqlstate":"57014"')->not->toContain('hiddenMarker');
});

it('names the state of a refused storage statement and nothing else', function () {
    $this->app->instance(Writer::class, new ScriptedWriter);
    Question::saving(fn () => DB::select('select 1/0 as "questionMarker"'));
    expectQuestionFailure($this, 'answer_not_stored');
    expect(implode("\n", $this->logged))->toContain('"sqlstate":"22012"');
});

it('returns only fixed model and storage failure codes', function () {
    foreach ([500 => 'model_unreachable', 429 => 'model_busy', 408 => 'model_slow', 422 => 'model_refused'] as $status => $code) {
        $this->server->script(['status' => $status, 'body' => ['error' => 'answerMarker']]);
        expectQuestionFailure($this, $code);
    }
    $this->server->script(StubModel::reply('answerMarker'));
    expectQuestionFailure($this, 'model_invalid_answer');
    config(['ai.providers.openai-compatible.url' => '']);
    expectQuestionFailure($this, 'model_not_configured');
    $this->app->instance(Writer::class, new ScriptedWriter);
    Question::saving(fn () => false);
    expectQuestionFailure($this, 'answer_not_stored');
});

it('keeps an unexpected question fault a private server error', function () {
    Question::saving(fn () => throw new LogicException('questionMarker commentMarker answerMarker'));
    $this->app->instance(Writer::class, new ScriptedWriter);
    call($this->owner->token, 'POST', $this->questions, ['question' => RAW_ASK])
        ->assertStatus(500)->assertExactJson(['message' => 'Server Error']);
    expect(json_encode($this->logged))->not->toMatch('/privateMarker|questionMarker|commentMarker|answerMarker/')
        ->and(inWorkspace($this->owner->workspace, fn () => Question::query()->count()))->toBe(0);
});

it('checks the bearer under the recording locks after the writer returns', function () {
    askByVector($this);
    $locks = [];
    DB::listen(function ($query) use (&$locks) {
        if (preg_match('/from "(workspaces|memberships|api_tokens)".* for update$/', $query->sql, $match)) {
            $locks[] = $match[1];
        }
    });
    foreach (['revoked_at' => now(), 'expires_at' => now()->subMinute()] as $field => $time) {
        $token = tokenFor($this->owner->workspace, $this->owner->user, canWrite: true);
        $this->app->instance(Writer::class, new ScriptedWriter(function () use ($token, $field, $time, &$locks) {
            $locks = [];
            DB::table('api_tokens')->where('id', $token->token->id)->update([$field => $time]);

            return new WrittenAnswer('scripted', []);
        }));
        call($token->plainText, 'POST', $this->questions, ['question' => RAW_ASK])->assertUnauthorized();
        expect($locks)->toBe(['workspaces', 'memberships', 'api_tokens'])
            ->and(inWorkspace($this->owner->workspace, fn () => Question::query()->count()))->toBe(0);
    }
});

it('refuses a viewer before masking and any service call', function () {
    $this->app->instance(Writer::class, $writer = new ScriptedWriter);
    $viewer = actor(Role::Viewer, $this->owner->workspace);
    // With the person's place taken, a check made any later would answer that Ask is busy.
    app(AskPlaces::class)->run($viewer->user->id, function () use ($viewer) {
        call($viewer->token, 'POST', $this->questions, ['question' => RAW_ASK])->assertForbidden();

        return new Question;
    }) ?? $this->fail('The place was not free.');
    expect($this->transport->bodies)->toBe([])->and($writer->calls())->toBe([])
        ->and(inWorkspace($this->owner->workspace, fn () => [Question::query()->count(), DB::table('retrieval_searches')->count()]))->toBe([0, 0]);
});

it('stores nothing for a person whose role is lowered while the model writes', function () {
    askByVector($this);
    $editor = actor(Role::Editor, $this->owner->workspace);
    $writer = new ScriptedWriter(function () use ($editor) {
        expect(DB::table('memberships')->where('user_id', $editor->user->id)->update(['role' => 'viewer']))->toBe(1);

        return new WrittenAnswer('scripted', []);
    });
    $this->app->instance(Writer::class, $writer);
    call($editor->token, 'POST', $this->questions, ['question' => RAW_ASK])->assertForbidden();
    expect($writer->calls())->toHaveCount(1)
        ->and(inWorkspace($this->owner->workspace, fn () => [
            Question::query()->count(), AuditEntry::query()->where('action', 'question.asked')->count(),
        ]))->toBe([0, 0]);
});

it('refuses a viewer\'s rating without waiting for the workspace', function () {
    $question = questionIn($this->owner->workspace);
    $viewer = actor(Role::Viewer, $this->owner->workspace);
    $owner = asOwner();
    DB::statement("set lock_timeout = '50ms'");
    try {
        $owner->beginTransaction();
        $owner->select("select set_config('app.workspace_id', ?, true)", [(string) $this->owner->workspace->id]);
        expect($owner->select('select id from workspaces where id = ? for update', [$this->owner->workspace->id]))->toHaveCount(1);
        call($viewer->token, 'PUT', "{$this->questions}/{$question}/feedback", ['feedback' => 'up'])->assertForbidden();
    } finally {
        $owner->rollBack();
        DB::statement('reset lock_timeout');
    }
});

it('keeps the rating when the role is lowered before the locks are held', function () {
    $question = questionIn($this->owner->workspace);
    $editor = actor(Role::Editor, $this->owner->workspace);
    $lowered = 0;
    DB::listen(function ($query) use ($editor, &$lowered) {
        if ($lowered === 0 && preg_match('/from "workspaces".* for update$/', $query->sql)) {
            $lowered = -1;
            $lowered = DB::table('memberships')->where('user_id', $editor->user->id)->update(['role' => 'viewer']);
        }
    });
    call($editor->token, 'PUT', "{$this->questions}/{$question}/feedback", ['feedback' => 'up'])->assertForbidden();
    expect($lowered)->toBe(1)
        ->and(inWorkspace($this->owner->workspace, fn () => [
            Question::query()->findOrFail($question)->feedback, AuditEntry::query()->where('action', 'question.feedback')->count(),
        ]))->toBe([null, 0]);
});

it('shares three places across sessions and releases them on all exits', function () {
    $places = app(AskPlaces::class);
    $user = $this->owner->user->id;
    $second = tokenFor($this->owner->workspace, $this->owner->user, canWrite: true);
    $busy = function () use ($second) {
        call($second->plainText, 'POST', $this->questions, ['question' => RAW_ASK])->assertStatus(503)
            ->assertHeader('Retry-After', '5')->assertExactJson(['code' => 'ask_busy']);
        expect($this->bridge->submissions())->toBe(0);
    };
    $places->run($user, function () use ($busy) {
        $busy();

        return new Question;
    }) ?? $this->fail('The first user could not ask.');
    $hold = function (int $number) use (&$hold, $places, $busy, $user): Question {
        if ($number === 0) {
            $busy();
            expect(DB::scalar("select count(distinct pid) from pg_locks where locktype = 'advisory'
                and database = (select oid from pg_database where datname = current_database()) and objsubid = 2 and granted"))->toBe(3);
            throw new RuntimeException('finished');
        }

        return $places->run($user + $number, fn () => $hold($number - 1));
    };
    expect(fn () => $hold(3))->toThrow(RuntimeException::class, 'finished')
        ->and(inWorkspace($this->owner->workspace, fn () => Question::query()->count()))->toBe(0);
    $this->app->instance(Writer::class, new ScriptedWriter);
    $places->run($user + 1, fn () => $places->run($user + 2, function () {
        call($this->owner->token, 'POST', $this->questions, ['question' => RAW_ASK])->assertCreated();

        return new Question;
    })) ?? $this->fail('A failed answer still holds a place.');
});

it('returns both locks when the answering session dies', function () {
    $places = app(AskPlaces::class);
    $user = $this->owner->user->id;
    $places->run($user, function () use ($places, $user) {
        $pid = DB::scalar("select pid from pg_locks where locktype = 'advisory' and objsubid = 2 and classid = 0 and objid = ?
            and database = (select oid from pg_database where datname = current_database()) and granted", [$user]);
        expect($pid)->toBeInt()->not->toBe(DB::scalar('select pg_backend_pid()'));
        expect(DB::scalar('select pg_terminate_backend(?, 3000)', [$pid]))->toBeTrue();
        $result = $places->run($user, fn () => $places->run($user + 1, fn () => $places->run($user + 2, fn () => new Question)));
        expect($result)->toBeInstanceOf(Question::class);

        return new Question;
    }) ?? $this->fail('No place to start.');
});

it('changes feedback and confines the question and its comment lists', function () {
    askByVector($this);
    $this->app->instance(Writer::class, new ScriptedWriter);
    $data = call($this->owner->token, 'POST', $this->questions, ['question' => RAW_ASK])->assertCreated()->json('data');
    $viewer = actor(Role::Viewer, $this->owner->workspace);
    $editor = actor(Role::Editor, $this->owner->workspace);
    $url = $this->questions.'/'.$data['id'];
    foreach (['up', 'down', null] as $rating) {
        $data['feedback'] = $rating;
        call($editor->token, 'PUT', $url.'/feedback', ['feedback' => $rating])->assertOk()->assertExactJson(['data' => $data]);
        call($viewer->token, 'GET', $url)->assertOk()->assertExactJson(['data' => $data]);
        call($viewer->token, 'GET', $this->questions)->assertOk()->assertJsonPath('data.0.feedback', $rating);
    }
    $ratings = inWorkspace($viewer->workspace, fn () => AuditEntry::query()->where('action', 'question.feedback')
        ->where('subject_id', $data['id'])->pluck('user_id')->all());
    expect($ratings)->toBe(array_fill(0, 3, $editor->user->id));
    foreach (['', ' up ', 'bad', false, 1, []] as $value) {
        call($editor->token, 'PUT', $url.'/feedback', ['feedback' => $value])->assertUnprocessable()->assertExactJson(['code' => 'invalid_feedback']);
    }
    call($editor->token, 'PUT', $url.'/feedback?feedback=up', ['other' => 1])->assertUnprocessable()->assertExactJson(['code' => 'invalid_feedback']);
    $other = actor();
    $foreign = "api/v1/workspaces/{$other->workspace->id}";
    commentIn($other->workspace, sourceIn($other->workspace), 'A different parcel.');
    call($other->token, 'PUT', $foreign.'/questions/'.$data['id'].'/feedback', ['feedback' => 'down'])->assertNotFound();
    call($other->token, 'GET', $foreign.'/questions/'.$data['id'])->assertNotFound();
    foreach (['read', 'cited'] as $part) {
        foreach ([$data['id'], 999999] as $id) {
            call($other->token, 'GET', "{$foreign}/comments?question={$id}&part={$part}")->assertOk()
                ->assertJsonPath('meta.total', 0)->assertJsonPath('data', []);
        }
    }
    $base = "api/v1/workspaces/{$viewer->workspace->id}/comments?";
    $query = $data['figures']['read']['query'];
    call($viewer->token, 'GET', $base.$query.'&rating=3')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $this->other);
    foreach ([$query.'&q=privateMarker' => 'question', $query.'&part=cited' => 'part', 'question=1' => 'part',
        'part=read' => 'question', 'question=1&part=unknown' => 'part', 'question[]=1&part=read' => 'question'] as $sent => $field) {
        call($viewer->token, 'GET', $base.$sent)->assertUnprocessable()->assertJsonValidationErrors($field);
    }
    call($viewer->token, 'GET', $url)->assertJsonPath('data.feedback', null);
});

it('bands confidence at the recorded threshold and both mode edges', function () {
    askByVector($this);
    expect(config('ask.bands'))->toBe([
        'keyword' => null, 'vector' => [0.6124526176700716, 0.6645182561498111],
        'fused' => null, 'fused_rerank' => [0.41002848744392395, 4.370730876922607],
    ]);
    $this->server->script(StubModel::reply($this->answer));
    $row = app(Ask::class)->answer(RAW_ASK);
    expect($row->confidence())->toBe('high');
    config(['ask.bands.vector' => null]);
    expect($row->confidence())->toBeNull();
    config(['ask.thresholds.vector' => 9.0, 'ask.bands.vector' => [0.5, 0.9], 'ask.bands.fused' => [5.0, 6.0]]);
    call($this->owner->token, 'GET', $this->questions.'/'.$row->id)->assertOk()->assertJsonPath('data.confidence', 'high');
    config(['ask.bands.vector' => [0.5, 1.0]]);
    foreach ([[0.24999, null], [0.25, 'low'], [0.25001, 'low'], [0.49999, 'low'], [0.5, 'medium'], [0.50001, 'medium'],
        [0.99999, 'medium'], [1.0, 'high'], [1.00001, 'high']] as [$score, $expected]) {
        $row->check_results = ['threshold' => 0.25, 'deciding_score' => $score];
        expect($row->confidence())->toBe($expected);
    }
    // Each stored answer keeps to the bands of the search it came from.
    config(['ask.bands' => ['vector' => [0.3, 0.4], 'fused' => null, 'fused_rerank' => [0.5, 1.0]]]);
    $row->check_results = ['threshold' => 0.25, 'deciding_score' => 0.75];
    foreach ([[Mode::Vector, 'high'], [Mode::FusedRerank, 'medium'], [Mode::Fused, null]] as [$mode, $expected]) {
        $row->retrieval_mode = $mode;
        expect($row->confidence())->toBe($expected);
    }
    $row->retrieval_mode = Mode::Vector;
    $row->outcome = AnswerOutcome::NoClaims;
    expect($row->confidence())->toBeNull();
});

it('holds no erasure lock while a model works', function () {
    $held = [];
    $count = fn () => DB::scalar("select count(*) from pg_locks where locktype = 'advisory' and pid = pg_backend_pid()");
    $this->transport->beforeSend(function () use (&$held, $count) {
        $held['bridge'][] = $count();
    });
    $this->app->instance(Writer::class, new ScriptedWriter(function () use (&$held, $count) {
        $held['writer'][] = $count();

        return new WrittenAnswer('scripted-writer@1', []);
    }));
    call($this->owner->token, 'POST', $this->questions, ['question' => RAW_ASK])->assertCreated();
    // Masking, the question's vector and the reranker.
    expect(count($held['bridge']))->toBeGreaterThanOrEqual(3)
        ->and(array_unique($held['bridge']))->toBe([0])
        ->and($held['writer'])->toBe([0]);
});

it('leaves no search record when an erase and a question meet', function (string $first) {
    Storage::fake('uploads');
    $this->app->instance(Writer::class, new ScriptedWriter);
    $answer = eraseAround($this->owner, $first, 'insert into "retrieval_searches"', fn () => call($this->owner->token, 'POST', $this->questions, ['question' => RAW_ASK]));
    // The erase goes on once the search is recorded, so the answer finds no workspace to be stored in.
    $answer->assertNotFound();
    inWorkspace($this->owner->workspace, function () {
        foreach (['workspaces', 'retrieval_searches', 'questions'] as $table) {
            expect(DB::table($table)->count())->toBe(0, $table);
        }
    });
})->with(['erase', 'search']);

it('forgets a quote that expires while the writer answers', function () {
    $this->travelTo(CarbonImmutable::parse('2027-03-31', 'UTC'));
    $workspace = $this->owner->workspace;
    $workspace->update(['retention_months' => 1]);
    Comment::query()->whereKey($this->id)->update(['commented_at' => '2025-01-01']);
    $this->server->script(StubModel::reply($this->answer));
    Event::listen(AgentPrompted::class, function () use ($workspace) {
        expect(DB::transactionLevel())->toBe(0);
        (new RetainCommentsJob($workspace->id))->handle();
    });
    $row = app(Ask::class)->answer(RAW_ASK);
    expect($row->lostEvidence())->toBeTrue()->and($row->answer)->toBe('Delivery was late.')
        ->and($row->toJson().json_encode($this->logged))->not->toContain('commentMarker');
    call($this->owner->token, 'GET', $this->questions.'/'.$row->id)->assertOk()
        ->assertJsonPath('data.citations.0.note', 'comment deleted')->assertJsonPath('data.citations.0.quote', null);
});

it('admits an import, theme edit and answer between committed retention batches', function () {
    $this->travelTo(CarbonImmutable::parse('2027-03-31', 'UTC'));
    Comment::query()->update(['commented_at' => '2027-03-30']);
    Storage::fake('uploads');
    $w = $this->owner->workspace;
    $w->update(['retention_months' => 1]);
    $model = $w->refresh()->embedding_model_id;
    $theme = themeIn($w, axis(0));
    $w->refresh()->forceFill(['embedding_model_id' => $model])->save();
    $old = [];
    foreach (['2001-01-01', '2002-01-01'] as $date) {
        $old[] = commentIn($w, $this->source, 'Old', attributes: ['commented_at' => $date])->id;
    }
    config(['retention.batch_size' => 1, 'queue.default' => 'database']);
    $this->artisan('retention:queue')->assertSuccessful();
    expect(workUntilEmpty(['--max-jobs' => 1]))->toBe(0);
    app(WorkspaceContext::class)->set($w->id);
    expect(Comment::query()->whereKey($old)->pluck('id')->all())->toBe([$old[1]]);
    $connection = asOwner();
    $connection->transaction(function () use ($w, $connection) {
        enterWorkspace($connection, $w->id);
        expect($connection->scalar('select id from workspaces where id = ? for update nowait', [$w->id]))->toBe($w->id);
    });
    config(['queue.default' => 'sync']);
    $id = importFile($this->owner, $this->source, "comment\nA delivery\n");
    expect(rowsOf($id))->toBe([2 => ['pending', null]]);
    call($this->owner->token, 'POST', themeUrl($this->owner, $theme).'/archive', ['version' => 1])->assertOk();
    app(WorkspaceContext::class)->set($w->id);
    $this->server->script(StubModel::reply($this->answer));
    expect(app(Ask::class)->answer(RAW_ASK)->claimTexts())->toBe(['Delivery was late.']);
    config(['queue.default' => 'database']);
    expect(workUntilEmpty())->toBe(0);
    expect(everywhere('comments')->whereIn('id', $old)->count())->toBe(0)
        ->and(everywhere('audit_log')->where('action', 'comments.expired')->count())->toBe(2)
        ->and(rowsOf($id))->toBe([2 => ['pending', null]]);
});

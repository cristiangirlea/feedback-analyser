<?php

use App\Ask\AnswerNotStored;
use App\Ask\Ask;
use App\Ask\MaskingFailed;
use App\Ask\ModelFailure;
use App\Comments\CommentFilter;
use App\Embedding\EmbeddingProcessor;
use App\Models\Question;
use App\Support\WorkspaceContext;
use Citable\Retrieval\Answer\AnswerOutcome;
use Citable\Retrieval\Exceptions\InvalidQuery;
use Citable\Retrieval\Exceptions\InvalidScope;
use Citable\Retrieval\Exceptions\InvalidVector;
use Citable\Retrieval\Exceptions\RerankFailed;
use Citable\Retrieval\Mode;
use Citable\Retrieval\Settings;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Laravel\Ai\Events\AgentPrompted;
use Tests\Support\StubModel;

require_once __DIR__.'/server.php';

const RAW_ASK = 'Parcel questionMarker for privateMarker@example.test?';
const MASKED_ASK = 'Parcel questionMarker for [EMAIL]?';

beforeEach(function () {
    $this->artisan('migrate', ['--database' => 'migration'])->assertSuccessful();
    $this->owner = actor();
    $workspace = $this->owner->workspace;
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
        ])->and($row->check_results)->toEqual(['dropped' => ['invalid_quote' => 1], 'threshold' => -3.347517967224121, 'deciding_score' => 1])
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

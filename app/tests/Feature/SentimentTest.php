<?php

use App\Bridge\BridgeCalls;
use App\Enums\Role;
use App\Jobs\SentimentWorkspaceJob;
use App\Masking\MaskingClock;
use App\Models\AnalysisRun;
use App\Models\Comment;
use App\Models\RegisteredModel;
use App\Models\Segment;
use App\Models\Sentiment;
use App\Models\Workspace;
use App\Providers\AppServiceProvider;
use App\Segmentation\SegmentWriter;
use App\Sentiment\SentimentLease;
use App\Sentiment\SentimentProcessor;
use App\Sentiment\SentimentQueue;
use App\Support\WorkspaceContext;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PhpAiBridge\Client;
use Symfony\Component\Process\Process;
use Tests\Support\StillClock;
use Tests\Support\StubBridge;

beforeEach(function () {
    $this->editor = actor(Role::Editor);
    $this->workspace = $this->editor->workspace->id;
    $this->source = sourceIn($this->editor->workspace);
    $this->bridge = stubBridge($transport);
    $this->transport = $transport;
    config(['sentiment.model_manifest_dir' => sentimentManifest(), 'sentiment.batch_texts' => 32, 'sentiment.text_chars' => 1024, 'masking.retries' => 1]);
    $this->freezeSecond();
    $this->inside = fn (Closure $work) => app(WorkspaceContext::class)->run($this->workspace, $work);
    $this->comment = fn (string $text): Comment => commentIn($this->editor->workspace, $this->source, $text);
    $this->segment = fn (Comment $comment, int $ordinal, string $text): Segment => ($this->inside)(fn () => Segment::query()->create([
        'comment_id' => $comment->id, 'ordinal' => $ordinal, 'start_offset' => 0, 'end_offset' => mb_strlen($text), 'masked_text' => $text,
    ]));
    $this->classify = fn (): array => ($this->inside)(fn () => app(SentimentProcessor::class)->run($this->workspace, microtime(true) + 30, microtime(true) + 50));
    $this->sent = fn (): array => collect($this->transport->bodies)->map(fn ($body) => json_decode($body, true))->where('task', 'classify')->pluck('input.texts')->values()->all();
    $this->labels = fn () => ($this->inside)(fn () => Sentiment::query()->ofCurrentModel()->orderBy('id')->get());
    $this->resume = fn () => ($this->inside)(fn () => Workspace::query()->whereKey($this->workspace)->update(['sentiment_paused_until' => null]));
    $this->derivations = function (int $count): void {
        config(['sentiment.text_chars' => 8]);
        foreach (range(1, $count) as $i) {
            $comment = ($this->comment)("Good reply {$i}.");
            ($this->segment)($comment, 0, 'Good');
        }
        ($this->classify)();
        ($this->inside)(fn () => Sentiment::query()->where('derived', true)->delete());
    };
    $this->rebuild = fn () => Artisan::call('sentiment:rebuild', ['--workspace' => $this->workspace]);
});

it('maps every sentiment answer to its own target across batches', function () {
    $expected = [];

    foreach (range(1, 21) as $i) {
        $comment = ($this->comment)("Good reply {$i}.");
        $segment = ($this->segment)($comment, 0, "Bad delivery {$i}.");
        $expected["comment:{$comment->id}"] = StubBridge::classificationOf($comment->masked_text);
        $expected["segment:{$segment->id}"] = StubBridge::classificationOf($segment->masked_text);
    }

    expect(($this->classify)()[3])->toBe(42)
        ->and(array_map('count', ($this->sent)()))->toBe([32, 10]);

    $model = RegisteredModel::query()->where('task', 'classify')->sole();
    expect($model->name)->toBe(StubBridge::CLASSIFY_MODEL)
        ->and($model->revision)->toBe('Example/stub-classifier@'.str_repeat('1', 40))
        ->and($model->file_hash)->toBe(implode(',', array_map(fn ($name) => "classify/{$name}:".hash('sha256', $name.'1'), ['config.json', 'model.onnx', 'tokenizer.json'])));

    foreach (($this->labels)() as $row) {
        $key = $row->comment_id === null ? "segment:{$row->segment_id}" : "comment:{$row->comment_id}";
        expect($row->model_id)->toBe($model->id)
            ->and($row->label)->toBe($expected[$key]['label'])
            ->and($row->score)->toBe($expected[$key]['score']);
        unset($expected[$key]);
    }

    expect($expected)->toBe([]);
});

it('skips stored sentiment on a second run', function () {
    $comment = ($this->comment)('Good high');
    ($this->segment)($comment, 0, 'Bad low');
    ($this->classify)();
    $before = ($this->labels)()->toArray();
    expect(($this->classify)()[3])->toBe(0)
        ->and(($this->labels)()->toArray())->toBe($before)
        ->and(($this->sent)())->toBe([['Good high', 'Bad low']]);
});

it('waits for the last segment and weights sentiment with the fixed tie order', function () {
    config(['sentiment.text_chars' => 10, 'sentiment.batch_texts' => 2]);
    $comment = ($this->comment)('Bad. Good. Even.');
    foreach (['Bad', 'Good', 'Even'] as $i => $text) {
        ($this->segment)($comment, $i, $text);
    }
    $this->bridge->classifyScript(['ok', 'busy']);
    expect(($this->classify)()[0])->toBe(SentimentProcessor::PAUSED)
        ->and(($this->labels)()->pluck('comment_id')->all())->toBe([null, null]);
    ($this->resume)();
    ($this->classify)();
    $label = ($this->labels)()->where('comment_id', $comment->id)->sole();
    expect($label->label)->toBe('negative')
        ->and($label->score)->toBe(1 / 3)
        ->and(($this->sent)())->toBe([['Bad', 'Good'], ['Even'], ['Even']]);

    ($this->segment)($comment, 3, 'Good high');
    ($this->classify)();
    $label = ($this->labels)()->where('comment_id', $comment->id)->sole();
    expect($label->label)->toBe('positive')->and($label->score)->toBe(1.75 / 3.25);

    $other = ($this->comment)('Good. Even.');
    ($this->segment)($other, 0, 'Good');
    ($this->segment)($other, 1, 'Even');
    ($this->classify)();
    expect(($this->labels)()->where('comment_id', $other->id)->sole()->label)->toBe('neutral');
});

it('cuts only the segment at a Unicode character boundary', function () {
    config(['sentiment.text_chars' => 4]);
    $comment = ($this->comment)('Good');
    $prefix = "\u{1F600}\u{00E9}\u{4E2D}a";
    ($this->segment)($comment, 0, $prefix.'!');
    ($this->classify)();
    expect(($this->sent)())->toBe([['Good', $prefix]]);
});

it('refuses the whole sentiment batch on an invalid answer', function (string $step) {
    ($this->comment)('Good high');
    ($this->comment)('Bad low');
    $this->bridge->classifyScript([$step, $step]);

    expect(($this->classify)()[2])->toBe('bridge_invalid_answer')
        ->and(everywhere('sentiments')->count())->toBe(0)
        ->and(($this->inside)(fn () => AnalysisRun::query()->sole()->counts['wrong_answers']))->toBe(2);
})->with(['fewer_results', 'more_results', 'bad_label', 'non_finite', 'low_score', 'high_score', 'string_score', 'bad_model']);

it('retries a transient sentiment fault and pauses on a persistent one', function (string $step, string $code) {
    config(['masking.retry_max_ms' => 1000]);
    ($this->comment)('Bad delivery.');
    $this->bridge->classifyScript([$step, $step]);

    expect(($this->classify)()[2])->toBe($code)
        ->and(($this->labels)())->toHaveCount(0)
        ->and(($this->classify)()[0])->toBe(SentimentProcessor::PAUSED)
        ->and(($this->sent)())->toHaveCount(2);
    ($this->resume)();
    $this->bridge->classifyScript([$step, 'ok']);
    expect(($this->classify)()[0])->toBe(SentimentProcessor::DONE)
        ->and(($this->labels)())->toHaveCount(1)
        ->and(($this->sent)())->toHaveCount(4);
})->with([
    'busy' => ['busy', 'bridge_busy'],
    'unreachable' => ['unreachable', 'bridge_unreachable'],
    'slow' => ['timed_out', 'bridge_failing'],
]);

it('resumes sentiment after a stop without resending the first batch', function () {
    config(['sentiment.batch_texts' => 1]);
    ($this->comment)('One.');
    ($this->comment)('Two.');
    $this->bridge->classifyScript(['ok', 'cancelled']);
    expect(($this->classify)()[2])->toBe('bridge_interrupted')
        ->and(($this->labels)())->toHaveCount(1);
    ($this->resume)();
    ($this->classify)();
    expect(($this->sent)())->toBe([['One.'], ['Two.'], ['Two.']])
        ->and(($this->labels)())->toHaveCount(2);
});

it('pauses sentiment before submission without a manifest or client', function () {
    ($this->comment)('One.');
    $folder = config('sentiment.model_manifest_dir');
    $manifest = $folder.'/classify/manifest.json';
    $files = json_decode(file_get_contents($manifest), true);
    unset($files['files']['config.json']);
    file_put_contents($manifest, json_encode($files));
    expect(($this->classify)()[2])->toBe('model_provenance_missing');
    ($this->resume)();
    config(['sentiment.model_manifest_dir' => '']);
    expect(($this->classify)()[2])->toBe('model_provenance_missing');
    ($this->resume)();
    config(['sentiment.model_manifest_dir' => sentimentManifest()]);
    app()->forgetInstance(Client::class);
    app()->bind(Client::class, fn () => throw new InvalidArgumentException);
    expect(($this->classify)()[2])->toBe('bridge_not_configured')
        ->and(($this->sent)())->toBe([]);
});

it('keeps old sentiment visible until the stopped rebuild completes', function () {
    config(['sentiment.batch_texts' => 1]);
    ($this->comment)('One.');
    ($this->classify)();
    $old = ($this->labels)()->sole()->model_id;
    config(['sentiment.model_manifest_dir' => sentimentManifest('2')]);
    expect(($this->classify)())->toBe([SentimentProcessor::DONE, 0, null, 0])
        ->and(everywhere('analysis_runs')->count())->toBe(1);
    ($this->comment)('Two.');
    expect(($this->classify)()[2])->toBe('sentiment_rebuild_needed')
        ->and(($this->sent)())->toBe([['One.']]);

    $this->bridge->classifyScript(['ok', 'cancelled']);
    expect(($this->rebuild)())->toBe(1)
        ->and(($this->labels)()->pluck('model_id')->all())->toBe([$old])
        ->and(everywhere('sentiments')->count())->toBe(2);

    expect(($this->rebuild)())->toBe(0)
        ->and(($this->sent)())->toBe([['One.'], ['One.'], ['Two.'], ['Two.']])
        ->and(($this->labels)())->toHaveCount(2)
        ->and(($this->labels)()->pluck('model_id')->unique()->all())->not->toContain($old)
        ->and(everywhere('sentiments')->count())->toBe(2);
});

it('rejects a changed sentiment manifest during a submission', function () {
    ($this->comment)('Bad delivery.');
    $this->transport->afterFirstSubmission(fn () => config(['sentiment.model_manifest_dir' => sentimentManifest('2')]));
    expect(($this->classify)()[2])->toBe('sentiment_rebuild_needed')
        ->and(everywhere('sentiments')->count())->toBe(0);
});

it('checks sentiment completeness again under the switch lock', function () {
    ($this->comment)('First.');
    ($this->classify)();
    config(['sentiment.model_manifest_dir' => sentimentManifest('2')]);
    $inserted = false;
    DB::listen(function ($query) use (&$inserted) {
        if (! $inserted && str_contains($query->sql, 'from "workspaces"') && str_contains($query->sql, 'for update') && everywhere('sentiments')->count() === 2) {
            $inserted = true;
            ($this->comment)('Late.');
        }
    });
    expect(($this->rebuild)())->toBe(0)
        ->and($inserted)->toBeTrue()
        ->and(($this->labels)())->toHaveCount(2);
});

it('keeps a second sentiment run out under the lease', function () {
    ($this->comment)('One.');
    ($this->inside)(fn () => app(SentimentLease::class)->take($this->workspace));
    expect(($this->classify)()[0])->toBe(SentimentProcessor::PAUSED)
        ->and(($this->rebuild)())->toBe(1)
        ->and(($this->sent)())->toBe([]);
});

it('removes sentiment when a source is deleted', function () {
    $comment = ($this->comment)('Good.');
    ($this->segment)($comment, 0, 'Good.');
    ($this->classify)();
    expect(($this->labels)())->toHaveCount(2);
    ($this->inside)(fn () => $this->source->delete());
    expect(everywhere('sentiments')->count())->toBe(0);
});

it('isolates sentiment with row security alone', function () {
    $other = actor(Role::Editor);
    $theirs = commentIn($other->workspace, sourceIn($other->workspace), 'Theirs.');
    app(WorkspaceContext::class)->run($other->workspace->id, fn () => app(SentimentProcessor::class)->run($other->workspace->id, microtime(true) + 30, microtime(true) + 50));
    $model = RegisteredModel::query()->where('task', 'classify')->sole()->id;
    ($this->inside)(function () use ($other, $theirs, $model) {
        expect(DB::scalar('select count(*) from sentiments'))->toBe(0)
            ->and(DB::scalar('select count(*) from comments'))->toBe(0)
            ->and(DB::affectingStatement("update sentiments set label = 'positive'"))->toBe(0)
            ->and(DB::affectingStatement('delete from sentiments'))->toBe(0)
            ->and(fn () => DB::transaction(fn () => DB::insert("insert into sentiments (workspace_id, comment_id, model_id, label, score) values (?, ?, ?, 'positive', 1)", [$other->workspace->id, $theirs->id, $model])))->toThrow(QueryException::class, 'row-level security');
    });
    expect(everywhere('sentiments')->first()->label)->toBe('neutral');
});

it('queues masked sentiment without text in payloads logs or runs', function () {
    withMasking();
    config(['queue.default' => 'database', 'cache.default' => 'database', 'embedding.model_manifest_dir' => embeddingManifest()]);
    Cache::forgetDriver('database');
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged) {
        $logged[] = $event->message.json_encode($event->context);
    });
    $payloads = [];
    DB::listen(function ($query) use (&$payloads) {
        if (str_starts_with($query->sql, 'insert into "jobs"')) {
            $payloads[] = json_encode($query->bindings);
        }
    });
    importFile($this->editor, $this->source, "comment\n\"Ada Lovelace wrote from planted@example.test. Private parcel.\"\n");
    $this->bridge->classifyScript(['bad_label', 'ok']);
    Artisan::call('queue:work', ['--stop-when-empty' => true, '--sleep' => 0, '--max-jobs' => 30]);
    $sent = ['[PER] wrote from [EMAIL]. Private parcel.', '[PER] wrote from [EMAIL]. ', 'Private parcel.'];
    expect(($this->sent)())->toBe([$sent, $sent])
        ->and(($this->labels)())->toHaveCount(3)
        ->and(implode('', $payloads))->toContain('SentimentWorkspaceJob');
    $records = json_encode([$payloads, $logged, everywhere('analysis_runs')->get(), DB::table('failed_jobs')->get()]);
    expect($records)->not->toContain('Private parcel', 'Ada Lovelace', 'planted@example.test', '[PER]');
});

it('resumes sentiment for backfilled segments of an old comment', function () {
    config(['sentiment.text_chars' => 12]);
    $comment = ($this->comment)('Good. Bad.');
    ($this->classify)();
    expect(Artisan::call('segments:backfill', ['--workspace' => $this->workspace]))->toBe(0);
    ($this->classify)();
    expect(($this->labels)())->toHaveCount(3)
        ->and(($this->sent)())->toBe([['Good. Bad.'], ['Good. ', 'Bad.']]);
});

it('preserves a sentiment storage exception and rolls back its batch', function () {
    ($this->comment)('Good.');
    ($this->comment)('Private parcel.');
    Sentiment::creating(function (Sentiment $row): void {
        if ($row->label === 'neutral') {
            throw new LogicException('Private parcel.');
        }
    });

    try {
        ($this->classify)();
        $this->fail('The storage error did not escape the job.');
    } catch (LogicException $error) {
        expect($error->getMessage())->toBe('Private parcel.')
            ->and($error->getPrevious())->toBeNull()
            ->and(everywhere('sentiments')->count())->toBe(0);
    }
});

it('queues a missed sentiment job once on scheduled resume', function () {
    ($this->comment)('Good.');
    config(['queue.default' => 'database', 'cache.default' => 'database']);
    Cache::forgetDriver('database');
    Artisan::call('sentiment:resume');
    Artisan::call('sentiment:resume');
    $payload = DB::table('jobs')->sole()->payload;
    expect(json_decode($payload, true)['displayName'])->toBe(SentimentWorkspaceJob::class)
        ->and($payload)->not->toContain('Good.');
    Artisan::call('queue:work', ['--stop-when-empty' => true, '--sleep' => 0, '--max-jobs' => 5]);
    expect(($this->labels)())->toHaveCount(1);
});

it('refuses another sentiment model name with the same files', function () {
    ($this->comment)('One.');
    ($this->classify)();
    ($this->comment)('Two.');
    $this->bridge->reportClassifyModel('another');
    expect(($this->classify)()[2])->toBe('sentiment_rebuild_needed')
        ->and(($this->labels)())->toHaveCount(1)
        ->and(RegisteredModel::query()->where('task', 'classify')->count())->toBe(1);
});

it('rejects unusable sentiment settings at boot', function () {
    foreach (['text_chars' => 0, 'batch_texts' => 33, 'task_timeout_ms' => 99, 'job_seconds' => 1, 'job_timeout' => 41] as $setting => $value) {
        $key = 'sentiment.'.$setting;
        $before = config($key);
        config([$key => $value]);
        expect(fn () => (new AppServiceProvider(app()))->boot())->toThrow(RuntimeException::class, 'SENTIMENT_'.strtoupper($setting));
        config([$key => $before]);
    }
});

it('keeps the old sentiment model when an unsegmented long comment blocks promotion', function () {
    config(['sentiment.text_chars' => 8]);
    ($this->comment)('Good.');
    ($this->classify)();
    $old = ($this->labels)()->sole()->model_id;
    ($this->comment)('Good. Bad.');
    config(['sentiment.model_manifest_dir' => sentimentManifest('2')]);
    expect(($this->rebuild)())->toBe(1)
        ->and(Artisan::output())->toContain('sentiment_incomplete')
        ->and(($this->labels)()->sole()->model_id)->toBe($old);

    Artisan::call('segments:backfill', ['--workspace' => $this->workspace]);
    expect(($this->rebuild)())->toBe(0)
        ->and(($this->labels)())->toHaveCount(5)
        ->and(($this->labels)()->pluck('model_id')->unique()->all())->not->toContain($old);
});

it('discards a sentiment answer for a deleted target', function () {
    $comment = ($this->comment)('Good.');
    ($this->comment)('Bad.');
    $this->transport->afterFirstSubmission(fn () => ($this->inside)(fn () => $comment->delete()));
    expect(($this->classify)()[3])->toBe(1)
        ->and(($this->labels)()->sole()->label)->toBe('negative');
});

it('pauses sentiment after a slow poll outlasts the run', function () {
    ($this->comment)('One.');
    $clock = new StillClock;
    app()->instance(MaskingClock::class, $clock);
    $this->bridge->classifyScript(['slow']);
    $this->transport->afterFirstSubmission(fn () => $clock->advance(51));
    expect(($this->classify)()[2])->toBe('run_too_short')
        ->and(($this->labels)())->toHaveCount(0)
        ->and(($this->sent)())->toHaveCount(1);
});

it('rejects a sentiment write after the workspace lease expires', function () {
    ($this->comment)('Bad.');
    $this->transport->afterFirstSubmission(fn () => $this->travel(61)->seconds());
    expect(($this->classify)()[3])->toBe(0)
        ->and(($this->labels)())->toHaveCount(0)
        ->and(RegisteredModel::query()->where('task', 'classify')->count())->toBe(0);
});

it('labels past a blank line and finishes the workspace', function () {
    $first = ($this->comment)("Good food.\n\nBad seats.");
    $later = ($this->comment)('Good service.');
    ($this->inside)(fn () => app(SegmentWriter::class)->write($first));
    expect(everywhere('segments')->orderBy('ordinal')->pluck('masked_text')->all())->toBe(["Good food.\n", "\n", 'Bad seats.'])
        ->and(($this->classify)()[0])->toBe(SentimentProcessor::DONE)
        ->and(($this->labels)()->pluck('comment_id')->filter()->values()->all())->toBe([$first->id, $later->id])
        ->and(($this->sent)())->toBe([[$first->masked_text, $later->masked_text, "Good food.\n", 'Bad seats.']])
        ->and(everywhere('analysis_runs')->first()->status)->toBe('done');
});

it('skips no-break spaces and blank prefixes on resume and rebuild', function () {
    config(['sentiment.text_chars' => 4]);
    $space = "\u{00a0}";
    $allSpaces = BridgeCalls::WHITESPACE;
    expect(BridgeCalls::blank($allSpaces))->toBeTrue();
    $spaces = ($this->comment)($allSpaces);
    ($this->segment)($spaces, 0, $allSpaces);
    $blank = ($this->comment)($space);
    ($this->segment)($blank, 0, $space);
    $long = ($this->comment)(str_repeat($space, 5));
    ($this->segment)($long, 0, $long->masked_text);
    $prefix = ($this->comment)(str_repeat($space, 4).'Good');
    ($this->segment)($prefix, 0, $prefix->masked_text);
    config(['queue.default' => 'database', 'cache.default' => 'database']);
    Cache::forgetDriver('database');
    Artisan::call('sentiment:resume');
    expect(DB::table('jobs')->count())->toBe(0)
        ->and(($this->classify)()[0])->toBe(SentimentProcessor::DONE)
        ->and(everywhere('analysis_runs')->count())->toBe(0)
        ->and(($this->rebuild)())->toBe(0)
        ->and(($this->sent)())->toBe([[SentimentProcessor::PROBE_TEXT]])
        ->and(($this->labels)())->toHaveCount(0);
    Artisan::call('sentiment:resume');
    expect(DB::table('jobs')->count())->toBe(0);
});

it('derives and rebuilds across blank segments without a zero sum', function () {
    config(['sentiment.text_chars' => 10]);
    $long = ($this->comment)("Good.\n\nBad.");
    $short = ($this->comment)('Later.');
    $blank = ($this->comment)("\u{00a0}");
    ($this->segment)($blank, 0, "\u{00a0}");
    $empty = ($this->comment)(str_repeat(' ', 12));
    ($this->segment)($empty, 0, $empty->masked_text);
    $prefix = ($this->comment)(str_repeat(' ', 10).'Good.');
    ($this->segment)($prefix, 0, $prefix->masked_text);
    ($this->inside)(fn () => app(SegmentWriter::class)->write($long));
    expect(($this->classify)()[0])->toBe(SentimentProcessor::DONE)
        ->and(($this->labels)()->where('comment_id', $long->id)->sole()->derived)->toBeTrue();
    $good = StubBridge::classificationOf("Good.\n")['score'];
    $bad = StubBridge::classificationOf('Bad.')['score'];
    expect(($this->labels)()->where('comment_id', $long->id)->sole()->score)->toBe(max($good, $bad) / ($good + $bad));
    config(['sentiment.model_manifest_dir' => sentimentManifest('2')]);
    expect(($this->rebuild)())->toBe(0)
        ->and(($this->labels)())->toHaveCount(4)
        ->and(($this->labels)()->where('comment_id', $long->id)->sole()->derived)->toBeTrue()
        ->and(($this->sent)())->toBe(array_fill(0, 2, [$short->masked_text, "Good.\n", 'Bad.']));
});

it('inherits the embedding deadlines at boot', function () {
    foreach ([
        ['EMBED_TASK_TIMEOUT_MS' => '60000', 'EMBED_JOB_TIMEOUT' => '70', 'QUEUE_RETRY_AFTER' => '90'],
        ['MASK_TASK_TIMEOUT_MS' => '50000'],
    ] as $environment) {
        $process = new Process([PHP_BINARY, 'artisan', 'list', '--raw'], base_path(), $environment);
        $process->run();
        expect($process->isSuccessful())->toBeTrue($process->getErrorOutput().$process->getOutput());
    }

    $config = new Process([PHP_BINARY, '-r', 'require "vendor/autoload.php"; echo json_encode(require "config/sentiment.php");'], base_path(), [
        'EMBED_JOB_SECONDS' => '42', 'MASK_JOB_SECONDS' => '35', 'MASK_TASK_TIMEOUT_MS' => '12345',
    ]);
    $config->mustRun();
    $settings = json_decode($config->getOutput(), true);
    expect($settings['job_seconds'])->toBe(42)->and($settings['task_timeout_ms'])->toBe(20000);
});

it('continues a rebuild that only derived a label before the probe ran out of time', function () {
    ($this->derivations)(1);
    ($this->inside)(fn () => Workspace::query()->whereKey($this->workspace)->update(['sentiment_model_id' => null]));
    $clock = new StillClock;
    app()->instance(MaskingClock::class, $clock);
    Sentiment::created(fn () => $clock->advance(30));

    expect(($this->rebuild)())->toBe(0)
        ->and(($this->labels)()->where('derived', true))->toHaveCount(1)
        ->and(($this->sent)())->toBe([['Good'], [SentimentProcessor::PROBE_TEXT]])
        ->and(everywhere('analysis_runs')->where('kind', 'classify_rebuild')->orderBy('id')->pluck('status')->all())->toBe(['more', 'done']);
});

it('pauses a rebuild that could neither send nor store anything', function () {
    $clock = new StillClock;
    app()->instance(MaskingClock::class, $clock);
    $run = ($this->inside)(fn () => app(SentimentProcessor::class)->run($this->workspace, $clock->now() + 10, $clock->now() + 20, rebuild: true));

    expect($run)->toBe([SentimentProcessor::PAUSED, 30, 'run_too_short', 0])
        ->and(($this->sent)())->toBe([]);
});

it('reads pending segments only before and after all derivation groups', function (int $count) {
    ($this->derivations)($count);
    $reads = 0;
    DB::listen(function (QueryExecuted $query) use (&$reads) {
        if (str_starts_with($query->sql, 'select "id", "masked_text" from "segments"')) {
            $reads++;
        }
    });

    expect(($this->classify)())->toBe([SentimentProcessor::DONE, 0, null, $count])
        ->and($reads)->toBe(2);
})->with([1, 33]);

it('finds a new text after deriving the waiting labels', function () {
    ($this->derivations)(1);
    Sentiment::created(function (Sentiment $label) {
        if ($label->derived) {
            ($this->comment)('Later.');
        }
    });

    expect(($this->classify)())->toBe([SentimentProcessor::DONE, 0, null, 2])
        ->and(($this->sent)())->toBe([['Good'], ['Later.']]);
});

it('resumes sentiment when only a derived label is missing', function () {
    ($this->derivations)(1);
    config(['queue.default' => 'database', 'cache.default' => 'database']);
    Cache::forgetDriver('database');
    expect(Artisan::call('sentiment:resume'))->toBe(0)
        ->and(DB::table('jobs')->count())->toBe(1);
    Artisan::call('queue:work', ['--stop-when-empty' => true, '--sleep' => 0]);

    expect(($this->labels)()->where('derived', true))->toHaveCount(1)
        ->and(($this->sent)())->toBe([['Good']]);
});

it('queues the rest of the derivations when the run reaches its time limit', function () {
    ($this->derivations)(33);
    config(['queue.default' => 'database', 'cache.default' => 'database']);
    Cache::forgetDriver('database');
    $clock = new StillClock;
    app()->instance(MaskingClock::class, $clock);
    Sentiment::created(fn () => $clock->advance(2));
    Artisan::call('sentiment:resume');
    $work = fn () => Artisan::call('queue:work', ['--once' => true, '--sleep' => 0]);
    $work();
    expect(($this->labels)()->where('derived', true))->toHaveCount(32)
        ->and(DB::table('jobs')->sole()->available_at)->toBeLessThanOrEqual(now()->timestamp);
    $work();
    expect(($this->labels)()->where('derived', true))->toHaveCount(33)
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(everywhere('analysis_runs')->orderBy('id')->pluck('status')->all())->toBe(['done', 'more', 'done']);
});

it('checks derivation only after the last batch', function () {
    config(['sentiment.batch_texts' => 1]);
    foreach (range(1, 6) as $i) {
        ($this->comment)("Good {$i}.");
    }
    $checks = 0;
    DB::listen(function ($query) use (&$checks) {
        if (str_contains($query->sql, 'from "comments"') && str_contains($query->sql, 'from "segments"')) {
            $checks++;
        }
    });
    expect(($this->classify)()[3])->toBe(6)->and($checks)->toBe(1);
    config(['sentiment.batch_texts' => 6]);
    foreach (range(1, 6) as $i) {
        ($this->comment)("Bad {$i}.");
    }
    $checks = 0;
    expect(($this->classify)()[3])->toBe(6)->and($checks)->toBe(1);
});

it('invalidates a derived label on a bulk segment write', function () {
    config(['sentiment.text_chars' => 8]);
    $comment = ($this->comment)('Bad. Good high');
    $writer = app(SegmentWriter::class);
    $parts = $writer->cut($comment);
    ($this->inside)(fn () => $writer->store($comment, [$parts[0]]));
    ($this->classify)();
    expect(($this->labels)()->where('comment_id', $comment->id)->sole()->derived)->toBeTrue();
    ($this->inside)(fn () => $writer->store($comment, [$parts[1]]));
    expect(($this->labels)()->where('comment_id', $comment->id))->toHaveCount(0);
    ($this->classify)();
    expect(($this->labels)()->where('comment_id', $comment->id)->sole()->label)->toBe('positive');
});

it('labels backfilled segments through the queue', function () {
    config(['sentiment.text_chars' => 8, 'embedding.model_manifest_dir' => embeddingManifest()]);
    $comment = ($this->comment)('Good. Bad.');
    config(['queue.default' => 'database', 'cache.default' => 'database']);
    Cache::forgetDriver('database');
    expect(Artisan::call('segments:backfill', ['--workspace' => $this->workspace]))->toBe(0);
    Artisan::call('queue:work', ['--stop-when-empty' => true, '--sleep' => 0, '--max-jobs' => 5]);
    expect(($this->labels)())->toHaveCount(3)
        ->and(($this->labels)()->where('comment_id', $comment->id)->sole()->derived)->toBeTrue()
        ->and(everywhere('embeddings')->count())->toBe(3)
        ->and(DB::table('jobs')->count())->toBe(0);
});

it('reports the original sentiment failure without leaking text', function () {
    $marker = 'Private parcel 8391';
    ($this->comment)('Good.');
    ($this->classify)();
    ($this->comment)($marker);
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged) {
        $logged[] = $event->message.' '.json_encode($event->context);
    });
    Sentiment::creating(fn () => throw new LogicException($marker));
    config(['queue.default' => 'database', 'cache.default' => 'database']);
    Cache::forgetDriver('database');
    Artisan::call('sentiment:resume');
    Artisan::call('queue:work', ['--stop-when-empty' => true, '--sleep' => 0, '--max-jobs' => 5]);
    $output = Artisan::output();
    $failure = DB::table('failed_jobs')->sole();
    expect($failure->attempts)->toBe(3)
        ->and($failure->exception_class)->toBe(LogicException::class)
        ->and($failure->job_class)->toBe(SentimentWorkspaceJob::class)
        ->and(implode("\n", $logged))->toContain(LogicException::class)->not->toContain($marker)
        ->and(json_encode($failure))->not->toContain($marker)
        ->and(everywhere('analysis_runs')->count())->toBe(1)
        ->and(everywhere('analysis_runs')->get()->toJson())->not->toContain($marker)
        ->and($output)->not->toContain($marker)
        ->and(($this->rebuild)())->toBe(1)
        ->and(Artisan::output())->not->toContain($marker)
        ->and(implode("\n", $logged))->not->toContain($marker);
});

it('finishes an empty sentiment job silently even with missing files', function () {
    ($this->comment)('Good.');
    ($this->classify)();
    config(['sentiment.model_manifest_dir' => '', 'queue.default' => 'database', 'cache.default' => 'database']);
    Cache::forgetDriver('database');
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged) {
        $logged[] = $event->message;
    });
    ($this->inside)(fn () => SentimentQueue::dispatch($this->workspace));
    Artisan::call('queue:work', ['--stop-when-empty' => true, '--sleep' => 0, '--max-jobs' => 5]);
    expect($logged)->toBe([])
        ->and(everywhere('analysis_runs')->count())->toBe(1)
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0)
        ->and(($this->sent)())->toBe([['Good.']]);
});

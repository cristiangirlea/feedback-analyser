<?php

use App\Embedding\Batch;
use App\Embedding\EmbeddingLease;
use App\Embedding\EmbeddingProcessor;
use App\Embedding\EmbeddingQueue;
use App\Embedding\EmbeddingSettings;
use App\Embedding\PendingTexts;
use App\Embedding\TextBatchClient;
use App\Embedding\Windows;
use App\Enums\Role;
use App\Jobs\EmbedWorkspaceJob;
use App\Jobs\SentimentWorkspaceJob;
use App\Masking\MaskingClock;
use App\Models\AnalysisRun;
use App\Models\Comment;
use App\Models\Embedding;
use App\Models\RegisteredModel;
use App\Models\Segment;
use App\Models\Workspace;
use App\Providers\AppServiceProvider;
use App\Support\WorkspaceContext;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Queue\Job as JobContract;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;
use Illuminate\Database\QueryException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Queue\Events\JobQueueing;
use Illuminate\Queue\Jobs\Job;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PhpAiBridge\Client;
use Tests\Support\FakeClock;
use Tests\Support\StillClock;
use Tests\Support\StubBridge;

/*
 * The embedding stage against the stub bridge in this process: what gets a vector, the checks on
 * an answer, the pauses, the guard against mixing two models and the rebuild, and isolation.
 */

// The job as a worker of a real queue runs it, which queues the next run itself.
function onTheQueue(EmbedWorkspaceJob $job): EmbedWorkspaceJob
{
    $job->setJob(new class extends Job implements JobContract
    {
        public function getJobId(): string
        {
            return '1';
        }

        public function getRawBody(): string
        {
            return '{}';
        }

        public function attempts(): int
        {
            return 1;
        }
    });

    return $job;
}

beforeEach(function () {
    $this->editor = actor(Role::Editor);
    $this->workspace = $this->editor->workspace->id;
    $this->source = sourceIn($this->editor->workspace);
    $this->bridge = stubBridge($transport);
    $this->transport = $transport;
    // Set here, so a different setting in the environment cannot change what is expected.
    config(['embedding.model_manifest_dir' => embeddingManifest(), 'embedding.batch_texts' => 32]);

    $this->comment = fn (string $text, ?Workspace $workspace = null, ?int $source = null): Comment => commentIn($workspace ?? $this->editor->workspace, $source ?? $this->source->id, $text);
    $this->segment = fn (Comment $comment, int $ordinal, string $text): Segment => app(WorkspaceContext::class)->run($comment->workspace_id, fn (): Segment => Segment::query()->create([
        'comment_id' => $comment->id, 'ordinal' => $ordinal, 'start_offset' => 0, 'end_offset' => mb_strlen($text), 'masked_text' => $text,
    ]));
    // One run of the stage in a workspace, as the job runs it.
    $this->embed = fn (?int $workspace = null): array => app(WorkspaceContext::class)->run($workspace ?? $this->workspace, fn (): array => app(EmbeddingProcessor::class)->run($workspace ?? $this->workspace, microtime(true) + 30, microtime(true) + 50));
    $this->rebuild = fn (?int $workspace = null): int => Artisan::call('embeddings:rebuild', ['--workspace' => $workspace ?? $this->workspace]);
    $this->vectors = fn (): array => everywhere('embeddings')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();
    $this->workspaceRow = fn (?int $workspace = null): Workspace => app(WorkspaceContext::class)->run($workspace ?? $this->workspace, fn (): Workspace => Workspace::query()->findOrFail($workspace ?? $this->workspace));
    $this->vectorText = fn (string $text): string => '['.implode(',', StubBridge::vectorOf($text)).']';
    $this->logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event): void {
        $this->logged[] = $event->message.' '.json_encode($event->context);
    });
});

it('stores a vector for each segment the masking stage stored with an imported comment', function () {
    config(['segments.clauses' => true, 'segments.default_language' => 'en']);
    $import = importFile($this->editor, $this->source, "comment\n\"Ada Lovelace wrote, but the parcel was late. Support was kind.\"\n");
    maskImport($this->workspace, $import);
    $segments = everywhere('segments')->orderBy('ordinal')->get();

    expect($segments->pluck('masked_text')->all())->toBe(['[PER] wrote, ', 'but the parcel was late. ', 'Support was kind.'])
        ->and(($this->embed)()[0])->toBe(EmbeddingProcessor::DONE);

    $vectors = collect(($this->vectors)())->whereNotNull('segment_id');

    expect($vectors->pluck('segment_id')->sort()->values()->all())->toBe($segments->pluck('id')->sort()->values()->all());

    foreach ($segments as $segment) {
        expect($vectors->firstWhere('segment_id', $segment->id)['embedding'])->toBe(($this->vectorText)($segment->masked_text));
    }
});

it('stores a vector for each comment and each segment, under the model the bridge named with the manifest\'s revision and hashes', function () {
    $first = ($this->comment)('The parcel came late.');
    $second = ($this->comment)('Support was kind, [PER] helped.');
    $segment = ($this->segment)($first, 0, 'The parcel came late.');

    expect(($this->embed)()[0])->toBe(EmbeddingProcessor::DONE);

    $model = RegisteredModel::query()->where('task', 'embed')->sole();
    $vectors = collect(($this->vectors)());

    expect($model->only(['name', 'revision', 'file_hash']))->toBe([
        'name' => StubBridge::EMBED_MODEL,
        'revision' => 'Example/stub-embedder@'.str_repeat('1', 40),
        'file_hash' => 'embed/model.onnx:'.str_repeat('d', 63).'1,embed/tokenizer.json:'.str_repeat('c', 63).'1',
    ])
        ->and($vectors)->toHaveCount(3)
        ->and($vectors->pluck('model_id')->unique()->all())->toBe([$model->id])
        ->and($vectors->firstWhere('comment_id', $first->id)['embedding'])->toBe(($this->vectorText)('The parcel came late.'))
        ->and($vectors->firstWhere('comment_id', $second->id)['embedding'])->toBe(($this->vectorText)('Support was kind, [PER] helped.'))
        ->and($vectors->firstWhere('segment_id', $segment->id)['window_ordinal'])->toBe(0)
        ->and(($this->workspaceRow)()->embedding_model_id)->toBe($model->id);

    $run = app(WorkspaceContext::class)->run($this->workspace, fn (): AnalysisRun => AnalysisRun::query()->sole());

    expect($run->kind)->toBe('embed')
        ->and($run->status)->toBe('done')
        ->and($run->reason)->toBeNull()
        // jsonb keeps its keys in an order of its own.
        ->and($run->counts)->toEqualCanonicalizing(['batches' => 1, 'texts_sent' => 3, 'vectors_stored' => 3, 'wrong_answers' => 0, 'faults' => 0])
        ->and($run->model_versions)->toBe(['embed' => $model->id]);
});

it('embeds a long comment as overlapping windows of whole sentences, one vector each, the same windows on every run', function () {
    config(['embedding.window_chars' => 40]);
    // Four sentences of 15 characters each (with their space), then one of 50 that is cut on its own.
    $sentences = ['One is a test. ', 'Two is a test. ', 'Six is a test. ', 'Ten is a test. '];
    // Capitalised, so the sentence rules end the sentence before it.
    $long = 'Word '.str_repeat('word ', 8).'end.';
    $text = implode('', $sentences).$long;
    $comment = ($this->comment)($text);

    $windows = (new Windows(40))->of($text);

    // Two sentences fit in 40; each next window starts with the last sentence of the one before.
    expect(array_slice($windows, 0, 3))->toBe([$sentences[0].$sentences[1], $sentences[1].$sentences[2], $sentences[2].$sentences[3]])
        // The long sentence is cut after its last white space within the limit, each part alone, with no overlap into it.
        ->and(array_slice($windows, 3))->toBe(['Word '.str_repeat('word ', 7), 'word end.'])
        ->and(implode('', array_slice($windows, 3)))->toBe($long)
        ->and(array_map(fn (string $window): int => mb_strlen($window), $windows))->each->toBeLessThanOrEqual(40);

    ($this->embed)();
    $stored = collect(($this->vectors)())->where('comment_id', $comment->id)->sortBy('window_ordinal')->values();

    expect($stored->pluck('window_ordinal')->all())->toBe([0, 1, 2, 3, 4])
        ->and($stored->pluck('embedding')->all())->toBe(array_map($this->vectorText, $windows))
        // Window 0 goes last: its vector says the comment is done.
        ->and(embedTextsSent($this->transport))->toBe([[...array_slice($windows, 1), $windows[0]]]);

    // Another run cuts the same windows: with the vectors gone, the same texts go out again.
    app(WorkspaceContext::class)->run($this->workspace, fn () => Embedding::query()->delete());
    ($this->embed)();

    expect(embedTextsSent($this->transport)[1])->toBe(embedTextsSent($this->transport)[0])
        ->and((new Windows(40))->of($text))->toBe($windows)
        // A comment within the limit is window 0 alone.
        ->and((new Windows(40))->of('Short.'))->toBe(['Short.']);
});

it('takes up a comment whose windows a run stored only in part, and stores window 0 only beside the others', function () {
    config(['embedding.window_chars' => 20, 'embedding.batch_texts' => 2]);
    $text = 'Aaaa aaaa aaaa. Bbbb bbbb bbbb. Cccc cccc cccc. Dddd dddd dddd.';
    $comment = ($this->comment)($text);
    $windows = (new Windows(20))->of($text);
    // The first job answers; the second is refused, so the run pauses with two windows stored.
    $this->bridge->embedScript(['ok', 'refuse']);

    ($this->embed)();

    expect(collect(($this->vectors)())->pluck('window_ordinal')->all())->toBe([1, 2]);

    app(WorkspaceContext::class)->run($this->workspace, fn () => Workspace::withoutTimestamps(fn () => Workspace::query()->whereKey($this->workspace)->update(['embed_paused_until' => null])));
    ($this->embed)();

    expect(collect(($this->vectors)())->sortBy('window_ordinal')->pluck('window_ordinal')->all())->toBe(range(0, count($windows) - 1))
        ->and($comment->id)->toBeInt();
});

it('sends at most 32 texts to a job, and nothing on a second run for what already has its vector', function () {
    foreach (range(1, 40) as $n) {
        ($this->comment)("Comment number {$n}.");
    }

    ($this->embed)();

    expect($this->bridge->embedBatches())->toBe([32, 8])
        ->and(($this->vectors)())->toHaveCount(40);

    $before = $this->bridge->embedSubmissions();
    ($this->embed)();

    expect($this->bridge->embedSubmissions())->toBe($before);

    // A smaller batch setting is kept to.
    ($this->comment)('One more.');
    ($this->comment)('And another.');
    ($this->comment)('And a third.');
    config(['embedding.batch_texts' => 2]);
    ($this->embed)();

    expect(array_slice($this->bridge->embedBatches(), 2))->toBe([2, 1]);
});

it('sends only masked text: a planted original never reaches the bridge\'s embed task, a table, a queue payload or a log', function () {
    withMasking();
    config(['queue.default' => 'database', 'cache.default' => 'database']);
    Cache::forgetDriver('database');
    $payloads = [];
    DB::listen(function (QueryExecuted $query) use (&$payloads): void {
        if (str_starts_with($query->sql, 'insert into "jobs"')) {
            $payloads[] = (string) collect($query->bindings)->first(fn (mixed $value): bool => is_string($value) && str_starts_with($value, '{'));
        }
    });
    $planted = ['Ada Lovelace', 'planted.value@example.test'];

    importFile($this->editor, $this->source, "comment\n\"Ada Lovelace wrote from planted.value@example.test. The parcel was late.\"\n");
    // Capped, so a run that keeps queuing itself ends the worker; the empty queue asserted below then fails.
    Artisan::call('queue:work', ['--stop-when-empty' => true, '--sleep' => 0, '--max-jobs' => 50, '--max-time' => 120]);

    $sent = embedTextsSent($this->transport);
    $everything = [json_encode($sent), implode("\n", $payloads), implode("\n", $this->logged)];

    foreach (['comments', 'segments', 'embeddings', 'analysis_runs', 'mask_spans', 'import_rows', 'imports'] as $table) {
        $everything[] = everywhere($table)->get()->toJson();
    }

    $everything[] = DB::table('models')->get()->toJson();
    $everything[] = DB::table('jobs')->get()->toJson();
    $everything[] = DB::table('failed_jobs')->get()->toJson();

    // The comment and the two segments the masking stage stored with it.
    expect($sent)->toBe([['[PER] wrote from [EMAIL]. The parcel was late.', '[PER] wrote from [EMAIL]. ', 'The parcel was late.']])
        ->and(($this->vectors)())->toHaveCount(3)
        ->and(collect($payloads)->filter(fn (string $payload): bool => json_decode($payload, true)['displayName'] === EmbedWorkspaceJob::class))->not->toBeEmpty()
        ->and(DB::table('jobs')->count())->toBe(0);

    foreach ($planted as $value) {
        expect(implode("\n", $everything))->not->toContain($value);
    }
});

it('refuses each wrong answer and stores nothing of it, and pauses once wrong answers come past the retries', function (string $step) {
    // On a whole second, so the pause is the configured one with nothing added for a part of a second.
    $this->freezeSecond();
    config(['masking.retries' => 0]);
    ($this->comment)('The parcel came late.');
    ($this->comment)('Support was kind.');
    $this->bridge->embedScript([$step]);

    expect(($this->embed)())->toBe([EmbeddingProcessor::PAUSED, 30, EmbeddingProcessor::INVALID_ANSWER, 0])
        ->and(($this->vectors)())->toBe([])
        ->and(RegisteredModel::query()->where('task', 'embed')->count())->toBe(0)
        ->and(($this->workspaceRow)()->embed_paused_until)->not->toBeNull()
        ->and(app(WorkspaceContext::class)->run($this->workspace, fn (): array => AnalysisRun::query()->sole()->only(['status', 'reason'])))->toBe(['status' => 'paused', 'reason' => 'bridge_invalid_answer'])
        ->and(app(WorkspaceContext::class)->run($this->workspace, fn (): array => AnalysisRun::query()->sole()->counts))->toEqualCanonicalizing(['batches' => 0, 'texts_sent' => 2, 'vectors_stored' => 0, 'wrong_answers' => 1, 'faults' => 0])
        ->and(implode("\n", $this->logged))->toContain('Embedding answer refused.', '"reason":"bridge_invalid_answer"');
})->with(['fewer_vectors', 'more_vectors', 'wrong_dimensions', 'non_finite', 'zero_vector', 'not_unit', 'bad_model']);

it('sends a batch again after one wrong answer within the retries, and stores the good answer only', function () {
    ($this->comment)('The parcel came late.');
    $this->bridge->embedScript(['zero_vector', 'ok']);

    expect(($this->embed)()[0])->toBe(EmbeddingProcessor::DONE)
        ->and(($this->vectors)())->toHaveCount(1)
        ->and(($this->vectors)()[0]['embedding'])->toBe(($this->vectorText)('The parcel came late.'))
        ->and(app(WorkspaceContext::class)->run($this->workspace, fn (): array => AnalysisRun::query()->sole()->counts))->toMatchArray(['wrong_answers' => 1, 'vectors_stored' => 1]);
});

it('pauses on every bridge failure, and never stores or marks a text', function (array $script, string $reason, string $outcome) {
    config(['masking.retries' => 1]);
    ($this->comment)('The parcel came late.');
    $this->bridge->embedScript($script);

    $result = ($this->embed)();

    expect($result[0])->toBe($outcome)
        ->and($result[2])->toBe($reason)
        ->and(($this->vectors)())->toBe([])
        ->and(($this->workspaceRow)()->embed_paused_until)->not->toBeNull()
        ->and(($this->workspaceRow)()->embed_lease)->toBeNull()
        ->and(implode("\n", $this->logged))->toContain('Embedding paused.', "\"reason\":\"{$reason}\"");

    // The pause holds a run queued meanwhile back (a pause of a second may be over already); once it ends, the text is embedded.
    if ($result[1] > 1) {
        expect(($this->embed)()[0])->toBe(EmbeddingProcessor::PAUSED);
    }

    app(WorkspaceContext::class)->run($this->workspace, fn () => Workspace::withoutTimestamps(fn () => Workspace::query()->whereKey($this->workspace)->update(['embed_paused_until' => null])));

    expect(($this->embed)()[0])->toBe(EmbeddingProcessor::DONE)
        ->and(($this->vectors)())->toHaveCount(1);
})->with([
    'unreachable' => [['unreachable', 'unreachable'], 'bridge_unreachable', EmbeddingProcessor::PAUSED],
    'busy' => [['busy'], 'bridge_busy', EmbeddingProcessor::PAUSED],
    'draining' => [['draining', 'draining'], 'bridge_busy', EmbeddingProcessor::PAUSED],
    'server error' => [['error'], 'bridge_unavailable', EmbeddingProcessor::PAUSED],
    'something else at the address' => [['not_found'], 'bridge_unavailable', EmbeddingProcessor::PAUSED],
    'a page' => [['html'], 'bridge_unavailable', EmbeddingProcessor::PAUSED],
    'jobs that vanish' => [['vanish', 'vanish'], 'bridge_unavailable', EmbeddingProcessor::PAUSED],
    'jobs that time out' => [['timed_out', 'timed_out'], 'bridge_failing', EmbeddingProcessor::PAUSED],
    'workers that crash' => [['crashed', 'crashed'], 'bridge_failing', EmbeddingProcessor::PAUSED],
    'a failed task' => [['failed', 'failed'], 'bridge_failing', EmbeddingProcessor::PAUSED],
    'a restart' => [['start_failed'], 'bridge_interrupted', EmbeddingProcessor::PAUSED],
    'a cancel' => [['cancelled'], 'bridge_interrupted', EmbeddingProcessor::PAUSED],
    'a refused request' => [['refuse'], 'bridge_refused', EmbeddingProcessor::STOPPED],
]);

it('pauses without bridge settings or without the model\'s manifest, and asks the bridge nothing', function (Closure $breakIt, string $reason) {
    ($this->comment)('The parcel came late.');
    $breakIt();

    expect(($this->embed)())->toBe([EmbeddingProcessor::STOPPED, 30, $reason, 0])
        ->and($this->bridge->embedSubmissions())->toBe(0)
        ->and(($this->vectors)())->toBe([]);
})->with([
    'no bridge settings' => [function () {
        app()->forgetInstance(Client::class);
        config(['ai_bridge.url' => null, 'ai_bridge.token' => null]);
    }, 'bridge_not_configured'],
    'no manifest folder' => [fn () => config(['embedding.model_manifest_dir' => '']), 'model_provenance_missing'],
    'a manifest without the tokenizer' => [function () {
        $folder = embeddingManifest();
        $manifest = json_decode((string) file_get_contents("{$folder}/embed/manifest.json"), true);
        unset($manifest['files']['tokenizer.json']);
        file_put_contents("{$folder}/embed/manifest.json", json_encode($manifest));
        config(['embedding.model_manifest_dir' => $folder]);
    }, 'model_provenance_missing'],
]);

it('stores nothing under a model the bridge now names in place of the workspace\'s, and pauses for a re-embed', function () {
    $comment = ($this->comment)('The parcel came late.');
    ($this->embed)();
    $modelA = ($this->workspaceRow)()->embedding_model_id;

    ($this->comment)('Support was kind.');
    $this->bridge->reportEmbedModel('stub-embed-model-b');

    expect(($this->embed)())->toBe([EmbeddingProcessor::STOPPED, 30, EmbeddingProcessor::REEMBED_NEEDED, 0])
        ->and(collect(($this->vectors)())->pluck('model_id')->all())->toBe([$modelA])
        ->and(collect(($this->vectors)())->pluck('comment_id')->all())->toBe([$comment->id])
        // The new model is not even registered: nothing may carry it yet.
        ->and(RegisteredModel::query()->where('task', 'embed')->pluck('name')->all())->toBe([StubBridge::EMBED_MODEL])
        ->and(($this->workspaceRow)()->embedding_model_id)->toBe($modelA);
});

it('sends nothing once the manifest gives other model files than the workspace\'s vectors carry, and pauses for a re-embed', function () {
    ($this->comment)('The parcel came late.');
    ($this->embed)();
    ($this->comment)('Support was kind.');
    config(['embedding.model_manifest_dir' => embeddingManifest('2')]);
    $before = $this->bridge->embedSubmissions();

    expect(($this->embed)()[2])->toBe(EmbeddingProcessor::REEMBED_NEEDED)
        ->and($this->bridge->embedSubmissions())->toBe($before)
        ->and(($this->vectors)())->toHaveCount(1);
});

it('rebuilds every comment and segment under the new model beside the old vectors, then switches and deletes the old ones', function () {
    $first = ($this->comment)('The parcel came late.');
    ($this->segment)($first, 0, 'The parcel came late.');
    ($this->comment)('Support was kind.');
    ($this->embed)();
    $modelA = ($this->workspaceRow)()->embedding_model_id;

    $this->bridge->reportEmbedModel('stub-embed-model-b');
    config(['embedding.model_manifest_dir' => embeddingManifest('2')]);
    ($this->comment)('Stored after the upgrade.');

    expect(($this->rebuild)())->toBe(0)
        ->and(Artisan::output())->toContain('Rebuilt. Vectors of the current model: 4');

    $modelB = RegisteredModel::query()->where('name', 'stub-embed-model-b')->sole();
    $vectors = collect(($this->vectors)());

    expect(($this->workspaceRow)()->embedding_model_id)->toBe($modelB->id)
        ->and($modelB->revision)->toBe('Example/stub-embedder@'.str_repeat('2', 40))
        ->and($vectors)->toHaveCount(4)
        ->and($vectors->pluck('model_id')->unique()->all())->toBe([$modelB->id])
        ->and($vectors->pluck('model_id')->all())->not->toContain($modelA)
        ->and(app(WorkspaceContext::class)->run($this->workspace, fn (): array => AnalysisRun::query()->where('kind', 'embed_rebuild')->pluck('status')->all()))->toBe(['done']);

    // The stage goes on under the new model.
    ($this->comment)('Stored after the rebuild.');

    expect(($this->embed)()[0])->toBe(EmbeddingProcessor::DONE)
        ->and(collect(($this->vectors)())->pluck('model_id')->unique()->all())->toBe([$modelB->id]);
});

it('keeps the old model current through a rebuild that stops part-way, never reads a mix, and finishes on a second rebuild', function () {
    foreach (range(1, 5) as $n) {
        ($this->comment)("Comment number {$n}.");
    }

    ($this->embed)();
    $modelA = ($this->workspaceRow)()->embedding_model_id;
    $this->bridge->reportEmbedModel('stub-embed-model-b');
    config(['embedding.batch_texts' => 2]);
    // The first job answers, the second meets a failing bridge.
    $this->bridge->embedScript(['ok', 'error']);

    expect(($this->rebuild)())->toBe(1)
        ->and(Artisan::output())->toContain('The rebuild paused (bridge_unavailable)');

    $modelB = RegisteredModel::query()->where('name', 'stub-embed-model-b')->sole()->id;
    $current = fn (): array => app(WorkspaceContext::class)->run($this->workspace, fn (): array => Embedding::query()->ofCurrentModel()->pluck('model_id')->all());

    // Both models' vectors are stored, and the helper reads only the current one's.
    expect(collect(($this->vectors)())->countBy('model_id')->all())->toBe([$modelA => 5, $modelB => 2])
        ->and(($this->workspaceRow)()->embedding_model_id)->toBe($modelA)
        ->and($current())->toBe(array_fill(0, 5, $modelA));

    // Meanwhile the stage stores nothing under the new model for a comment stored now.
    app(WorkspaceContext::class)->run($this->workspace, fn () => Workspace::withoutTimestamps(fn () => Workspace::query()->whereKey($this->workspace)->update(['embed_paused_until' => null])));
    ($this->comment)('Comment number 6.');

    expect(($this->embed)()[2])->toBe(EmbeddingProcessor::REEMBED_NEEDED)
        ->and(collect(($this->vectors)())->countBy('model_id')->all())->toBe([$modelA => 5, $modelB => 2])
        ->and($current())->toBe(array_fill(0, 5, $modelA));

    expect(($this->rebuild)())->toBe(0)
        ->and(collect(($this->vectors)())->countBy('model_id')->all())->toBe([$modelB => 6])
        ->and($current())->toBe(array_fill(0, 6, $modelB))
        // Jobs of 5 (model A), 2 (the first rebuild), 1 (refused by the stage), then the second rebuild sent only the four texts left.
        ->and($this->bridge->embedBatches())->toBe([5, 2, 1, 2, 2]);
});

it('reads no vectors through the helper while a workspace has no current model, whatever is stored', function () {
    $comment = ($this->comment)('The parcel came late.');
    $model = RegisteredModel::query()->create(['task' => 'embed', 'name' => 'stray', 'revision' => 'r', 'file_hash' => 'h']);
    app(WorkspaceContext::class)->run($this->workspace, fn () => Embedding::query()->create(['comment_id' => $comment->id, 'model_id' => $model->id, 'embedding' => ($this->vectorText)('x')]));

    expect(app(WorkspaceContext::class)->run($this->workspace, fn (): int => Embedding::query()->ofCurrentModel()->count()))->toBe(0)
        ->and(app(WorkspaceContext::class)->run($this->workspace, fn (): int => Embedding::query()->count()))->toBe(1);
});

it('refuses a rebuild while another run holds the workspace, and changes nothing', function () {
    ($this->comment)('The parcel came late.');
    app(WorkspaceContext::class)->run($this->workspace, fn () => app(EmbeddingLease::class)->take($this->workspace));

    expect(($this->rebuild)())->toBe(1)
        ->and(Artisan::output())->toContain('Another embedding run works in this workspace')
        ->and(($this->embed)()[0])->toBe(EmbeddingProcessor::PAUSED)
        ->and($this->bridge->embedSubmissions())->toBe(0)
        ->and(($this->vectors)())->toBe([]);
});

it('reads no rows in a run that carries no workspace', function () {
    ($this->comment)('The parcel came late.');

    $outcome = app(WorkspaceContext::class)->runIn(null, fn (): array => app(EmbeddingProcessor::class)->run($this->workspace, microtime(true) + 30, microtime(true) + 50));

    expect($outcome[0])->toBe(EmbeddingProcessor::DONE)
        ->and($this->bridge->embedSubmissions())->toBe(0)
        ->and(($this->vectors)())->toBe([]);
});

it('holds row-level security for embeddings: another workspace\'s vectors are neither seen nor written with bare SQL', function () {
    $other = actor(Role::Editor);
    $theirs = ($this->comment)('Theirs came late.', $other->workspace, sourceIn($other->workspace)->id);
    ($this->embed)($other->workspace->id);
    $model = RegisteredModel::query()->where('task', 'embed')->value('id');

    app(WorkspaceContext::class)->run($this->workspace, function () use ($theirs, $model, $other): void {
        expect(DB::scalar('select count(*) from embeddings'))->toBe(0)
            ->and(DB::affectingStatement('update embeddings set window_ordinal = 7'))->toBe(0)
            ->and(DB::affectingStatement('delete from embeddings'))->toBe(0)
            ->and(fn () => DB::transaction(fn () => DB::insert('insert into embeddings (workspace_id, comment_id, model_id, embedding) values (?, ?, ?, array_fill(0.5, array[384])::vector)', [$other->workspace->id, $theirs->id, $model])))
            ->toThrow(QueryException::class, 'row-level security');
    });

    expect(collect(($this->vectors)())->pluck('window_ordinal')->all())->toBe([0]);
});

it('queues the embedding of a workspace when a comment is stored, with the workspace id as its only payload', function () {
    withMasking();
    config(['queue.default' => 'database', 'cache.default' => 'database']);
    Cache::forgetDriver('database');

    DB::transaction(function () {
        ($this->comment)('The parcel came late.');
        ($this->comment)('Support was kind.');

        // Queued when the transaction that stored them commits, not before.
        expect(DB::table('jobs')->count())->toBe(0);
    });

    $payloads = DB::table('jobs')->pluck('payload')->map(fn (string $payload): array => json_decode($payload, true))->all();

    // Unique per workspace while it waits: two stored comments queue one run.
    expect($payloads)->toHaveCount(1)
        ->and($payloads[0]['displayName'])->toBe(EmbedWorkspaceJob::class)
        ->and($payloads[0]['workspaceId'])->toBe($this->workspace)
        ->and(unserialize($payloads[0]['data']['command'])->workspaceId)->toBe($this->workspace);

    // Capped, so a run that keeps queuing itself ends the worker; the empty queue asserted below then fails.
    Artisan::call('queue:work', ['--stop-when-empty' => true, '--sleep' => 0, '--max-jobs' => 50, '--max-time' => 120]);

    expect(($this->vectors)())->toHaveCount(2)
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0);
});

it('queues nothing on the synchronous queue, where the scheduled resume queues the embedding', function () {
    Bus::fake([EmbedWorkspaceJob::class]);
    ($this->comment)('The parcel came late.');

    Bus::assertNotDispatched(EmbedWorkspaceJob::class);

    $quiet = actor(Role::Editor);
    $paused = actor(Role::Editor);
    commentIn($paused->workspace, sourceIn($paused->workspace), 'Paused workspace.');
    app(WorkspaceContext::class)->run($paused->workspace->id, fn () => Workspace::withoutTimestamps(fn () => Workspace::query()->whereKey($paused->workspace->id)->update(['embed_paused_until' => now()->utc()->addHour()])));

    Artisan::call('embeddings:resume');

    // Only the workspace with a pending text, not paused: not the one with nothing, not the paused one.
    Bus::assertDispatchedTimes(EmbedWorkspaceJob::class, 1);
    Bus::assertDispatched(EmbedWorkspaceJob::class, fn (EmbedWorkspaceJob $job): bool => $job->workspaceId === $this->workspace);
    expect(Artisan::output())->toContain('workspaces with pending texts: 1')
        ->and($quiet->workspace->id)->toBeInt();
});

it('queues the next run at once when its time is up, after a delay for a bridge that waits, and none for a pause a maintainer must end', function (array $script, ?int $delay) {
    Bus::fake([EmbedWorkspaceJob::class]);
    $this->freezeSecond();
    config(['masking.retries' => 0]);
    ($this->comment)('The parcel came late.');
    $this->bridge->embedScript($script);
    $job = onTheQueue(new EmbedWorkspaceJob($this->workspace));

    app(WorkspaceContext::class)->run($this->workspace, fn () => $job->handle(app(EmbeddingProcessor::class)));

    if ($delay === null) {
        Bus::assertNotDispatched(EmbedWorkspaceJob::class);
    } else {
        Bus::assertDispatched(EmbedWorkspaceJob::class, fn (EmbedWorkspaceJob $next): bool => $next->workspaceId === $this->workspace && $next->delay === $delay);
    }
})->with([
    'a server error' => [['error'], 30],
    'a refused request' => [['refuse'], null],
    'done' => [['ok'], null],
]);

it('never queues the next run at once after a run that stored nothing, on every path, and pauses with the path\'s own code', function (string $path, string $reason) {
    Bus::fake([EmbedWorkspaceJob::class]);
    // The review's settings: a fresh run has under 900 ms to spare. A pause of a second, so only the least delay is left to hold the next run back.
    config(['ai_bridge.request_timeout_ms' => 2000, 'embedding.task_timeout_ms' => 20000, 'embedding.job_seconds' => 20, 'embedding.job_timeout' => 29, 'masking.retries' => 3, 'masking.pause_seconds' => 1]);
    $this->freezeSecond();
    $clock = new StillClock;
    app()->instance(MaskingClock::class, $clock);
    ($this->comment)('The parcel came late.');
    $moved = false;

    if ($path === 'setup') {
        // Taking the lease used more than the time to spare.
        DB::listen(function (QueryExecuted $query) use ($clock, &$moved): void {
            if (! $moved && str_contains($query->sql, 'embed_lease')) {
                $moved = true;
                $clock->advance(1.0);
            }
        });
    } elseif ($path === 'time up') {
        config(['embedding.job_seconds' => 0]);
    } elseif ($path === 'embedder later') {
        // Preparing the batch used the last of the time, after the run's own check and before the embedder's.
        $clock->onRead = function (StillClock $clock) use (&$moved): void {
            if (! $moved && collect(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS))->contains('class', TextBatchClient::class)) {
                $moved = true;
                $clock->advance(1.0);
            }
        };
    } elseif ($path === 'busy') {
        // A 429 with Retry-After: 1.
        $this->bridge->embedScript(['busy']);
    } elseif ($path === 'unreachable') {
        // The submission takes the whole request timeout and finds nothing answering.
        $this->bridge->embedScript(['unreachable']);
        $this->transport->afterEachSubmission(fn () => $clock->advance(2));
    } else {
        $this->bridge->embedScript(['zero_vector']);
        $this->transport->afterEachSubmission(fn () => $clock->advance(1));
    }

    $job = onTheQueue(new EmbedWorkspaceJob($this->workspace));
    app(WorkspaceContext::class)->run($this->workspace, fn () => $job->handle(app(EmbeddingProcessor::class)));

    Bus::assertDispatchedTimes(EmbedWorkspaceJob::class, 1);
    Bus::assertDispatched(EmbedWorkspaceJob::class, fn (EmbedWorkspaceJob $next): bool => $next->workspaceId === $this->workspace && $next->delay === EmbeddingProcessor::IDLE_MIN_SECONDS);
    expect(($this->vectors)())->toBe([])
        ->and(($this->workspaceRow)()->embed_paused_until)->not->toBeNull()
        ->and(($this->workspaceRow)()->embed_idle_runs)->toBe(1)
        ->and(app(WorkspaceContext::class)->run($this->workspace, fn (): ?string => AnalysisRun::query()->sole()->reason))->toBe($reason);

    if (in_array($path, ['setup', 'time up', 'embedder later'], true)) {
        expect($this->transport->bodies)->toBe([]);
    }

    // The clock moved where the path says, so the run reached that point before it paused.
    if (in_array($path, ['setup', 'embedder later'], true)) {
        expect($moved)->toBeTrue();
    }
})->with([
    'setup out of time' => ['setup', EmbeddingProcessor::NO_TIME],
    'time up before a batch' => ['time up', EmbeddingProcessor::NO_TIME],
    'the embedder has no time before any submission' => ['embedder later', EmbeddingProcessor::NO_TIME],
    'a busy bridge' => ['busy', 'bridge_busy'],
    'an unreachable bridge' => ['unreachable', 'bridge_unreachable'],
    'a wrong answer, then no time' => ['wrong answer', EmbeddingProcessor::NO_TIME],
]);

it('doubles the delay across runs in a row that store nothing, stops at the cap, and starts again after a run that stores a batch', function () {
    Bus::fake([EmbedWorkspaceJob::class]);
    config(['ai_bridge.request_timeout_ms' => 2000, 'embedding.task_timeout_ms' => 20000, 'embedding.job_seconds' => 20, 'embedding.job_timeout' => 29, 'masking.retries' => 3, 'masking.pause_seconds' => 1, 'embedding.batch_texts' => 1]);
    $this->freezeSecond();
    $clock = new StillClock;
    app()->instance(MaskingClock::class, $clock);
    ($this->comment)('The parcel came late.');
    ($this->comment)('Support was kind.');
    $next = onTheQueue(new EmbedWorkspaceJob($this->workspace));
    $delays = [];
    $runNext = function () use (&$next, &$delays): void {
        $before = Bus::dispatched(EmbedWorkspaceJob::class)->count();
        app(WorkspaceContext::class)->run($this->workspace, fn () => $next->handle(app(EmbeddingProcessor::class)));
        $queued = Bus::dispatched(EmbedWorkspaceJob::class)->values();
        expect($queued)->toHaveCount($before + 1);
        $next = onTheQueue($queued->last());
        $delays[] = $next->delay;
        // As the end of the pause and the worker that takes up the queued run would.
        app(WorkspaceContext::class)->run($this->workspace, fn () => Workspace::withoutTimestamps(fn () => Workspace::query()->whereKey($this->workspace)->update(['embed_paused_until' => null])));
        (new UniqueLock(app(CacheRepository::class)))->release($next);
    };

    for ($run = 0; $run < 8; $run++) {
        $this->bridge->embedScript(['busy']);
        $runNext();
    }

    expect($delays)->toBe([5, 10, 20, 40, 80, 160, 300, 300])
        ->and(EmbeddingProcessor::IDLE_MAX_SECONDS)->toBe(300)
        ->and(($this->workspaceRow)()->embed_idle_runs)->toBe(8);

    // A run that stores a batch and has no time for the next queues it at once, its count back to none.
    $this->transport->afterEachSubmission(fn () => $clock->advance(1));
    $runNext();

    expect(($this->vectors)())->toHaveCount(1)
        ->and(array_slice($delays, -1))->toBe([null])
        ->and(($this->workspaceRow)()->embed_idle_runs)->toBe(0);

    $this->transport->afterEachSubmission(fn () => null);
    $this->bridge->embedScript(['busy']);
    $runNext();

    expect(array_slice($delays, -1))->toBe([EmbeddingProcessor::IDLE_MIN_SECONDS])
        ->and(($this->workspaceRow)()->embed_idle_runs)->toBe(1);
});

it('never queues a run at once through an outage where every submission times out, run after run', function () {
    Bus::fake([EmbedWorkspaceJob::class]);
    // The review's sequence: a 2 s request, a 20 s task, a 29 s job, and a submission that takes the whole request and fails.
    config(['ai_bridge.request_timeout_ms' => 2000, 'embedding.task_timeout_ms' => 20000, 'embedding.job_seconds' => 20, 'embedding.job_timeout' => 29, 'masking.retries' => 3]);
    $this->freezeSecond();
    $clock = new StillClock;
    app()->instance(MaskingClock::class, $clock);
    ($this->comment)('The parcel came late.');
    $this->transport->afterEachSubmission(fn () => $clock->advance(2));
    $next = onTheQueue(new EmbedWorkspaceJob($this->workspace));
    $delays = [];

    expect(EmbeddingSettings::problems(512, 32, 20000, 20, 29, 2000, 90))->toBe([]);

    for ($run = 0; $run < 5; $run++) {
        $this->bridge->embedScript(['unreachable']);
        app(WorkspaceContext::class)->run($this->workspace, fn () => $next->handle(app(EmbeddingProcessor::class)));
        $next = onTheQueue(Bus::dispatched(EmbedWorkspaceJob::class)->values()->last());
        $delays[] = $next->delay;
        app(WorkspaceContext::class)->run($this->workspace, fn () => Workspace::withoutTimestamps(fn () => Workspace::query()->whereKey($this->workspace)->update(['embed_paused_until' => null])));
        (new UniqueLock(app(CacheRepository::class)))->release($next);
    }

    // The bridge's own wait (the retry's 250 ms, to the second) is under the least delay, which doubles.
    expect(Bus::dispatched(EmbedWorkspaceJob::class))->toHaveCount(5)
        ->and($delays)->toBe([5, 10, 20, 40, 80])
        ->and(count($this->transport->bodies))->toBe(5)
        ->and(app(WorkspaceContext::class)->run($this->workspace, fn (): array => AnalysisRun::query()->pluck('reason')->unique()->values()->all()))->toBe(['bridge_unreachable']);
});

it('keeps the count of runs that stored nothing on the workspace, so a run queued for a new comment meanwhile waits the next step', function () {
    Bus::fake([EmbedWorkspaceJob::class]);
    // Not the synchronous queue, so storing a comment queues its run.
    config(['queue.default' => 'database', 'ai_bridge.request_timeout_ms' => 2000, 'embedding.task_timeout_ms' => 20000, 'embedding.job_seconds' => 20, 'embedding.job_timeout' => 29, 'masking.retries' => 3, 'masking.pause_seconds' => 1]);
    $this->freezeSecond();
    app()->instance(MaskingClock::class, new StillClock);
    $queued = fn (): array => Bus::dispatched(EmbedWorkspaceJob::class)->values()->all();
    // As a worker runs it: the unique lock goes first, so another run can be queued from here on.
    $work = function (EmbedWorkspaceJob $job): void {
        (new UniqueLock(app(CacheRepository::class)))->release($job);
        app(WorkspaceContext::class)->run($this->workspace, fn () => onTheQueue($job)->handle(app(EmbeddingProcessor::class)));
    };
    // The new comment is stored while the third run waits for the bridge, under its lease.
    $leased = null;
    $this->transport->afterEachSubmission(function (int $submission) use (&$leased): void {
        if ($submission === 3) {
            $leased = ($this->workspaceRow)()->embed_lease;
            ($this->comment)('Support was kind.');
        }
    });
    ($this->comment)('The parcel came late.');

    foreach ([5, 10] as $run => $delay) {
        $this->bridge->embedScript(['busy']);
        $work($queued()[$run]);
        expect($queued())->toHaveCount($run + 2)
            ->and($queued()[$run + 1]->delay)->toBe($delay);
        $this->travel($delay)->seconds();
    }

    $this->bridge->embedScript(['busy']);
    $work($queued()[2]);

    // The comment's run took the place of the third run's own next one, and has no delay.
    expect($leased)->toBeString()
        ->and($queued())->toHaveCount(4)
        ->and($queued()[3]->delay)->toBeNull()
        ->and(($this->workspaceRow)()->embed_idle_runs)->toBe(3);

    // It meets the third run's pause: it sends nothing, leaves the count and waits for the end of the pause.
    $work($queued()[3]);

    expect($this->transport->bodies)->toHaveCount(3)
        ->and($queued())->toHaveCount(5)
        ->and($queued()[4]->delay)->toBe(20)
        ->and(($this->workspaceRow)()->embed_idle_runs)->toBe(3);

    // Once the pause has ended the run it queued works, stores nothing, and waits the fourth step.
    $this->travel(20)->seconds();
    $this->bridge->embedScript(['busy']);
    $work($queued()[4]);

    expect($this->transport->bodies)->toHaveCount(4)
        ->and($queued())->toHaveCount(6)
        ->and($queued()[5]->delay)->toBe(40)
        ->and(($this->workspaceRow)()->embed_idle_runs)->toBe(4)
        ->and(($this->vectors)())->toBe([]);
});

it('keeps a run that stored nothing from starting before the least delay has passed, also at a fractional second', function () {
    Bus::fake([EmbedWorkspaceJob::class]);
    // A pause of a second: the least delay wins, and the part of the second it starts in is added after.
    config(['ai_bridge.request_timeout_ms' => 2000, 'embedding.task_timeout_ms' => 20000, 'embedding.job_seconds' => 20, 'embedding.job_timeout' => 29, 'masking.retries' => 3, 'masking.pause_seconds' => 1]);
    $clock = new StillClock;
    app()->instance(MaskingClock::class, $clock);
    ($this->comment)('The parcel came late.');
    $this->travelTo(Carbon::parse('2026-12-09 12:00:00.900', 'UTC'));
    $failedAt = Carbon::now()->getPreciseTimestamp(6) / 1e6;
    $moved = false;
    // Taking the lease used more than the time to spare.
    DB::listen(function (QueryExecuted $query) use ($clock, &$moved): void {
        if (! $moved && str_contains($query->sql, 'embed_lease')) {
            $moved = true;
            $clock->advance(1.0);
        }
    });
    $job = onTheQueue(new EmbedWorkspaceJob($this->workspace));

    app(WorkspaceContext::class)->run($this->workspace, fn () => $job->handle(app(EmbeddingProcessor::class)));

    $next = Bus::dispatched(EmbedWorkspaceJob::class)->sole();
    $pausedUntil = Carbon::parse(($this->workspaceRow)()->embed_paused_until, 'UTC');

    // The queue and the pause end on whole seconds of now; neither before the least delay has passed.
    expect($moved)->toBeTrue()
        ->and($next->delay)->toBe(EmbeddingProcessor::IDLE_MIN_SECONDS + 1)
        ->and(Carbon::now()->getTimestamp() + $next->delay)->toBeGreaterThanOrEqual($failedAt + EmbeddingProcessor::IDLE_MIN_SECONDS)
        ->and($pausedUntil->getTimestamp())->toBeGreaterThanOrEqual($failedAt + EmbeddingProcessor::IDLE_MIN_SECONDS)
        ->and(app(WorkspaceContext::class)->run($this->workspace, fn (): ?string => AnalysisRun::query()->sole()->reason))->toBe(EmbeddingProcessor::NO_TIME);
});

it('holds the unique lock of a queued run past its delay, however long the wait for an unreachable bridge', function () {
    Bus::fake([EmbedWorkspaceJob::class]);
    // The review's settings: a 29 s job, retries that wait 400 seconds, and the pause that sets the lock's length.
    config(['ai_bridge.request_timeout_ms' => 2000, 'embedding.task_timeout_ms' => 20000, 'embedding.job_seconds' => 20, 'embedding.job_timeout' => 29, 'masking.retries' => 3, 'masking.retry_base_ms' => 400000, 'masking.retry_max_ms' => 400000, 'masking.pause_seconds' => 300]);
    $this->freezeSecond();
    $clock = new StillClock;
    app()->instance(MaskingClock::class, $clock);
    ($this->comment)('The parcel came late.');
    // The submission takes the whole request timeout and finds nothing answering.
    $this->bridge->embedScript(['unreachable']);
    $this->transport->afterEachSubmission(fn () => $clock->advance(2));
    $job = onTheQueue(new EmbedWorkspaceJob($this->workspace));

    app(WorkspaceContext::class)->run($this->workspace, fn () => $job->handle(app(EmbeddingProcessor::class)));

    $next = Bus::dispatched(EmbedWorkspaceJob::class)->sole();

    expect($next->delay)->toBe(400)
        // The delay, the 29 s run, the longest pause of 300 s and the lease's 5 s.
        ->and($next->uniqueFor())->toBe(734)
        ->and(app(WorkspaceContext::class)->run($this->workspace, fn (): ?string => AnalysisRun::query()->sole()->reason))->toBe('bridge_unreachable');

    // Just after the queued run becomes due, the lock it took when it was queued still keeps a second one out.
    $this->travel($next->delay + 1)->seconds();

    expect((new UniqueLock(app(CacheRepository::class)))->acquire(new EmbedWorkspaceJob($this->workspace)))->toBeFalse();
});

it('never delays a rebuild: one that stored a batch and then finds nothing answering with no time to submit again goes on in a fresh run, with no pause', function () {
    ($this->comment)('The parcel came late.');
    ($this->comment)('Support was kind.');
    ($this->embed)();
    $this->bridge->reportEmbedModel('stub-embed-model-b');
    config(['ai_bridge.request_timeout_ms' => 2000, 'embedding.task_timeout_ms' => 20000, 'embedding.job_seconds' => 20, 'embedding.job_timeout' => 29, 'masking.retries' => 3, 'embedding.batch_texts' => 1]);
    $this->freezeSecond();
    $clock = new StillClock;
    app()->instance(MaskingClock::class, $clock);
    // As after an outage of queued runs: a rebuild neither waits for the count nor adds to it.
    $idle = fn (int $runs) => app(WorkspaceContext::class)->run($this->workspace, fn () => Workspace::withoutTimestamps(fn () => Workspace::query()->whereKey($this->workspace)->update(['embed_idle_runs' => $runs])));
    $idle(5);
    // The first batch is stored; the second submission takes the whole request timeout and finds nothing answering.
    $this->bridge->embedScript(['ok', 'unreachable']);
    $this->transport->afterEachSubmission(function (int $submission) use ($clock): void {
        if ($submission === 2) {
            $clock->advance(2);
        }
    });
    // A rebuild run as the command starts one: its time and its waits from now.
    $rebuild = fn (float $until): array => app(WorkspaceContext::class)->run($this->workspace, fn (): array => app(EmbeddingProcessor::class)->run($this->workspace, $until, $clock->now() + 26, rebuild: true));

    expect($rebuild($clock->now() + 20))->toBe([EmbeddingProcessor::MORE, 0, null, 1])
        // The first run's one job of both texts, then the rebuild's one job; the failed submission made none.
        ->and($this->bridge->embedBatches())->toBe([2, 1])
        ->and(($this->workspaceRow)()->embed_paused_until)->toBeNull()
        // The stored batch was progress.
        ->and(($this->workspaceRow)()->embed_idle_runs)->toBe(0)
        ->and(app(WorkspaceContext::class)->run($this->workspace, fn (): array => AnalysisRun::query()->where('kind', 'embed_rebuild')->pluck('reason')->all()))->toBe([null]);

    // A rebuild run that stores nothing is not delayed either, and leaves the count as it is.
    $idle(5);

    expect($rebuild($clock->now()))->toBe([EmbeddingProcessor::MORE, 0, null, 0])
        ->and(($this->workspaceRow)()->embed_paused_until)->toBeNull()
        ->and(($this->workspaceRow)()->embed_idle_runs)->toBe(5);
});

it('keeps a pause for a bridge\'s wait at least that wait, to the second the queue and the pause are kept to', function (string $now, int $seconds) {
    Bus::fake([EmbedWorkspaceJob::class]);
    // A batch stored, then a 429 with Retry-After: 1 after which no submission fits: only the bridge's wait holds the next run back.
    // A retry may wait four seconds, so the second the bridge asks for reaches the check that the next submission fits.
    config(['ai_bridge.request_timeout_ms' => 2000, 'embedding.task_timeout_ms' => 20000, 'embedding.job_seconds' => 20, 'embedding.job_timeout' => 29, 'masking.retries' => 3, 'masking.retry_max_ms' => 4000, 'embedding.batch_texts' => 1]);
    app()->instance(MaskingClock::class, new StillClock);
    ($this->comment)('The parcel came late.');
    ($this->comment)('Support was kind.');
    $this->bridge->embedScript(['ok', 'busy']);
    $this->travelTo(Carbon::parse($now, 'UTC'));
    $askedAt = Carbon::now()->getPreciseTimestamp(6) / 1e6;
    $job = onTheQueue(new EmbedWorkspaceJob($this->workspace));

    app(WorkspaceContext::class)->run($this->workspace, fn () => $job->handle(app(EmbeddingProcessor::class)));

    $next = Bus::dispatched(EmbedWorkspaceJob::class)->sole();
    $pausedUntil = Carbon::parse(($this->workspaceRow)()->embed_paused_until, 'UTC');

    // The queue and the pause end on whole seconds of now; neither ends before the second the bridge asked for.
    expect($next->delay)->toBe($seconds)
        ->and(($this->workspaceRow)()->embed_idle_runs)->toBe(0)
        ->and(Carbon::now()->getTimestamp() + $next->delay)->toBeGreaterThanOrEqual($askedAt + 1)
        ->and($pausedUntil->getTimestamp())->toBeGreaterThanOrEqual($askedAt + 1)
        ->and(($this->vectors)())->toHaveCount(1)
        ->and(app(WorkspaceContext::class)->run($this->workspace, fn (): ?string => AnalysisRun::query()->sole()->reason))->toBe('bridge_busy');
})->with([
    'at a fractional second' => ['2026-12-09 12:00:00.900', 2],
    'at a whole second' => ['2026-12-09 12:00:00.000', 1],
]);

it('keeps room for a run\'s setup: at the shortest settings the boot takes a fresh run sends its batch, one whose setup took longer waits, and one with a batch stored goes on at once', function () {
    Bus::fake([EmbedWorkspaceJob::class]);
    // The boot's boundary: 9 seconds less 4 of margins holds the request, the task, the poll, 100 ms and the setup's reserve.
    config(['ai_bridge.request_timeout_ms' => 400, 'embedding.task_timeout_ms' => 2000, 'embedding.job_seconds' => 4, 'embedding.job_timeout' => 9, 'embedding.batch_texts' => 1]);
    $this->freezeSecond();
    // No real time: only the setup the test simulates uses the run's time, however slow the runner.
    $clock = new StillClock;
    app()->instance(MaskingClock::class, $clock);
    // Taking the lease costs the run this many seconds of its time.
    $setup = 0.0;
    $events = [];
    DB::listen(function (QueryExecuted $query) use ($clock, &$setup, &$events): void {
        if (str_starts_with($query->sql, 'update') && str_contains($query->sql, '"embed_lease" =') && $setup !== null) {
            $events[] = 'lease';
            $clock->advance($setup);
            $setup = null;
        } elseif (str_contains($query->sql, 'from "comments"') && str_contains($query->sql, '"masked_text"')) {
            $events[] = 'pending texts';
        } elseif (str_starts_with($query->sql, 'update') && str_contains($query->sql, '"embed_paused_until" =')) {
            $events[] = 'pause';
        }
    });
    // The run's own check that a batch fits: a read of the clock in BridgeCalls::fits() called by the processor.
    $clock->onRead = function () use (&$events): void {
        $frames = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS);

        foreach ($frames as $index => $frame) {
            if (($frame['function'] ?? '') === 'fits' && ($frames[$index + 1]['class'] ?? '') === EmbeddingProcessor::class) {
                $events[] = 'budget check';
            }
        }
    };
    $this->transport->afterEachSubmission(function () use (&$events): void {
        $events[] = 'submission';
    });
    $runAfter = function (float $seconds) use (&$setup, &$events): array {
        [$setup, $events] = [$seconds, []];
        $job = onTheQueue(new EmbedWorkspaceJob($this->workspace));
        app(WorkspaceContext::class)->run($this->workspace, fn () => $job->handle(app(EmbeddingProcessor::class)));

        // Each kind of event where it first happened.
        return array_values(array_unique($events));
    };
    $delays = fn (): array => Bus::dispatched(EmbedWorkspaceJob::class)->map(fn (EmbedWorkspaceJob $next): ?int => $next->delay)->values()->all();

    expect(EmbeddingSettings::problems(512, 1, 2000, 4, 9, 400, 90))->toBe([]);

    ($this->comment)('The parcel came late.');

    expect($runAfter(EmbeddingSettings::SETUP_RESERVE_MS / 1000 - 0.25))->toBe(['lease', 'pending texts', 'budget check', 'submission'])
        ->and($this->bridge->embedSubmissions())->toBe(1)
        ->and(($this->vectors)())->toHaveCount(1)
        ->and($delays())->toBe([]);

    // Past the reserve: no batch, and the next run waits rather than starting at once with the same setup ahead.
    ($this->comment)('Support was kind.');

    expect($runAfter(EmbeddingSettings::SETUP_RESERVE_MS / 1000 + 0.1))->toBe(['lease', 'pending texts', 'budget check', 'pause'])
        ->and($this->bridge->embedSubmissions())->toBe(1)
        ->and($delays())->toBe([30])
        ->and(($this->workspaceRow)()->embed_paused_until)->not->toBeNull()
        ->and(app(WorkspaceContext::class)->run($this->workspace, fn (): ?string => AnalysisRun::query()->latest('id')->value('reason')))->toBe(EmbeddingProcessor::NO_TIME);

    // A run that stored a batch and has no time for the next queues the next run at once.
    app(WorkspaceContext::class)->run($this->workspace, fn () => Workspace::withoutTimestamps(fn () => Workspace::query()->whereKey($this->workspace)->update(['embed_paused_until' => null])));
    // As the worker does when it takes up the paused run's successor.
    (new UniqueLock(app(CacheRepository::class)))->release(new EmbedWorkspaceJob($this->workspace));
    ($this->comment)('The box was crushed.');
    $this->transport->afterEachSubmission(fn () => $clock->advance(1));
    $runAfter(0.0);

    expect($this->bridge->embedSubmissions())->toBe(2)
        ->and(($this->vectors)())->toHaveCount(2)
        ->and($delays())->toBe([30, null]);
});

it('pauses for at least its wait a busy bridge after which no submission fits in the run, and never queues the next run at once', function () {
    Bus::fake([EmbedWorkspaceJob::class]);
    // The review's settings: a fresh run has under 900 ms to spare, less than the second the bridge asks for.
    config(['ai_bridge.request_timeout_ms' => 2000, 'embedding.task_timeout_ms' => 20000, 'embedding.job_seconds' => 20, 'embedding.job_timeout' => 29, 'masking.retries' => 3, 'masking.retry_max_ms' => 4000]);
    $this->freezeSecond();
    $clock = new FakeClock;
    app()->instance(MaskingClock::class, $clock);
    ($this->comment)('The parcel came late.');
    // A 429 with Retry-After: 1.
    $this->bridge->embedScript(['busy']);
    $job = onTheQueue(new EmbedWorkspaceJob($this->workspace));

    expect(EmbeddingSettings::problems(512, 32, 20000, 20, 29, 2000, 90))->toBe([]);

    app(WorkspaceContext::class)->run($this->workspace, fn () => $job->handle(app(EmbeddingProcessor::class)));

    Bus::assertDispatchedTimes(EmbedWorkspaceJob::class, 1);
    // The second the bridge asked for is under the least delay after a run that stored nothing.
    Bus::assertDispatched(EmbedWorkspaceJob::class, fn (EmbedWorkspaceJob $next): bool => $next->workspaceId === $this->workspace && $next->delay === EmbeddingProcessor::IDLE_MIN_SECONDS);
    expect($this->bridge->embedSubmissions())->toBe(1)
        ->and(($this->vectors)())->toBe([])
        ->and(($this->workspaceRow)()->embed_paused_until)->not->toBeNull()
        ->and(app(WorkspaceContext::class)->run($this->workspace, fn (): ?string => AnalysisRun::query()->sole()->reason))->toBe('bridge_busy');
});

it('refuses at boot a window, a batch or time limits that cannot work', function () {
    expect(EmbeddingSettings::problems(512, 32, 20000, 40, 55, 2000, 90))->toBe([])
        ->and(EmbeddingSettings::problems(0, 32, 20000, 40, 55, 2000, 90)[0])->toContain('EMBED_WINDOW_CHARS')
        ->and(EmbeddingSettings::problems(8193, 32, 20000, 40, 55, 2000, 90)[0])->toContain('EMBED_WINDOW_CHARS')
        ->and(EmbeddingSettings::problems(512, 33, 20000, 40, 55, 2000, 90)[0])->toContain('EMBED_BATCH_TEXTS')
        ->and(EmbeddingSettings::problems(512, 0, 20000, 40, 55, 2000, 90)[0])->toContain('EMBED_BATCH_TEXTS')
        ->and(EmbeddingSettings::problems(512, 32, 99, 40, 55, 2000, 90)[0])->toContain('EMBED_TASK_TIMEOUT_MS')
        ->and(EmbeddingSettings::problems(512, 32, 20000, 4, 55, 2000, 90)[0])->toContain('EMBED_JOB_SECONDS')
        ->and(EmbeddingSettings::problems(512, 32, 20000, 40, 44, 2000, 90)[0])->toContain('EMBED_JOB_TIMEOUT')
        ->and(EmbeddingSettings::problems(512, 32, 20000, 40, 55, 2000, 55)[0])->toContain('QUEUE_RETRY_AFTER')
        // A run's waits (the timeout less four seconds) must hold the setup, the request, the task and the poll: 24.6 seconds here.
        ->and(EmbeddingSettings::problems(512, 32, 20000, 5, 29, 2000, 90))->toBe([])
        ->and(EmbeddingSettings::problems(512, 32, 20000, 5, 28, 2000, 90))->toHaveCount(1)
        ->and(EmbeddingSettings::problems(512, 32, 20000, 5, 28, 2000, 90)[0])->toContain('EMBED_JOB_TIMEOUT', 'EMBED_TASK_TIMEOUT_MS')
        // Exactly 5,000 ms of waits: enough with a 400 ms request, and with the review's 900 ms none is left for the setup.
        ->and(EmbeddingSettings::problems(512, 32, 2000, 4, 9, 400, 90))->toBe([])
        ->and(EmbeddingSettings::problems(512, 32, 2000, 4, 9, 401, 90))->toHaveCount(1)
        ->and(EmbeddingSettings::problems(512, 32, 2000, 4, 9, 900, 90))->toHaveCount(1)
        ->and(EmbeddingSettings::problems(512, 32, 2000, 4, 9, 900, 90)[0])->toContain('EMBED_JOB_TIMEOUT', '6600 ms');

    config(['embedding.batch_texts' => 33]);
    $refuse = (new ReflectionMethod(AppServiceProvider::class, 'refuseMaskingSettingsThatCannotWork'))->getClosure(new AppServiceProvider(app()));

    expect($refuse)->toThrow(RuntimeException::class, 'EMBED_BATCH_TEXTS must be between 1 and 32');

    // The review's settings: a job that takes eight seconds would outlast every run.
    config(['embedding.batch_texts' => 32, 'embedding.job_seconds' => 5, 'embedding.job_timeout' => 10, 'embedding.task_timeout_ms' => 20000]);

    expect($refuse)->toThrow(RuntimeException::class, 'or a run cannot wait out one embedding task');
});

it('refuses text in a run\'s counts or code, by constraint', function (array $values) {
    app(WorkspaceContext::class)->run($this->workspace, function () use ($values): void {
        expect(fn () => DB::transaction(fn () => AnalysisRun::query()->create(['kind' => 'embed', 'status' => 'done'] + $values)))->toThrow(QueryException::class, 'analysis_runs_');
    });
})->with([
    'a count under a name' => [['counts' => ['Ada Lovelace' => 1]]],
    'a count that is text' => [['counts' => ['texts_sent' => 'Ada Lovelace']]],
    'a code with spaces' => [['reason' => 'Ada Lovelace']],
]);

it('keeps every batch within the bytes the client takes, in order, and stores every vector', function () {
    config(['embedding.window_chars' => Client::MAX_TEXT_CHARACTERS]);
    // 25 windows of 8,192 characters: 204,800 bytes, past the 200,000 the client takes in one job.
    foreach (range(1, 25) as $n) {
        ($this->comment)(str_pad("Window {$n} ", Client::MAX_TEXT_CHARACTERS, 'a'));
    }

    expect(($this->embed)()[0])->toBe(EmbeddingProcessor::DONE)
        ->and($this->bridge->embedBatches())->toBe([24, 1])
        ->and(($this->vectors)())->toHaveCount(25);

    // Escaped text: within the texts' bytes, past the encoded request's once each quote is escaped.
    $escaped = array_map(fn (int $n): string => "Quote {$n} ".str_repeat('"', 4096), range(1, 32));

    foreach ($escaped as $text) {
        ($this->comment)($text);
    }

    expect(array_sum(array_map(strlen(...), $escaped)))->toBeLessThan(Client::MAX_TOTAL_BYTES)
        ->and(($this->embed)()[0])->toBe(EmbeddingProcessor::DONE);

    $batches = array_slice($this->bridge->embedBatches(), 2);

    expect(count($batches))->toBeGreaterThan(1)
        ->and(array_sum($batches))->toBe(32)
        ->and(($this->vectors)())->toHaveCount(57)
        ->and(array_merge(...array_slice(embedTextsSent($this->transport), 2)))->toBe($escaped)
        ->and(max(array_map(strlen(...), $this->transport->bodies)))->toBeLessThanOrEqual(Batch::REQUEST_BYTES);

    // A text that alone passes a limit is cut to its start, never sent whole.
    $item = ['kind' => 'comment', 'id' => 1, 'ordinal' => 0, 'windows' => 1, 'chars' => 8192, 'text' => 'Short one. '.str_repeat('b', 100)];
    $cut = Batch::fill([$item, $item], 20000, textBytes: 60);

    expect($cut)->not->toBeEmpty()
        ->and(array_sum(array_map(fn (array $one): int => strlen($one['text']), $cut)))->toBeLessThanOrEqual(60)
        ->and(array_map(fn (array $one): bool => $one['text'] !== '' && str_starts_with($item['text'], $one['text']), $cut))->each->toBeTrue();
});

it('cuts again whole, with the current size, a comment whose windows were stored in part under another size', function () {
    config(['embedding.window_chars' => 6, 'embedding.batch_texts' => 1]);
    $comment = ($this->comment)('abcdefghijkl');
    $unpause = fn () => app(WorkspaceContext::class)->run($this->workspace, fn () => Workspace::withoutTimestamps(fn () => Workspace::query()->whereKey($this->workspace)->update(['embed_paused_until' => null])));
    $windowsOf = fn (?int $model = null): array => collect(($this->vectors)())->where('comment_id', $comment->id)->when($model !== null, fn ($rows) => $rows->where('model_id', $model))
        ->sortBy('window_ordinal')->map(fn (array $row): array => [$row['window_ordinal'], $row['window_chars'], $row['embedding']])->values()->all();
    // Window 1 ('ghijkl') is stored; window 0 is refused, so the set stays part-way.
    $this->bridge->embedScript(['ok', 'refuse']);
    ($this->embed)();

    expect($windowsOf())->toBe([[1, 6, ($this->vectorText)('ghijkl')]]);

    $unpause();
    config(['embedding.window_chars' => 4]);

    // Every part of the text has a window of the new size; ordinal 1 is 'efgh' now, not the old 'ghijkl'.
    expect(($this->embed)()[0])->toBe(EmbeddingProcessor::DONE)
        // The stored window of the old size is no window of the new one, so the run sends ordinal 1 first.
        ->and(array_slice(embedTextsSent($this->transport), 2, 1))->toBe([['efgh']])
        ->and($windowsOf())->toBe([[0, 4, ($this->vectorText)('abcd')], [1, 4, ($this->vectorText)('efgh')], [2, 4, ($this->vectorText)('ijkl')]]);

    // A rebuild left part-way under one size is not promoted with the other.
    $this->bridge->reportEmbedModel('stub-embed-model-b');
    config(['embedding.window_chars' => 6]);
    $this->bridge->embedScript(['ok', 'refuse']);

    expect(($this->rebuild)())->toBe(1);

    $modelB = RegisteredModel::query()->where('name', 'stub-embed-model-b')->sole()->id;

    expect($windowsOf($modelB))->toBe([[1, 6, ($this->vectorText)('ghijkl')]]);

    config(['embedding.window_chars' => 4]);

    expect(($this->rebuild)())->toBe(0)
        ->and(($this->workspaceRow)()->embedding_model_id)->toBe($modelB)
        ->and($windowsOf())->toBe([[0, 4, ($this->vectorText)('abcd')], [1, 4, ($this->vectorText)('efgh')], [2, 4, ($this->vectorText)('ijkl')]]);
});

it('stores nothing of an answer that came while the manifest changed, and pauses for a re-embed', function (bool $rebuild) {
    ($this->comment)('The parcel came late.');
    // The model fetch writes new files while the batch is out.
    $this->transport->afterFirstSubmission(fn () => config(['embedding.model_manifest_dir' => embeddingManifest('2')]));

    if ($rebuild) {
        expect(($this->rebuild)())->toBe(1)
            ->and(Artisan::output())->toContain('The rebuild paused (reembed_needed)');
    } else {
        expect(($this->embed)())->toBe([EmbeddingProcessor::STOPPED, 30, EmbeddingProcessor::REEMBED_NEEDED, 0]);
    }

    expect($this->bridge->embedSubmissions())->toBe(1)
        ->and(($this->vectors)())->toBe([])
        ->and(RegisteredModel::query()->where('task', 'embed')->count())->toBe(0)
        ->and(($this->workspaceRow)()->embedding_model_id)->toBeNull();
})->with(['a run' => false, 'a rebuild' => true]);

it('leaves the old model current when the manifest changes after a rebuild\'s last batch is stored and before the switch', function () {
    ($this->comment)('The parcel came late.');
    ($this->embed)();
    $modelA = ($this->workspaceRow)()->embedding_model_id;
    $this->bridge->reportEmbedModel('stub-embed-model-b');
    config(['embedding.model_manifest_dir' => embeddingManifest('2')]);
    $third = embeddingManifest('3');
    // The model fetch writes new files once the batch's vectors are committed.
    $stored = false;
    DB::listen(function (QueryExecuted $query) use (&$stored): void {
        $stored = $stored || str_contains($query->sql, 'insert into "embeddings"');
    });
    Event::listen(TransactionCommitted::class, function () use (&$stored, $third): void {
        if ($stored && config('embedding.model_manifest_dir') !== $third) {
            config(['embedding.model_manifest_dir' => $third]);
        }
    });

    expect(($this->rebuild)())->toBe(1)
        ->and(Artisan::output())->toContain('The rebuild paused (reembed_needed)');

    $modelB = RegisteredModel::query()->where('name', 'stub-embed-model-b')->sole()->id;

    // The batch was stored under model B, and the switch refused it.
    expect(config('embedding.model_manifest_dir'))->toBe($third)
        ->and(($this->workspaceRow)()->embedding_model_id)->toBe($modelA)
        ->and(collect(($this->vectors)())->countBy('model_id')->all())->toBe([$modelA => 1, $modelB => 1]);
});

it('rebuilds a workspace with nothing to embed onto the model the bridge serves now, asking it with a synthetic text', function () {
    ($this->comment)('The parcel came late.');
    ($this->embed)();
    $modelA = ($this->workspaceRow)()->embedding_model_id;
    // The workspace's last comment goes, and its vector with it.
    app(WorkspaceContext::class)->run($this->workspace, fn () => Comment::query()->delete());
    $this->bridge->reportEmbedModel('stub-embed-model-b');
    config(['embedding.model_manifest_dir' => embeddingManifest('2')]);

    expect(($this->rebuild)())->toBe(0)
        ->and(Artisan::output())->toContain('Rebuilt. Vectors of the current model: 0');

    $modelB = RegisteredModel::query()->where('name', 'stub-embed-model-b')->sole();

    expect(($this->workspaceRow)()->embedding_model_id)->toBe($modelB->id)->not->toBe($modelA)
        ->and($modelB->revision)->toBe('Example/stub-embedder@'.str_repeat('2', 40))
        ->and(($this->workspaceRow)()->embed_paused_until)->toBeNull()
        ->and(array_slice(embedTextsSent($this->transport), 1))->toBe([[EmbeddingProcessor::PROBE_TEXT]]);

    // The next comment is embedded under the new model, with no pause.
    ($this->comment)('Stored after the rebuild.');

    expect(($this->embed)()[0])->toBe(EmbeddingProcessor::DONE)
        ->and(collect(($this->vectors)())->pluck('model_id')->all())->toBe([$modelB->id]);
});

it('promotes a staged model only while the bridge still serves it', function () {
    foreach (range(1, 3) as $n) {
        ($this->comment)("Comment number {$n}.");
    }

    ($this->embed)();
    $this->bridge->reportEmbedModel('stub-embed-model-b');
    config(['embedding.batch_texts' => 2]);
    $this->bridge->embedScript(['ok', 'error']);

    expect(($this->rebuild)())->toBe(1);

    // The comment left out goes, so model B holds a vector of every text: fully staged.
    $modelB = RegisteredModel::query()->where('name', 'stub-embed-model-b')->sole()->id;
    $staged = collect(($this->vectors)())->where('model_id', $modelB)->pluck('comment_id')->all();
    app(WorkspaceContext::class)->run($this->workspace, fn () => Comment::query()->whereNotIn('id', $staged)->delete());
    // The bridge now serves another model with the same files.
    $this->bridge->reportEmbedModel('stub-embed-model-c');

    expect(($this->rebuild)())->toBe(0);

    $modelC = RegisteredModel::query()->where('name', 'stub-embed-model-c')->sole()->id;

    expect(($this->workspaceRow)()->embedding_model_id)->toBe($modelC)
        ->and(collect(($this->vectors)())->countBy('model_id')->all())->toBe([$modelC => 2])
        // The probe asked which model answers, and the two texts went again under that one.
        ->and(array_slice(embedTextsSent($this->transport), -2))->toBe([[EmbeddingProcessor::PROBE_TEXT], ['Comment number 1.', 'Comment number 2.']]);
});

it('gives a grapheme longer than the window a window of its own, and cuts the rest with the limit and overlap', function () {
    // A family of four: seven code points, one grapheme.
    $family = "\u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}\u{200D}\u{1F466}";
    $text = "A. B. C. {$family} D. E. F.";

    expect(mb_strlen($family))->toBe(7)
        // Before, one such grapheme sent the whole comment through as one piece of 8,192.
        // Two sentences of three fit in six, and the next window repeats the last of them.
        ->and((new Windows(6))->of($text))->toBe(['A. B. ', 'B. C. ', $family, ' D. ', 'E. F.']);

    config(['embedding.window_chars' => 6]);
    $comment = ($this->comment)($text);
    ($this->embed)();

    expect(collect(($this->vectors)())->where('comment_id', $comment->id)->sortBy('window_ordinal')->pluck('embedding')->values()->all())
        ->toBe(array_map($this->vectorText, (new Windows(6))->of($text)));
});

it('keeps one embedding job waiting per workspace through every sweep while no worker runs, and queues a lost one again once the mark runs out', function () {
    // The lifetime of the mark and of the unique lock comes from these, whatever the environment sets.
    config(['queue.default' => 'database', 'cache.default' => 'database', 'embedding.job_timeout' => 55, 'masking.pause_seconds' => 60]);
    Cache::forgetDriver('database');
    $this->freezeSecond();
    $jobs = fn (): int => DB::table('jobs')->count();
    $mark = fn (): ?string => ($this->workspaceRow)()->embed_queued_until;
    $sweep = function (int $times): void {
        foreach (range(1, $times) as $ignored) {
            Artisan::call('embeddings:resume');
        }
    };

    ($this->comment)('The parcel came late.');
    $holds = (new EmbedWorkspaceJob($this->workspace))->uniqueFor();

    expect($jobs())->toBe(1)
        ->and($mark())->toBe(now()->utc()->addSeconds($holds)->format('Y-m-d H:i:s'));

    $sweep(3);
    expect($jobs())->toBe(1);

    // The queue and the cache are flushed: the job and its unique lock are lost, and the mark keeps the workspace until it runs out.
    DB::table('jobs')->delete();
    (new UniqueLock(app(CacheRepository::class)))->release(new EmbedWorkspaceJob($this->workspace));
    $this->travel($holds - 1)->seconds();
    $sweep(1);
    expect($jobs())->toBe(0);

    $this->travel(2)->seconds();
    $sweep(1);
    expect($jobs())->toBe(1)
        ->and($mark())->toBe(now()->utc()->addSeconds($holds)->format('Y-m-d H:i:s'));

    // Past the mark and the unique lock, with the workers still stopped: only the queue says the one job still waits.
    $this->travel($holds + 1)->seconds();
    $lock = Cache::lock(UniqueLock::getKey(new EmbedWorkspaceJob($this->workspace)));
    expect($mark())->toBeLessThan(now()->utc()->format('Y-m-d H:i:s'))
        ->and($lock->get())->toBeTrue();
    $lock->release();
    $sweep(3);
    expect($jobs())->toBe(1);

    // A started job clears the mark before it sends anything.
    $during = [];
    $this->transport->afterEachSubmission(function () use (&$during, $mark): void {
        $during[] = $mark();
    });
    Artisan::call('queue:work', ['--once' => true, '--sleep' => 0]);

    expect($during)->toBe([null])
        ->and($jobs())->toBe(0)
        ->and(($this->vectors)())->toHaveCount(1);
});

it('clears the mark when a dispatch fails, so the next sweep queues the workspace', function () {
    ($this->comment)('The parcel came late.');
    config(['queue.default' => 'database', 'cache.default' => 'database']);
    Cache::forgetDriver('database');
    Event::listen(JobQueueing::class, function (): void {
        throw new RuntimeException('The queue is down.');
    });

    expect(fn () => app(WorkspaceContext::class)->run($this->workspace, fn (): bool => EmbeddingQueue::dispatch($this->workspace)))
        ->toThrow(RuntimeException::class, 'The queue is down.')
        ->and(($this->workspaceRow)()->embed_queued_until)->toBeNull()
        ->and(DB::table('jobs')->count())->toBe(0);

    Event::forget(JobQueueing::class);
    Artisan::call('embeddings:resume');

    expect(DB::table('jobs')->count())->toBe(1);
});

it('runs the switch of a rebuild as one short transaction that looks for no texts and deletes no vectors', function () {
    ($this->comment)('The parcel came late.');
    ($this->comment)('Support was kind.');
    ($this->embed)();
    $this->bridge->reportEmbedModel('stub-embed-model-b');
    // The statements of each open transaction, from its start to its commit; a nested one also counts in those around it.
    $open = [];
    $switch = null;
    Event::listen(TransactionBeginning::class, function () use (&$open): void {
        $open[] = [];
    });
    DB::listen(function (QueryExecuted $query) use (&$open): void {
        foreach (array_keys($open) as $level) {
            $open[$level][] = $query->sql;
        }
    });
    Event::listen(TransactionRolledBack::class, function () use (&$open): void {
        array_pop($open);
    });
    // The innermost transaction that committed the model update is the switch.
    Event::listen(TransactionCommitted::class, function () use (&$open, &$switch): void {
        $statements = array_pop($open) ?? [];

        if ($switch === null && collect($statements)->contains(fn (string $sql): bool => str_contains($sql, '"embedding_model_id" = ') && str_contains($sql, '"embed_cleanup_pending" = '))) {
            $switch = $statements;
        }
    });

    expect(($this->rebuild)())->toBe(0)
        ->and($switch)->not->toBeNull()
        ->and(collect($switch)->filter(fn (string $sql): bool => preg_match('/"(comments|segments)"|delete from "embeddings"/', $sql) === 1)->values()->all())->toBe([]);
});

it('leaves a comment stored after the rebuild looked for texts to the stage, which embeds it under the new model', function () {
    Bus::fake([EmbedWorkspaceJob::class]);
    ($this->comment)('The parcel came late.');
    ($this->embed)();
    $this->bridge->reportEmbedModel('stub-embed-model-b');
    // As the stage leaves it once it meets the new model.
    app(WorkspaceContext::class)->run($this->workspace, fn () => Workspace::withoutTimestamps(fn () => Workspace::query()->whereKey($this->workspace)->update(['embed_paused_until' => now()->utc()->addHour()])));
    $locks = 0;
    $late = null;
    // Stored once the switch holds the workspace's lock, after the run found nothing left.
    DB::listen(function (QueryExecuted $query) use (&$locks, &$late): void {
        if ($late === null && str_contains($query->sql, 'from "workspaces"') && str_contains($query->sql, 'for update') && ++$locks === 2) {
            $late = false;
            $late = ($this->comment)('Stored during the switch.');
        }
    });

    expect(($this->rebuild)())->toBe(0);

    $modelB = RegisteredModel::query()->where('name', 'stub-embed-model-b')->sole()->id;

    expect($late)->toBeInstanceOf(Comment::class)
        ->and(($this->workspaceRow)()->embedding_model_id)->toBe($modelB)
        ->and(collect(($this->vectors)())->pluck('comment_id')->all())->not->toContain($late->id);

    Artisan::call('embeddings:resume');
    Bus::assertDispatchedTimes(EmbedWorkspaceJob::class, 1);

    expect(($this->embed)()[0])->toBe(EmbeddingProcessor::DONE)
        ->and(collect(($this->vectors)())->firstWhere('comment_id', $late->id)['model_id'] ?? null)->toBe($modelB);
});

it('deletes the old model\'s vectors after the switch in batches, and a run stopped part-way leaves the new model current for the next run to finish', function () {
    Bus::fake([EmbedWorkspaceJob::class]);
    $comment = ($this->comment)('The parcel came late.');
    ($this->embed)();
    $modelA = ($this->workspaceRow)()->embedding_model_id;
    // Two batches and a half of old vectors: the comment's own and more windows of it.
    app(WorkspaceContext::class)->run($this->workspace, fn () => DB::insert(
        'insert into embeddings (workspace_id, comment_id, window_ordinal, window_chars, model_id, embedding) select ?, ?, g, 512, ?, array_fill(0.5, array[384])::vector from generate_series(1, ?) g',
        [$this->workspace, $comment->id, $modelA, 2 * EmbeddingProcessor::CLEANUP_BATCH + intdiv(EmbeddingProcessor::CLEANUP_BATCH, 2) - 1],
    ));
    $old = fn (): int => everywhere('embeddings')->where('model_id', $modelA)->count();
    expect($old())->toBe(2 * EmbeddingProcessor::CLEANUP_BATCH + intdiv(EmbeddingProcessor::CLEANUP_BATCH, 2));

    $this->bridge->reportEmbedModel('stub-embed-model-b');
    $deletes = 0;
    $touches = [];
    // The worker stops the rebuild right after its second batch of old vectors.
    DB::listen(function (QueryExecuted $query) use (&$deletes, &$touches): void {
        if (! str_contains($query->sql, '"embeddings"')) {
            return;
        }

        $touches[] = str_starts_with($query->sql, 'delete from "embeddings"') ? 'delete' : 'read';

        if (end($touches) === 'delete' && ++$deletes === 2) {
            throw new RuntimeException('The worker stopped.');
        }
    });

    expect(fn () => ($this->rebuild)())->toThrow(RuntimeException::class, 'The worker stopped.');

    $modelB = RegisteredModel::query()->where('name', 'stub-embed-model-b')->sole()->id;
    $current = fn (): array => app(WorkspaceContext::class)->run($this->workspace, fn (): array => Embedding::query()->ofCurrentModel()->pluck('model_id')->all());

    // Two batches of the set size went; the new model is current, and nothing reads the old one.
    expect($old())->toBe(intdiv(EmbeddingProcessor::CLEANUP_BATCH, 2))
        ->and(($this->workspaceRow)()->embedding_model_id)->toBe($modelB)
        ->and(($this->workspaceRow)()->embed_cleanup_pending)->toBeTrue()
        ->and($current())->toBe([$modelB])
        ->and(app(WorkspaceContext::class)->run($this->workspace, fn (): array => app(PendingTexts::class)->next($modelB, 10)))->toBe([]);

    // No text waits, yet the scheduled resume queues a run for what is left.
    Artisan::call('embeddings:resume');
    Bus::assertDispatchedTimes(EmbedWorkspaceJob::class, 1);

    $touches = [];
    $outcome = ($this->embed)();
    $during = $touches;

    // The next run deletes the rest in one statement before it reads any vector.
    expect($outcome[0])->toBe(EmbeddingProcessor::DONE)
        ->and($during[0])->toBe('delete')
        ->and(array_count_values($during)['delete'])->toBe(1)
        ->and($old())->toBe(0)
        ->and(($this->workspaceRow)()->embed_cleanup_pending)->toBeFalse()
        ->and(collect(($this->vectors)())->pluck('model_id')->all())->toBe([$modelB]);
});

it('stores vectors when sentiment dispatch throws', function () {
    ($this->comment)('Good.');
    config(['sentiment.model_manifest_dir' => sentimentManifest(), 'queue.default' => 'database', 'cache.default' => 'database']);
    Cache::forgetDriver('database');
    Event::listen(JobQueueing::class, function (JobQueueing $event) {
        if ($event->job instanceof SentimentWorkspaceJob) {
            throw new LogicException('Private dispatch text');
        }
    });
    app(WorkspaceContext::class)->run($this->workspace, fn () => onTheQueue(new EmbedWorkspaceJob($this->workspace))->handle(app(EmbeddingProcessor::class)));
    expect(($this->vectors)())->toHaveCount(1)
        ->and(($this->workspaceRow)()->sentiment_queued_until)->toBeNull()
        ->and(implode("\n", $this->logged))->toContain(LogicException::class)->not->toContain('Private dispatch text');
});

it('queues sentiment without scanning when embedding pauses or stops', function (string $step) {
    ($this->comment)('Good.');
    config(['sentiment.model_manifest_dir' => sentimentManifest(), 'queue.default' => 'database', 'cache.default' => 'database', 'masking.retries' => 0]);
    Cache::forgetDriver('database');
    $this->bridge->embedScript([$step]);
    $scanned = false;
    DB::listen(function ($query) use (&$scanned) {
        if (str_contains($query->sql, 'from "comments"') && str_contains($query->sql, 'char_length')) {
            $scanned = true;
        }
    });
    app(WorkspaceContext::class)->run($this->workspace, fn () => onTheQueue(new EmbedWorkspaceJob($this->workspace))->handle(app(EmbeddingProcessor::class)));
    expect(($this->workspaceRow)()->embed_paused_until)->not->toBeNull()
        ->and($scanned)->toBeFalse()
        ->and(DB::table('jobs')->pluck('payload')->map(fn ($payload) => json_decode($payload, true)['displayName'])->all())->toContain(SentimentWorkspaceJob::class);
})->with(['busy', 'refuse']);

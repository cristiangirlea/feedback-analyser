<?php

use App\Embedding\EmbeddingLease;
use App\Embedding\EmbeddingProcessor;
use App\Embedding\EmbeddingSettings;
use App\Embedding\Windows;
use App\Enums\Role;
use App\Jobs\EmbedWorkspaceJob;
use App\Models\AnalysisRun;
use App\Models\Comment;
use App\Models\Embedding;
use App\Models\RegisteredModel;
use App\Models\Segment;
use App\Models\Workspace;
use App\Providers\AppServiceProvider;
use App\Support\WorkspaceContext;
use Illuminate\Contracts\Queue\Job as JobContract;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Queue\Jobs\Job;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PhpAiBridge\Client;
use Tests\Support\StubBridge;

/*
 * The embedding stage against the stub bridge in this process: what gets a vector, the checks on
 * an answer, the pauses, the guard against mixing two models and the rebuild, and isolation.
 */

beforeEach(function () {
    $this->editor = actor(Role::Editor);
    $this->workspace = $this->editor->workspace->id;
    $this->source = sourceIn($this->editor->workspace);
    $this->bridge = stubBridge($transport);
    $this->transport = $transport;
    config(['embedding.model_manifest_dir' => embeddingManifest()]);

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
    Artisan::call('queue:work', ['--stop-when-empty' => true, '--sleep' => 0]);

    $sent = embedTextsSent($this->transport);
    $everything = [json_encode($sent), implode("\n", $payloads), implode("\n", $this->logged)];

    foreach (['comments', 'segments', 'embeddings', 'analysis_runs', 'mask_spans', 'import_rows', 'imports'] as $table) {
        $everything[] = everywhere($table)->get()->toJson();
    }

    $everything[] = DB::table('models')->get()->toJson();
    $everything[] = DB::table('jobs')->get()->toJson();
    $everything[] = DB::table('failed_jobs')->get()->toJson();

    expect($sent)->toBe([['[PER] wrote from [EMAIL]. The parcel was late.']])
        ->and(($this->vectors)())->toHaveCount(1)
        ->and(collect($payloads)->filter(fn (string $payload): bool => json_decode($payload, true)['displayName'] === EmbedWorkspaceJob::class))->not->toBeEmpty()
        ->and(DB::table('jobs')->count())->toBe(0);

    foreach ($planted as $value) {
        expect(implode("\n", $everything))->not->toContain($value);
    }
});

it('refuses each wrong answer and stores nothing of it, and pauses once wrong answers come past the retries', function (string $step) {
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

    Artisan::call('queue:work', ['--stop-when-empty' => true, '--sleep' => 0]);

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
    config(['masking.retries' => 0]);
    ($this->comment)('The parcel came late.');
    $this->bridge->embedScript($script);
    $job = new EmbedWorkspaceJob($this->workspace);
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

it('refuses at boot a window, a batch or time limits that cannot work', function () {
    expect(EmbeddingSettings::problems(512, 32, 20000, 40, 55, 2000, 90))->toBe([])
        ->and(EmbeddingSettings::problems(0, 32, 20000, 40, 55, 2000, 90)[0])->toContain('EMBED_WINDOW_CHARS')
        ->and(EmbeddingSettings::problems(8193, 32, 20000, 40, 55, 2000, 90)[0])->toContain('EMBED_WINDOW_CHARS')
        ->and(EmbeddingSettings::problems(512, 33, 20000, 40, 55, 2000, 90)[0])->toContain('EMBED_BATCH_TEXTS')
        ->and(EmbeddingSettings::problems(512, 0, 20000, 40, 55, 2000, 90)[0])->toContain('EMBED_BATCH_TEXTS')
        ->and(EmbeddingSettings::problems(512, 32, 99, 40, 55, 2000, 90)[0])->toContain('EMBED_TASK_TIMEOUT_MS')
        ->and(EmbeddingSettings::problems(512, 32, 20000, 4, 55, 2000, 90)[0])->toContain('EMBED_JOB_SECONDS')
        ->and(EmbeddingSettings::problems(512, 32, 20000, 40, 44, 2000, 90)[0])->toContain('EMBED_JOB_TIMEOUT')
        ->and(EmbeddingSettings::problems(512, 32, 20000, 40, 55, 2000, 55)[0])->toContain('QUEUE_RETRY_AFTER');

    config(['embedding.batch_texts' => 33]);
    $refuse = (new ReflectionMethod(AppServiceProvider::class, 'refuseMaskingSettingsThatCannotWork'))->getClosure(new AppServiceProvider(app()));

    expect($refuse)->toThrow(RuntimeException::class, 'EMBED_BATCH_TEXTS must be between 1 and 32');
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

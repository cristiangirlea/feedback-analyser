<?php

use App\Enums\Role;
use App\Enums\RowStatus;
use App\Imports\ImportLifecycle;
use App\Jobs\MaskImportJob;
use App\Jobs\WorkspaceJob;
use App\Masking\Masker;
use App\Masking\MaskingProcessor;
use App\Masking\MaskOutcome;
use App\Models\Comment;
use App\Models\ImportRow;
use App\Models\MaskSpan;
use App\Support\WorkspaceContext;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PhpAiBridge\Client;
use Tests\Support\StubBridge;

/*
 * The masking stage against a stub bridge that speaks the protocol, in this process. The worker
 * test (tests/Concurrency/MaskingWorkerTest.php) runs the same stage in a real queue worker.
 */

beforeEach(function () {
    $this->editor = actor(Role::Editor);
    $this->workspace = $this->editor->workspace->id;
    $this->source = sourceIn($this->editor->workspace);
    $this->bridge = stubBridge($transport);
    $this->transport = $transport;
    $this->csv = fn (array $texts): string => "ticket,comment,when,stars,lang,channel\n".implode("\n", array_map(
        fn (int $i, string $text): string => "T-{$i},\"{$text}\",2026-03-0".(($i % 9) + 1).',4,en,email',
        array_keys($texts),
        $texts,
    ))."\n";
    $this->mapping = ['text' => 'comment', 'external_id' => 'ticket', 'date' => 'when', 'rating' => 'stars', 'language' => 'lang', 'labels' => ['channel']];
    $this->import = fn (array $texts): int => importFile($this->editor, $this->source, ($this->csv)($texts), $this->mapping);
    $this->mask = fn (int $import): string => maskImport($this->workspace, $import);
    $this->comments = fn (): array => everywhere('comments')->orderBy('id')->get()->all();
    $this->status = fn (int $import): string => importOf($this->editor, $import)->status->value;
});

it('stores each comment masked, with its fields and its spans, and then ends the import and deletes its upload', function () {
    $import = ($this->import)(['Ada Lovelace wrote from ada@example.test', 'Call +44 20 7946 0958 please', 'Nothing personal here']);

    expect(($this->status)($import))->toBe('parsed')
        ->and(Storage::disk('uploads')->allFiles())->toHaveCount(1)
        ->and(($this->mask)($import))->toBe(MaskingProcessor::DONE);

    $comments = ($this->comments)();
    $spans = everywhere('mask_spans')->orderBy('id')->get();
    $model = DB::table('models')->first();

    expect(array_column($comments, 'masked_text'))->toBe(['[PER] wrote from [EMAIL]', 'Call [PHONE] please', 'Nothing personal here'])
        ->and(array_column($comments, 'external_id'))->toBe(['T-0', 'T-1', 'T-2'])
        ->and($comments[0]->rating)->toBe(4)
        ->and($comments[0]->language)->toBe('en')
        ->and(json_decode($comments[0]->labels, true))->toBe(['channel' => 'email'])
        ->and($comments[0]->commented_at)->toStartWith('2026-03-01 00:00:00')
        ->and($comments[0]->source_id)->toBe($this->source->id)
        ->and(array_map(fn (object $s): array => [$s->start_offset, $s->end_offset, $s->label, $s->rule, $s->model_id === null ? null : 'model'], $spans->all()))->toBe([
            [0, 12, 'PER', null, 'model'],
            [24, 40, 'EMAIL', 'email', null],
            [5, 21, 'PHONE', 'phone', null],
        ])
        ->and($spans->pluck('score')->all())->toBe([0.97, 1.0, 0.8])
        ->and($model->task)->toBe('redact')
        ->and($model->name)->toBe('stub-names-not-a-model')
        ->and($model->revision)->toBe(config('masking.model_revision'))
        ->and(rowsOf($import))->toBe([2 => ['stored', null], 3 => ['stored', null], 4 => ['stored', null]])
        ->and(($this->status)($import))->toBe('finished')
        ->and(importOf($this->editor, $import)->stored_name)->toBeNull()
        ->and(Storage::disk('uploads')->allFiles())->toBe([]);
});

it('masks a comment longer than the bridge takes in pieces cut at sentences, with every span in its place in the whole', function () {
    config(['masking.max_text_chars' => 60]);
    $text = 'The parcel was late again and the box was wet. Grace Hopper took my call. '
        .'Then Alan Turing wrote to me from alan@example.test the next day. Ada Lovelace said thanks.';
    $import = ($this->import)([$text]);

    ($this->mask)($import);

    $spans = everywhere('mask_spans')->orderBy('start_offset')->get();
    $found = $spans->map(fn (object $s): string => mb_substr($text, $s->start_offset, $s->end_offset - $s->start_offset, 'UTF-8'))->all();

    expect($this->bridge->made())->toBeGreaterThan(1)
        ->and($found)->toBe(['Grace Hopper', 'Alan Turing', 'alan@example.test', 'Ada Lovelace'])
        ->and(($this->comments)()[0]->masked_text)->toBe(StubBridge::masked($text, StubBridge::spansOf($text)));
});

it('places spans by code point after emoji and combining marks, as PHP and the bridge count them', function () {
    $text = "Zoe\u{0308} \u{1F469}\u{200D}\u{1F469}\u{200D}\u{1F467} wrote: Grace Hopper, grace@example.test";
    $import = ($this->import)([$text]);

    ($this->mask)($import);

    $spans = everywhere('mask_spans')->orderBy('start_offset')->get();

    // "Zoë" is 4 code points, the family 5: "Grace" starts at 18, though at byte 32.
    expect($spans->pluck('start_offset')->all())->toBe([18, 32])
        ->and(strpos($text, 'Grace'))->toBe(32)
        ->and($spans->map(fn (object $s): string => mb_substr($text, $s->start_offset, $s->end_offset - $s->start_offset, 'UTF-8'))->all())
        ->toBe(['Grace Hopper', 'grace@example.test']);
});

it('retries a busy bridge and a lost answer without masking any text twice', function () {
    // The stub asks for a second, as the bridge does; a cap below that would pause instead.
    config(['masking.retry_max_ms' => 1000]);
    $this->bridge->script(['busy', 'draining', 'ok', 'lost_answer', 'ok']);
    $import = ($this->import)(['Ada Lovelace one', 'Ada Lovelace two']);

    ($this->mask)($import);

    // Two refusals made no job; the lost answer was found again by its key.
    expect($this->bridge->submissions())->toBe(5)
        ->and($this->bridge->made())->toBe(2)
        ->and(array_values($this->bridge->jobsPerText()))->toBe([1, 1])
        ->and(rowsOf($import))->toBe([2 => ['stored', null], 3 => ['stored', null]]);
});

it('asks the bridge for the job it already did when a run starts again, so a retried run masks nothing twice', function () {
    $masker = app(Masker::class);
    $text = 'Grace Hopper rang';

    $first = $masker->mask($text, 'fa-mask-1-abc', microtime(true) + 30);
    $again = $masker->mask($text, 'fa-mask-1-abc', microtime(true) + 30);

    expect($first->kind)->toBe(MaskOutcome::MASKED)
        ->and($again->maskedText)->toBe($first->maskedText)
        ->and($this->bridge->made())->toBe(1)
        ->and($this->bridge->submissions())->toBe(2);
});

it('tries a timed-out or crashed job again under a new key, and quarantines a row that never gets through', function () {
    config(['masking.retries' => 2]);
    $this->bridge->script(['timed_out', 'ok', 'crashed', 'ok', 'timed_out', 'timed_out', 'timed_out']);
    $import = ($this->import)(['Ada Lovelace one', 'Ada Lovelace two', 'Ada Lovelace three']);

    ($this->mask)($import);

    expect(rowsOf($import))->toBe([2 => ['stored', null], 3 => ['stored', null], 4 => ['quarantined', 'mask_timed_out']])
        ->and($this->bridge->made())->toBe(7)
        ->and(($this->status)($import))->toBe('finished')
        ->and(importOf($this->editor, $import)->rows_rejected)->toBe(1)
        ->and(importOf($this->editor, $import)->rows_new)->toBe(2);
});

it('quarantines a row at once for a failed job, a refused text or an answer that does not fit, and stores none of them', function () {
    $this->bridge->script(['failed', 'refuse', 'unmasked', 'bad_span']);
    $import = ($this->import)(['Ada Lovelace one', 'Ada Lovelace two', 'Ada Lovelace three', 'Ada Lovelace four']);

    ($this->mask)($import);

    expect(rowsOf($import))->toBe([
        2 => ['quarantined', 'mask_failed'],
        3 => ['quarantined', 'mask_refused'],
        4 => ['quarantined', 'mask_invalid_answer'],
        5 => ['quarantined', 'mask_invalid_answer'],
    ])
        ->and(($this->comments)())->toBe([])
        ->and(everywhere('mask_spans')->count())->toBe(0)
        // Every row has ended, quarantined: the import is finished and the upload goes.
        ->and(($this->status)($import))->toBe('finished')
        ->and(Storage::disk('uploads')->allFiles())->toBe([]);
});

it('pauses the import when the bridge cannot be reached, keeps its rows pending and its upload, and resumes', function () {
    config(['masking.retries' => 2]);
    $this->bridge->script(['unreachable', 'unreachable', 'unreachable']);
    $import = ($this->import)(['Ada Lovelace one', 'Ada Lovelace two']);

    [$outcome, $delay] = app(WorkspaceContext::class)->run($this->workspace, fn (): array => app(MaskingProcessor::class)->run($import, microtime(true) + 30, microtime(true) + 50));

    expect($outcome)->toBe(MaskingProcessor::PAUSED)
        ->and($delay)->toBe(30)
        ->and(rowsOf($import))->toBe([2 => ['pending', null], 3 => ['pending', null]])
        ->and(($this->status)($import))->toBe('parsed')
        ->and(Storage::disk('uploads')->allFiles())->toHaveCount(1);

    // The bridge is back: the next run masks everything and ends the import.
    expect(($this->mask)($import))->toBe(MaskingProcessor::DONE)
        ->and(rowsOf($import))->toBe([2 => ['stored', null], 3 => ['stored', null]])
        ->and(Storage::disk('uploads')->allFiles())->toBe([]);
});

it('pauses on a bridge that is full for longer than the retries, and on a bridge that fails as a whole', function (array $script, string $reason) {
    config(['masking.retries' => 1]);
    $this->bridge->script($script);

    $outcome = app(Masker::class)->mask('Ada Lovelace', 'fa-mask-9-abc', microtime(true) + 30);

    expect($outcome->kind)->toBe(MaskOutcome::PAUSED)->and($outcome->pauseReason)->toBe($reason);
})->with([
    'busy' => [['busy', 'busy'], MaskOutcome::BRIDGE_BUSY],
    'a server error' => [['error'], MaskOutcome::BRIDGE_UNAVAILABLE],
]);

it('pauses without a bridge setting rather than quarantining every row', function () {
    app()->forgetInstance(Client::class);
    config(['ai_bridge.url' => null, 'ai_bridge.token' => null]);

    expect(app(Masker::class)->mask('Ada Lovelace', 'fa-mask-9-abc', microtime(true) + 30)->pauseReason)->toBe(MaskOutcome::BRIDGE_NOT_CONFIGURED);
});

it('queues the next run with a delay when the bridge is out of reach', function () {
    $this->bridge->script(array_fill(0, 10, 'unreachable'));
    $import = ($this->import)(['Ada Lovelace one']);
    Bus::fake([MaskImportJob::class]);

    app(WorkspaceContext::class)->run($this->workspace, fn () => (new MaskImportJob($this->workspace, $import))->handle(app(MaskingProcessor::class)));

    Bus::assertDispatched(MaskImportJob::class, fn (MaskImportJob $job): bool => $job->importId === $import && $job->delay === 30);
});

it('fails an import that has waited for the bridge for longer than an upload is kept', function () {
    $this->bridge->script(array_fill(0, 10, 'unreachable'));
    $import = ($this->import)(['Ada Lovelace one']);
    $this->travel(config('imports.failed_upload_hours') + 1)->hours();

    expect(($this->mask)($import))->toBe(MaskingProcessor::DONE)
        ->and(($this->status)($import))->toBe('failed')
        ->and(importOf($this->editor, $import)->report)->toBe(['reason' => ImportLifecycle::STALLED]);
});

it('fails the import when its upload is gone, and masks nothing', function () {
    $import = ($this->import)(['Ada Lovelace one']);
    Storage::disk('uploads')->delete(Storage::disk('uploads')->allFiles());

    expect(($this->mask)($import))->toBe(MaskingProcessor::DONE)
        ->and(($this->status)($import))->toBe('failed')
        ->and(importOf($this->editor, $import)->report)->toBe(['reason' => 'upload_missing'])
        ->and($this->bridge->submissions())->toBe(0);
});

it('keeps the upload while a row is pending and deletes it once the last one is stored or quarantined', function () {
    config(['masking.batch_rows' => 1]);
    $this->bridge->script(['ok', 'failed']);
    $import = ($this->import)(['Ada Lovelace one', 'Ada Lovelace two']);
    $run = fn (): array => app(WorkspaceContext::class)->run($this->workspace, fn (): array => app(MaskingProcessor::class)->run($import, microtime(true) + 30, microtime(true) + 50));

    expect($run()[0])->toBe(MaskingProcessor::MORE)
        ->and(rowsOf($import))->toBe([2 => ['stored', null], 3 => ['pending', null]])
        ->and(($this->status)($import))->toBe('parsed')
        ->and(Storage::disk('uploads')->allFiles())->toHaveCount(1)
        ->and($run()[0])->toBe(MaskingProcessor::DONE)
        ->and(rowsOf($import))->toBe([2 => ['stored', null], 3 => ['quarantined', 'mask_failed']])
        ->and(($this->status)($import))->toBe('finished')
        ->and(Storage::disk('uploads')->allFiles())->toBe([]);
});

it('queues the masking of an import once it is parsed', function () {
    $import = ($this->import)(['Ada Lovelace one']);

    Bus::assertDispatched(MaskImportJob::class, fn (MaskImportJob $job): bool => $job->importId === $import && $job->workspaceId === $this->workspace);
});

it('runs from the upload to stored comments through the queue table and a worker, with payloads of ids only', function () {
    withMasking();
    config(['queue.default' => 'database', 'cache.default' => 'database']);
    Cache::forgetDriver('database');
    // Every payload the queue table is given, as it is written.
    $payloads = [];
    DB::listen(function (QueryExecuted $query) use (&$payloads): void {
        if (str_starts_with($query->sql, 'insert into "jobs"')) {
            $payloads[] = (string) collect($query->bindings)->first(fn (mixed $value): bool => is_string($value) && str_starts_with($value, '{'));
        }
    });

    $import = ($this->import)(['Ada Lovelace one', 'Grace Hopper two']);
    Artisan::call('queue:work', ['--stop-when-empty' => true, '--sleep' => 0]);

    $masking = array_values(array_filter($payloads, fn (string $payload): bool => json_decode($payload, true)['displayName'] === MaskImportJob::class));
    $job = unserialize(json_decode($masking[0], true)['data']['command']);
    // What the job itself declares, apart from the queue's own fields (its traits'): ids and limits, all whole numbers.
    $queueFields = collect(class_uses_recursive($job))
        ->flatMap(fn (string $trait): array => array_map(fn (ReflectionProperty $property): string => $property->getName(), (new ReflectionClass($trait))->getProperties()))
        ->all();
    $own = collect((new ReflectionClass($job))->getProperties())
        ->filter(fn (ReflectionProperty $property): bool => in_array($property->getDeclaringClass()->getName(), [MaskImportJob::class, WorkspaceJob::class], true))
        ->reject(fn (ReflectionProperty $property): bool => in_array($property->getName(), $queueFields, true))
        ->mapWithKeys(fn (ReflectionProperty $property): array => [$property->getName() => $property->getValue($job)]);

    expect(($this->status)($import))->toBe('finished')
        ->and(array_column(($this->comments)(), 'masked_text'))->toBe(['[PER] one', '[PER] two'])
        ->and($masking)->not->toBe([])
        ->and(json_decode($masking[0], true)['workspaceId'])->toBe($this->workspace)
        ->and($own->keys()->sort()->values()->all())->toBe(['importId', 'timeout', 'tries', 'workspaceId'])
        ->and($own->every(fn (mixed $value): bool => is_int($value)))->toBeTrue()
        ->and(implode("\n", $payloads))->not->toContain('Lovelace')
        ->and(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(0);
});

it('pauses on the synchronous queue without queuing itself again, which would run at once for ever', function () {
    withMasking();
    app()->forgetInstance(Client::class);
    config(['ai_bridge.url' => null, 'ai_bridge.token' => null]);

    // The sync queue runs the masking job inside the import's own run: it pauses and leaves the import waiting.
    $import = ($this->import)(['Ada Lovelace one']);

    expect(($this->status)($import))->toBe('parsed')
        ->and(rowsOf($import))->toBe([2 => ['pending', null]]);
});

it('pauses, and quarantines nothing, when the bridge address answers 404 or a page, or a setting is wrong', function (array $script, array $settings) {
    config($settings);
    $this->bridge->script($script);
    $import = ($this->import)(['Ada Lovelace one', 'Ada Lovelace two']);

    expect(($this->mask)($import))->toBe(MaskingProcessor::PAUSED)
        ->and(rowsOf($import))->toBe([2 => ['pending', null], 3 => ['pending', null]])
        ->and(($this->status)($import))->toBe('parsed')
        ->and(Storage::disk('uploads')->allFiles())->toHaveCount(1);
})->with([
    'a 404 to the submission' => [['not_found'], []],
    'a page instead of a job' => [['html'], []],
    'an entity the bridge does not know' => [[], ['masking.entities' => ['PERSON']]],
    'a threshold above one' => [[], ['masking.min_score' => 1.5]],
    'a deadline the client refuses' => [[], ['masking.task_timeout_ms' => 299000]],
]);

it('tries a job that is gone when it is read under the next key', function () {
    $this->bridge->script(['vanish', 'ok']);
    $import = ($this->import)(['Ada Lovelace one']);

    ($this->mask)($import);

    expect(rowsOf($import))->toBe([2 => ['stored', null]])
        ->and($this->bridge->made())->toBe(2);
});

it('leaves a row pending when the run ends before the bridge answers, and the next run reads the same job', function () {
    $this->bridge->script(['slow']);
    $import = ($this->import)(['Ada Lovelace one']);
    // Room for one submission (the request timeout and the margin) and a short wait, not for the bridge's deadline.
    $run = fn (): array => app(WorkspaceContext::class)->run($this->workspace, fn (): array => app(MaskingProcessor::class)->run($import, microtime(true) + 30, microtime(true) + 3.6));

    expect($run()[0])->toBe(MaskingProcessor::MORE)
        ->and(rowsOf($import))->toBe([2 => ['pending', null]]);

    $this->bridge->finishSlow();

    expect($run()[0])->toBe(MaskingProcessor::DONE)
        ->and(rowsOf($import))->toBe([2 => ['stored', null]])
        ->and($this->bridge->made())->toBe(1);
});

it('submits nothing it could not finish before the run must end', function () {
    // Less than the request timeout (2000 ms) and the margin is left.
    $outcome = app(Masker::class)->mask('Ada Lovelace', 'fa-mask-1-abc', microtime(true) + 2.5);

    expect($outcome->kind)->toBe(MaskOutcome::LATER)
        ->and($this->bridge->submissions())->toBe(0);
});

it('stores a row once when a second run masks the same import meanwhile, and the bridge makes one job per key', function () {
    $import = ($this->import)(['Ada Lovelace one', 'Ada Lovelace two']);
    // While the first run waits for its first answer, a second run masks the whole import.
    $this->transport->afterFirstSubmission(fn () => maskImport($this->workspace, $import));

    ($this->mask)($import);

    expect(everywhere('comments')->count())->toBe(2)
        ->and(rowsOf($import))->toBe([2 => ['stored', null], 3 => ['stored', null]])
        ->and($this->bridge->made())->toBe(2)
        ->and(($this->status)($import))->toBe('finished');
});

it('marks a row duplicate when a comment of its key was stored meanwhile', function () {
    $import = ($this->import)(['Ada Lovelace one', 'Ada Lovelace two']);
    $key = everywhere('import_rows')->where('import_id', $import)->where('line_number', 2)->value('dedup_key');
    app(WorkspaceContext::class)->run($this->workspace, fn () => Comment::query()->create(['source_id' => $this->source->id, 'masked_text' => '[PER] one', 'dedup_key' => $key, 'labels' => '{}']));

    ($this->mask)($import);

    expect(rowsOf($import))->toBe([2 => ['duplicate', null], 3 => ['stored', null]])
        ->and(importOf($this->editor, $import)->rows_duplicate)->toBe(1)
        ->and(everywhere('comments')->count())->toBe(2);
});

it('quarantines a pending row the upload no longer reads as a good row', function () {
    $import = ($this->import)(['Ada Lovelace one']);
    // A line past the end of the file, as a row whose line the reader no longer returns.
    app(WorkspaceContext::class)->run($this->workspace, fn () => ImportRow::query()->create(['import_id' => $import, 'line_number' => 99, 'dedup_key' => str_repeat('b', 64), 'status' => RowStatus::Pending]));

    ($this->mask)($import);

    expect(rowsOf($import))->toBe([2 => ['stored', null], 99 => ['quarantined', 'malformed_row']]);
});

it('keeps a piece of Unicode white space as it is instead of sending it, which the bridge would refuse', function () {
    config(['masking.max_text_chars' => 60]);
    // The no-break spaces after the sentence become a piece of their own, which PHP's trim() would not call empty.
    $text = str_repeat('a', 57).'.'.str_repeat("\u{00A0}", 10);

    $outcome = app(Masker::class)->mask($text, 'fa-mask-1-abc', microtime(true) + 30);

    expect($outcome->kind)->toBe(MaskOutcome::MASKED)
        ->and($outcome->maskedText)->toBe($text)
        ->and($this->bridge->submissions())->toBe(1);
});

it('refuses text in a span\'s label or rule, by constraint', function (array $values) {
    $comment = app(WorkspaceContext::class)->run($this->workspace, fn (): Comment => Comment::query()->create(['source_id' => $this->source->id, 'masked_text' => 'x', 'dedup_key' => str_repeat('c', 64), 'labels' => '{}']));

    expect(fn () => app(WorkspaceContext::class)->run($this->workspace, fn () => DB::transaction(fn () => MaskSpan::query()->create(['comment_id' => $comment->id, 'start_offset' => 0, 'end_offset' => 1, 'score' => 1.0] + $values))))
        ->toThrow(QueryException::class);
})->with([
    'a label' => [['label' => 'Ada Lovelace', 'rule' => 'email']],
    'a rule' => [['label' => 'EMAIL', 'rule' => 'ada lovelace wrote']],
]);

it('reads and writes only its own workspace: a job of one workspace masks its rows and no other', function () {
    $other = actor(Role::Editor);
    $otherSource = sourceIn($other->workspace);
    $mine = ($this->import)(['Ada Lovelace mine']);
    $theirs = importFile($other, $otherSource, ($this->csv)(['Grace Hopper theirs']), $this->mapping);

    // A run in this workspace for the other workspace's import finds nothing to read or write.
    expect(maskImport($this->workspace, $theirs))->toBe(MaskingProcessor::DONE)
        ->and(rowsOf($theirs))->toBe([2 => ['pending', null]])
        ->and($this->bridge->submissions())->toBe(0);

    maskImport($this->workspace, $mine);

    expect(everywhere('comments')->pluck('workspace_id')->all())->toBe([$this->workspace])
        ->and(everywhere('mask_spans')->pluck('workspace_id')->unique()->all())->toBe([$this->workspace])
        ->and(rowsOf($theirs))->toBe([2 => ['pending', null]]);

    maskImport($other->workspace->id, $theirs);

    expect(everywhere('comments')->orderBy('id')->pluck('workspace_id')->all())->toBe([$this->workspace, $other->workspace->id])
        ->and(app(WorkspaceContext::class)->run($this->workspace, fn (): int => Comment::query()->count()))->toBe(1);
});

it('reads no rows in a job that carries no workspace', function () {
    $import = ($this->import)(['Ada Lovelace one']);

    $outcome = app(WorkspaceContext::class)->runIn(null, fn (): array => app(MaskingProcessor::class)->run($import, microtime(true) + 30, microtime(true) + 50));

    expect($outcome[0])->toBe(MaskingProcessor::DONE)
        ->and(rowsOf($import))->toBe([2 => ['pending', null]])
        ->and($this->bridge->submissions())->toBe(0);
});

<?php

use App\Enums\Role;
use App\Enums\RowReason;
use App\Enums\RowStatus;
use App\Imports\ImportLifecycle;
use App\Imports\UploadCleanup;
use App\Jobs\MaskImportJob;
use App\Jobs\WorkspaceJob;
use App\Masking\Masker;
use App\Masking\MaskingClock;
use App\Masking\MaskingLease;
use App\Masking\MaskingProcessor;
use App\Masking\MaskingSettings;
use App\Masking\MaskOutcome;
use App\Masking\SentenceSplitter;
use App\Models\Comment;
use App\Models\Import;
use App\Models\ImportRow;
use App\Models\MaskSpan;
use App\Models\RegisteredModel;
use App\Providers\AppServiceProvider;
use App\Support\Audit;
use App\Support\WorkspaceContext;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PhpAiBridge\Client;
use Tests\Support\FakeClock;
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
    $this->run = fn (int $import, float $deadline = 50): array => app(WorkspaceContext::class)->run($this->workspace, fn (): array => app(MaskingProcessor::class)->run($import, microtime(true) + 30, microtime(true) + $deadline));
    $this->comments = fn (): array => everywhere('comments')->orderBy('id')->get()->all();
    $this->status = fn (int $import): string => importOf($this->editor, $import)->status->value;
    $this->masker = fn (string $text, array $extras = []): MaskOutcome => app(Masker::class)->mask($text, $extras, 'fa-mask-1-abc', 0, microtime(true) + 30);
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
        ->and(rowsOf($import))->toBe([2 => ['stored', null], 3 => ['stored', null], 4 => ['stored', null]])
        ->and(($this->status)($import))->toBe('finished')
        ->and(importOf($this->editor, $import)->stored_name)->toBeNull()
        ->and(Storage::disk('uploads')->allFiles())->toBe([]);
});

it('records in the registry the revision and the hash of every model file, from the manifests the model fetch wrote', function () {
    $import = ($this->import)(['Ada Lovelace wrote']);

    ($this->mask)($import);

    $model = DB::table('models')->first();

    expect($model->revision)->toBe('Example/stub-ner-0@'.str_repeat('1', 40).',Example/stub-ner-1@'.str_repeat('2', 40))
        ->and($model->file_hash)->toBe(implode(',', [
            'redact/model.onnx:'.str_repeat('b', 63).'0',
            'redact/tokenizer.json:'.str_repeat('a', 63).'0',
            'redact-uncased/model.onnx:'.str_repeat('b', 63).'1',
            'redact-uncased/tokenizer.json:'.str_repeat('a', 63).'1',
        ]));
});

it('pauses, and stores nothing, when the model manifests cannot be read', function (string $folder) {
    config(['masking.model_manifest_dir' => $folder]);
    $import = ($this->import)(['Ada Lovelace wrote']);

    expect(($this->mask)($import))->toBe(MaskingProcessor::PAUSED)
        ->and(rowsOf($import))->toBe([2 => ['pending', null]])
        ->and($this->bridge->submissions())->toBe(0);
})->with([
    'no folder set' => [''],
    'a folder without them' => [sys_get_temp_dir().'/no-such-manifests'],
]);

it('pauses, and stores nothing, when a manifest does not name exactly the files the worker loads with a SHA-256 each, or is too large', function (Closure $change, array $folders = ['redact']) {
    $folder = modelManifests();

    foreach ($folders as $name) {
        $path = "{$folder}/{$name}/manifest.json";
        $written = $change(json_decode((string) file_get_contents($path), true));
        file_put_contents($path, is_string($written) ? $written : json_encode($written));
    }
    config(['masking.model_manifest_dir' => $folder]);
    $import = ($this->import)(['Ada Lovelace wrote']);

    expect(($this->mask)($import))->toBe(MaskingProcessor::PAUSED)
        ->and(rowsOf($import))->toBe([2 => ['pending', null]])
        ->and(DB::table('models')->count())->toBe(0)
        ->and($this->bridge->submissions())->toBe(0);
})->with([
    // The review's case: the tokenizer's entry alone passed.
    'no model.onnx' => [function (array $m): array {
        unset($m['files']['model.onnx']);

        return $m;
    }],
    'a malformed hash' => [function (array $m): array {
        $m['files']['model.onnx']['sha256'] = str_repeat('g', 64);

        return $m;
    }],
    'a short hash' => [function (array $m): array {
        $m['files']['model.onnx']['sha256'] = str_repeat('a', 63);

        return $m;
    }],
    'a file the worker does not load' => [function (array $m): array {
        $m['files']['vocab.txt'] = ['sha256' => str_repeat('c', 64), 'bytes' => 1];

        return $m;
    }],
    'an unknown key' => [function (array $m): array {
        $m['trusted'] = true;

        return $m;
    }],
    'an unknown key of a file' => [function (array $m): array {
        $m['files']['model.onnx']['path'] = '/elsewhere';

        return $m;
    }],
    'files as a list' => [function (array $m): array {
        $m['files'] = array_values($m['files']);

        return $m;
    }],
    // One manifest alone cannot pass the column; both together can.
    'revisions longer than the registry keeps' => [function (array $m): array {
        $m['repository'] = str_repeat('a', 64).'/'.str_repeat('b', 64);

        return $m;
    }, ['redact', 'redact-uncased']],
    'an oversized file' => [fn (array $m): string => (string) json_encode(['license' => str_repeat('x', 5000)] + $m)],
    'not JSON' => [fn (array $m): string => '{"repository":'],
]);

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

it('masks a value that straddles a cut with no white space, which neither piece would find alone', function () {
    // Rules only: the whole text is an IPv4 address after a run of letters, cut by the limit inside it.
    config(['masking.entities' => []]);
    $text = str_repeat('x', 8188).'-192.0.2.1';
    $pieces = (new SentenceSplitter(8192))->split($text);
    $import = importFile($this->editor, $this->source, "comment\n{$text}\n");

    ($this->mask)($import);

    $spans = everywhere('mask_spans')->get();
    $span = $spans[0];

    expect(array_column($pieces, 1))->toBe([str_repeat('x', 8188).'-192', '.0.2.1'])
        ->and(StubBridge::spansOf($pieces[0][1]))->toBe([])
        ->and(StubBridge::spansOf($pieces[1][1]))->toBe([])
        ->and(($this->comments)()[0]->masked_text)->toBe(str_repeat('x', 8188).'-[IPV4]')
        ->and($spans)->toHaveCount(1)
        ->and([$span->start_offset, $span->end_offset, $span->label, $span->rule])->toBe([8189, 8198, 'IPV4', 'ipv4']);
});

it('drops a window\'s span that neither meets the cut nor joins a piece\'s span, since the window\'s edge cut away its context', function () {
    // The review's example, with a digit where the pinned bridge needs a letter: the address matches only at the window's first character.
    config(['masking.entities' => []]);
    $text = str_repeat('x', 7935).'9192.0.2.1-'.str_repeat('x', 500);
    $splitter = new SentenceSplitter(8192);
    $pieces = $splitter->split($text);
    [$start, $window] = $splitter->window($text, 8192);
    $import = importFile($this->editor, $this->source, "comment\n{$text}\n");

    ($this->mask)($import);

    expect(array_map(fn (array $p): int => $p[0], $pieces))->toBe([0, 8192])
        ->and(StubBridge::spansOf($text))->toBe([])
        ->and(StubBridge::spansOf($pieces[0][1]))->toBe([])
        ->and(StubBridge::spansOf($pieces[1][1]))->toBe([])
        // The window finds it, 247 characters before the cut, and the app leaves it out.
        ->and($start)->toBe(7936)
        ->and(array_map(fn (array $s): array => [$s['start'] + $start, $s['end'] + $start], StubBridge::spansOf($window)))->toBe([[7936, 7945]])
        ->and(everywhere('mask_spans')->count())->toBe(0)
        ->and(($this->comments)()[0]->masked_text)->toBe($text);
});

it('keeps a window\'s span that overlaps a piece\'s span, though it ends before the cut, so no part of a value stays visible', function () {
    // The review's case: the piece finds a phone number, the window starting inside it an address that runs on past it.
    config(['masking.entities' => []]);
    $text = str_repeat('x', 7928).'1234567-192.0.2.1-'.str_repeat('x', 500);
    $splitter = new SentenceSplitter(8192);
    $pieces = $splitter->split($text);
    [$start, $window] = $splitter->window($text, 8192);
    $import = importFile($this->editor, $this->source, "comment\n{$text}\n");

    ($this->mask)($import);

    $spans = everywhere('mask_spans')->get();

    expect(array_map(fn (array $s): array => [$s['start'], $s['end'], $s['label']], StubBridge::spansOf($pieces[0][1])))->toBe([[7928, 7939, 'PHONE']])
        ->and($start)->toBe(7936)
        ->and(array_map(fn (array $s): array => [$s['start'] + $start, $s['end'] + $start, $s['label']], StubBridge::spansOf($window)))->toBe([[7936, 7945, 'IPV4']])
        // One span over both, the wider's label: nothing of the address is left.
        ->and(($this->comments)()[0]->masked_text)->toBe(str_repeat('x', 7928).'[PHONE]-'.str_repeat('x', 500))
        ->and($spans)->toHaveCount(1)
        ->and([$spans[0]->start_offset, $spans[0]->end_offset, $spans[0]->label])->toBe([7928, 7945, 'PHONE']);
});

it('keeps a chain of window spans that reaches a piece\'s span only through each other, whatever their order', function () {
    // The review's fixture: neither window span meets its cut; [20,25) joins the piece's [10,20), and [25,30) joins it only through [20,25).
    $span = fn (int $start, int $end, int $order): array => ['start' => $start, 'end' => $end, 'label' => 'PER', 'source' => 'model:PER', 'score' => 0.9, 'model' => StubBridge::MODEL, 'order' => $order];
    $kept = (new ReflectionMethod(Masker::class, 'withWindowSpans'))->invoke(null, [$span(10, 20, 0)], [[100, $span(25, 30, 1)], [200, $span(20, 25, 2)]]);
    $merged = (new ReflectionMethod(Masker::class, 'merge'))->invoke(null, $kept);

    expect(count($kept))->toBe(3)
        ->and(array_map(fn (array $s): array => [$s['start'], $s['end']], $merged))->toBe([[10, 30]]);
});

it('masks a phone number written with spaces across a cut at white space, whole, not only its tail', function () {
    config(['masking.max_text_chars' => 60]);
    $text = str_repeat('a', 50).' call +44 20 7946 0958 today';
    $pieces = (new SentenceSplitter(60))->split($text);
    $import = ($this->import)([$text]);

    ($this->mask)($import);

    $spans = everywhere('mask_spans')->get();

    // The cut falls between "+44 " and "20": the second piece alone finds the number without its country code.
    expect(array_column($pieces, 1))->toBe([str_repeat('a', 50).' call +44 ', '20 7946 0958 today'])
        ->and(StubBridge::masked($pieces[1][1], StubBridge::spansOf($pieces[1][1])))->toBe('[PHONE] today')
        ->and(($this->comments)()[0]->masked_text)->toBe(str_repeat('a', 50).' call [PHONE] today')
        ->and($spans->map(fn (object $s): array => [$s->start_offset, $s->end_offset, $s->label])->all())->toBe([[56, 72, 'PHONE']]);
});

it('merges spans that overlap or touch into one, with the label of a rule over a model, then of the wider, then of the earlier text', function () {
    $merge = fn (array $spans): array => array_map(
        fn (array $s): array => [$s['start'], $s['end'], $s['label']],
        (new ReflectionMethod(Masker::class, 'merge'))->invoke(null, array_map(
            fn (array $s): array => ['start' => $s[0], 'end' => $s[1], 'label' => $s[2], 'order' => $s[3], 'source' => $s[4] ?? 'rule:x', 'score' => 1.0, 'model' => 'm'],
            $spans,
        )),
    );
    $sources = fn (array $spans): array => array_column((new ReflectionMethod(Masker::class, 'merge'))->invoke(null, array_map(
        fn (array $s): array => ['start' => $s[0], 'end' => $s[1], 'label' => $s[2], 'order' => $s[3], 'source' => $s[4], 'score' => 1.0, 'model' => 'm'],
        $spans,
    )), 'source');

    // The review's case: one span from a piece's model and its window's rule; the rule's label and source win, whichever text came first.
    expect($merge([[10, 19, 'LOC', 0, 'model:LOC'], [10, 19, 'IPV4', 1, 'rule:ipv4']]))->toBe([[10, 19, 'IPV4']])
        ->and($sources([[10, 19, 'LOC', 0, 'model:LOC'], [10, 19, 'IPV4', 1, 'rule:ipv4']]))->toBe(['rule:ipv4'])
        ->and($merge([[10, 19, 'IPV4', 1, 'rule:ipv4'], [8, 19, 'LOC', 0, 'model:LOC']]))->toBe([[8, 19, 'IPV4']])
        ->and($merge([[0, 4, 'PER', 0, 'model:PER'], [2, 9, 'PER', 1, 'model:PER'], [3, 5, 'EMAIL', 2, 'rule:email']]))->toBe([[0, 9, 'EMAIL']]);

    expect($merge([[0, 5, 'WIDE', 1], [5, 9, 'NARROW', 0]]))->toBe([[0, 9, 'WIDE']])
        ->and($merge([[2, 6, 'LATER', 2], [0, 4, 'EARLIER', 1]]))->toBe([[0, 6, 'EARLIER']])
        ->and($merge([[0, 3, 'A', 0], [4, 6, 'B', 0]]))->toBe([[0, 3, 'A'], [4, 6, 'B']])
        ->and($merge([[10, 20, 'PHONE', 1], [14, 20, 'PHONE', 2], [12, 13, 'X', 0]]))->toBe([[10, 20, 'PHONE']]);
});

it('masks label values and the external id through the bridge: a label is stored masked, an id with anything in it not at all', function () {
    $import = importFile(
        $this->editor,
        $this->source,
        "ticket,comment,category\n192.0.2.1,Great service,192.0.2.1\nT-7,Fine,shop\n",
        ['text' => 'comment', 'external_id' => 'ticket', 'labels' => ['category']],
    );
    $keys = everywhere('import_rows')->where('import_id', $import)->orderBy('line_number')->pluck('dedup_key')->all();

    ($this->mask)($import);

    $comments = ($this->comments)();

    expect(array_map(fn (object $c): array => json_decode($c->labels, true), $comments))->toBe([['category' => '[IPV4]'], ['category' => 'shop']])
        ->and(array_column($comments, 'external_id'))->toBe([null, 'T-7'])
        // The dedup key was made from the id before masking and stays as it was.
        ->and(array_column($comments, 'dedup_key'))->toBe($keys)
        ->and(json_encode($comments))->not->toContain('192.0.2.1')
        // One job per row: the comment, its label and its id together.
        ->and($this->bridge->made())->toBe(2);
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

it('quarantines a comment with a grapheme longer than a piece, and cuts beside a space\'s mark without splitting it', function () {
    config(['masking.max_text_chars' => 2]);

    expect(($this->masker)("a\u{0301}\u{0302}")->reason)->toBe(RowReason::MaskGraphemeTooLong)
        ->and(($this->masker)("a \u{0301}b")->maskedText)->toBe("a \u{0301}b");

    $import = importFile($this->editor, $this->source, "comment\n\"a\u{0301}\u{0302}\"\n");
    ($this->mask)($import);

    expect(rowsOf($import))->toBe([2 => ['quarantined', 'mask_grapheme_too_long']]);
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
        ->and($this->bridge->jobsPerText()[hash('sha256', 'Ada Lovelace one')])->toBe(1)
        ->and($this->bridge->jobsPerText()[hash('sha256', 'Ada Lovelace two')])->toBe(1)
        ->and(rowsOf($import))->toBe([2 => ['stored', null], 3 => ['stored', null]]);
});

it('asks the bridge for the job it already did when a run starts again, so a retried run masks nothing twice', function () {
    $first = ($this->masker)('Grace Hopper rang');
    $again = ($this->masker)('Grace Hopper rang');

    expect($first->kind)->toBe(MaskOutcome::MASKED)
        ->and($again->maskedText)->toBe($first->maskedText)
        ->and($this->bridge->made())->toBe(1)
        ->and($this->bridge->submissions())->toBe(2);
});

it('refuses an answer with fewer or more results than the texts sent, for a comment, a label and an id in one job', function (string $step) {
    $this->bridge->script([$step]);
    $import = importFile(
        $this->editor,
        $this->source,
        "ticket,comment,category\nT-1,Ada Lovelace wrote,shop\n",
        ['text' => 'comment', 'external_id' => 'ticket', 'labels' => ['category']],
    );

    ($this->mask)($import);

    expect(rowsOf($import))->toBe([2 => ['quarantined', 'mask_invalid_answer']])
        ->and($this->bridge->made())->toBe(1)
        ->and(everywhere('comments')->count())->toBe(0);
})->with(['two results for three texts' => ['fewer_results'], 'four results for three texts' => ['more_results']]);

it('quarantines a text whose jobs keep ending without an answer once the bridge masks a probe text of the app\'s own', function (string $ending, string $reason) {
    config(['masking.retries' => 1]);
    // The first row's job ends so, the next two are masked, the first row's next job ends so again, and the probe after it is masked.
    $this->bridge->script([$ending, 'ok', 'ok', $ending]);
    $import = ($this->import)(['Ada Lovelace one', 'Ada Lovelace two', 'Ada Lovelace three']);

    ($this->mask)($import);

    expect(rowsOf($import))->toBe([2 => ['quarantined', $reason], 3 => ['stored', null], 4 => ['stored', null]])
        ->and($this->bridge->made())->toBe(5)
        ->and($this->bridge->jobsPerText()[hash('sha256', Masker::PROBE_TEXT)] ?? 0)->toBe(1)
        ->and(($this->status)($import))->toBe('finished')
        ->and(importOf($this->editor, $import)->rows_rejected)->toBe(1);
})->with([
    'crashed' => ['crashed', 'mask_failed'],
    'timed out' => ['timed_out', 'mask_timed_out'],
]);

it('quarantines a lone poison row left at the end with the default retries, and ends the import', function () {
    // The review's case: A always times out, B is stored in the first run, and no other row is left to store.
    $this->bridge->script(['timed_out', 'ok', 'timed_out', 'timed_out', 'timed_out']);
    $import = ($this->import)(['Ada Lovelace poison', 'Ada Lovelace healthy']);
    $faults = fn (): array => everywhere('import_rows')->where('import_id', $import)->orderBy('line_number')->pluck('mask_faults')->all();

    expect(($this->run)($import)[0])->toBe(MaskingProcessor::MORE)
        ->and(rowsOf($import))->toBe([2 => ['pending', null], 3 => ['stored', null]]);

    foreach (range(1, 2) as $run) {
        expect(($this->run)($import)[0])->toBe(MaskingProcessor::PAUSED);
        $this->travel(config('masking.pause_seconds') + 1)->seconds();
    }

    expect($faults())->toBe([3, 0]);

    // Its fourth ending is past the retries: it waits for the probe, its fault not yet counted.
    expect(($this->run)($import)[0])->toBe(MaskingProcessor::MORE)
        ->and(rowsOf($import))->toBe([2 => ['pending', null], 3 => ['stored', null]])
        ->and($faults())->toBe([3, 0]);

    // The next run sends the probe first; it is masked, so the text is at fault.
    expect(($this->run)($import)[0])->toBe(MaskingProcessor::DONE)
        ->and(rowsOf($import))->toBe([2 => ['quarantined', 'mask_timed_out'], 3 => ['stored', null]])
        ->and($faults())->toBe([4, 0])
        ->and($this->bridge->jobsPerText()[hash('sha256', Masker::PROBE_TEXT)] ?? 0)->toBe(1)
        ->and(($this->status)($import))->toBe('finished')
        ->and(Storage::disk('uploads')->allFiles())->toBe([]);
});

it('pauses, and quarantines nothing, when a row is past the retries and the probe fails too', function (array $probe) {
    config(['masking.retries' => 1]);
    $this->bridge->script(['crashed', 'crashed', ...$probe]);
    $import = ($this->import)(['Ada Lovelace one']);

    expect(($this->run)($import)[0])->toBe(MaskingProcessor::PAUSED);
    $this->travel(config('masking.pause_seconds') + 1)->seconds();

    // Its second ending is past the retries: the next run sends the probe first.
    expect(($this->run)($import)[0])->toBe(MaskingProcessor::MORE);

    // The bridge fails the probe as well: the bridge, not the text, and the fault is counted as the bridge's.
    expect(($this->run)($import)[0])->toBe(MaskingProcessor::PAUSED)
        ->and(rowsOf($import))->toBe([2 => ['pending', null]])
        ->and(everywhere('import_rows')->where('import_id', $import)->value('mask_faults'))->toBe(2)
        ->and(Storage::disk('uploads')->allFiles())->toHaveCount(1);

    // The bridge is well again: the probe goes first and is masked, and the row, whose fault was the bridge's, is stored.
    $this->travel(config('masking.pause_seconds') + 1)->seconds();

    expect(($this->run)($import)[0])->toBe(MaskingProcessor::DONE)
        ->and(rowsOf($import))->toBe([2 => ['stored', null]])
        ->and(everywhere('import_rows')->where('import_id', $import)->value('mask_faults'))->toBe(2);
})->with([
    'its job crashes' => [['crashed']],
    'its job times out' => [['timed_out']],
    'a server error' => [['error']],
    'a refusal' => [['refuse']],
    'no answer' => [['unreachable', 'unreachable']],
]);

it('reads on the next run, under the same key, a probe the bridge answers after the run stopped waiting for it', function () {
    // The review's case: a short run, and a probe the bridge answers only after the run has had to stop waiting.
    config(['masking.retries' => 0]);
    $clock = new FakeClock;
    app()->instance(MaskingClock::class, $clock);
    $this->bridge->script(['timed_out', 'slow']);
    // The probe's submission leaves the run about half a second to wait.
    $this->transport->afterEachSubmission(fn (int $n) => $clock->advance($n === 2 ? 5.4 : 0));
    $import = ($this->import)(['Ada Lovelace one']);
    $probes = fn (): int => $this->bridge->jobsPerText()[hash('sha256', Masker::PROBE_TEXT)] ?? 0;
    $key = fn (): ?string => everywhere('imports')->where('id', $import)->value('mask_probe_key');
    $run = fn (): array => app(WorkspaceContext::class)->run($this->workspace, fn (): array => app(MaskingProcessor::class)->run($import, $clock->now() + 5, $clock->now() + 7));

    // The row's job ends without an answer past the retries: it waits for the probe, its fault not counted.
    expect($run()[0])->toBe(MaskingProcessor::MORE)
        ->and((array) everywhere('import_rows')->where('import_id', $import)->first(['mask_faults', 'mask_diagnosis']))->toBe(['mask_faults' => 0, 'mask_diagnosis' => 'mask_timed_out']);

    // The probe goes first and the run's time runs out before its answer: a pause, nothing quarantined, the key kept.
    expect($run()[0])->toBe(MaskingProcessor::PAUSED)
        ->and($probes())->toBe(1)
        ->and($key())->not->toBeNull()
        ->and(rowsOf($import))->toBe([2 => ['pending', null]]);

    // The bridge answers it meanwhile; after the pause the next run asks under the same key and reads that answer.
    $first = $key();
    $this->bridge->finishSlow();
    $this->travel(config('masking.pause_seconds') + 1)->seconds();

    expect($run()[0])->toBe(MaskingProcessor::DONE)
        ->and($this->bridge->submissions())->toBe(3)
        ->and($this->bridge->made())->toBe(2)
        ->and($probes())->toBe(1)
        ->and($first)->not->toBeNull()
        ->and($key())->toBeNull()
        ->and(rowsOf($import))->toBe([2 => ['quarantined', 'mask_timed_out']])
        ->and(($this->status)($import))->toBe('finished');
});

it('keeps the fault of a row that ends past the retries too late in its run for the probe, and sends the probe before the row on resume', function () {
    // The review's timing: a row of two jobs at the retry limit, the first taking 30 seconds and the second ending at second 50 of 52.
    config(['masking.retries' => 0, 'masking.max_text_chars' => 20]);
    $clock = new FakeClock;
    app()->instance(MaskingClock::class, $clock);
    $this->bridge->script(['ok', 'timed_out']);
    $this->transport->afterEachSubmission(fn (int $n) => $clock->advance([1 => 30, 2 => 20][$n] ?? 0));
    $import = ($this->import)(['Ada Lovelace one']);
    $run = fn (): array => app(WorkspaceContext::class)->run($this->workspace, fn (): array => app(MaskingProcessor::class)->run($import, $clock->now() + 40, $clock->now() + 52));

    // No probe in this run, and the row's fault is not lost: it waits for the probe as a diagnosis.
    expect($run()[0])->toBe(MaskingProcessor::MORE)
        ->and($this->bridge->submissions())->toBe(2)
        ->and($this->bridge->jobsPerText()[hash('sha256', Masker::PROBE_TEXT)] ?? 0)->toBe(0)
        ->and((array) everywhere('import_rows')->where('import_id', $import)->first(['status', 'mask_faults', 'mask_diagnosis']))->toBe(['status' => 'pending', 'mask_faults' => 0, 'mask_diagnosis' => 'mask_timed_out']);

    // The resume comes after the bridge evicted the row's jobs: the probe goes first, and the row is not sent again.
    $this->bridge->forget();

    expect($run()[0])->toBe(MaskingProcessor::DONE)
        ->and($this->bridge->submissions())->toBe(3)
        ->and($this->bridge->jobsPerText()[hash('sha256', Masker::PROBE_TEXT)] ?? 0)->toBe(1)
        ->and(rowsOf($import))->toBe([2 => ['quarantined', 'mask_timed_out']])
        ->and(everywhere('import_rows')->where('import_id', $import)->value('mask_faults'))->toBe(1)
        ->and(($this->status)($import))->toBe('finished');
});

it('pauses, and quarantines nothing, when the probe runs out of the run\'s time', function () {
    config(['masking.retries' => 0]);
    $clock = new FakeClock;
    app()->instance(MaskingClock::class, $clock);
    $this->bridge->script(['crashed', 'slow']);
    // The probe's submission takes all but about half a second of the run.
    $this->transport->afterEachSubmission(fn (int $n) => $clock->advance($n === 2 ? 50.4 : 0));
    $import = ($this->import)(['Ada Lovelace one']);
    $run = fn (): array => app(WorkspaceContext::class)->run($this->workspace, fn (): array => app(MaskingProcessor::class)->run($import, $clock->now() + 40, $clock->now() + 52));

    expect($run()[0])->toBe(MaskingProcessor::MORE);

    $outcome = $run();
    $after = everywhere('imports')->where('id', $import)->first(['mask_probe_key', 'mask_paused_until']);

    expect($outcome[0])->toBe(MaskingProcessor::PAUSED)
        ->and(rowsOf($import))->toBe([2 => ['pending', null]])
        ->and((array) everywhere('import_rows')->where('import_id', $import)->first(['mask_faults', 'mask_diagnosis']))->toBe(['mask_faults' => 0, 'mask_diagnosis' => 'mask_failed'])
        ->and($after->mask_probe_key)->not->toBeNull()
        ->and($after->mask_paused_until)->not->toBeNull();
});

it('pauses, and quarantines nothing, when every job ends without an answer, as when the bridge\'s children keep dying', function () {
    config(['masking.retries' => 1]);
    $this->bridge->script(array_fill(0, 20, 'crashed'));
    $import = ($this->import)(['Ada Lovelace one', 'Ada Lovelace two']);

    // Three runs, each a pause: more endings than the retries allow, and the probes fail too, so no row is quarantined.
    foreach (range(1, 3) as $run) {
        expect(($this->mask)($import))->toBe(MaskingProcessor::PAUSED);
        $this->travel(config('masking.pause_seconds') + 1)->seconds();
    }

    expect(rowsOf($import))->toBe([2 => ['pending', null], 3 => ['pending', null]])
        ->and(everywhere('import_rows')->where('import_id', $import)->orderBy('line_number')->pluck('mask_faults')->all())->toBe([2, 2])
        ->and(Storage::disk('uploads')->allFiles())->toHaveCount(1);

    // The bridge is well again: each row's next job has a new key, and both are stored.
    $this->bridge->script([]);

    expect(($this->mask)($import))->toBe(MaskingProcessor::DONE)
        ->and(rowsOf($import))->toBe([2 => ['stored', null], 3 => ['stored', null]]);
});

it('quarantines nothing in an outage that follows earlier progress, however many times a row ends without an answer', function () {
    // The previous review's sequence: A's job crashes, B is stored, then every job crashes.
    $this->bridge->script(['crashed', 'ok', ...array_fill(0, 20, 'crashed')]);
    $import = ($this->import)(['Ada Lovelace one', 'Ada Lovelace two']);
    $faults = fn (): array => everywhere('import_rows')->where('import_id', $import)->orderBy('line_number')->pluck('mask_faults')->all();

    expect(($this->run)($import)[0])->toBe(MaskingProcessor::MORE)
        ->and(rowsOf($import))->toBe([2 => ['pending', null], 3 => ['stored', null]]);

    // Past the default retries, with B's earlier success on record: A waits for the probe, every probe fails, and A is still pending.
    foreach ([MaskingProcessor::PAUSED, MaskingProcessor::PAUSED, MaskingProcessor::MORE, MaskingProcessor::PAUSED, MaskingProcessor::PAUSED] as $outcome) {
        expect(($this->run)($import)[0])->toBe($outcome);
        $this->travel(config('masking.pause_seconds') + 1)->seconds();
    }

    expect(rowsOf($import))->toBe([2 => ['pending', null], 3 => ['stored', null]])
        ->and($faults())->toBe([4, 0])
        ->and(($this->status)($import))->toBe('parsed')
        ->and(Storage::disk('uploads')->allFiles())->toHaveCount(1);

    // The bridge is well again: A is stored.
    $this->bridge->script([]);

    expect(($this->run)($import)[0])->toBe(MaskingProcessor::DONE)
        ->and(rowsOf($import))->toBe([2 => ['stored', null], 3 => ['stored', null]]);
});

it('quarantines no good row when an outage begins just after another row was stored', function () {
    // The review's sequence, one row a run: A crash, B crash, A crash, B crash, A crash, B stored, then the outage and A's fourth crash.
    config(['masking.batch_rows' => 1]);
    $this->bridge->script([...array_fill(0, 5, 'crashed'), 'ok', ...array_fill(0, 6, 'crashed')]);
    $import = ($this->import)(['Ada Lovelace one', 'Ada Lovelace two']);
    $faults = fn (): array => everywhere('import_rows')->where('import_id', $import)->orderBy('line_number')->pluck('mask_faults')->all();
    $next = function (string $outcome) use ($import): void {
        expect(($this->run)($import)[0])->toBe($outcome);
        $this->travel(config('masking.pause_seconds') + 1)->seconds();
    };

    foreach ([[1, 0], [1, 1], [2, 1], [2, 2], [3, 2]] as $expected) {
        $next(MaskingProcessor::PAUSED);
        expect($faults())->toBe($expected);
    }

    $next(MaskingProcessor::MORE);
    expect(rowsOf($import))->toBe([2 => ['pending', null], 3 => ['stored', null]]);

    // The outage: A's fourth ending is past the retries, and every probe after it fails as well.
    foreach ([MaskingProcessor::MORE, MaskingProcessor::PAUSED, MaskingProcessor::PAUSED] as $outcome) {
        $next($outcome);
    }

    expect(rowsOf($import))->toBe([2 => ['pending', null], 3 => ['stored', null]])
        ->and($faults())->toBe([4, 2]);

    // The bridge is back: A is stored.
    $this->bridge->script([]);

    expect(($this->run)($import)[0])->toBe(MaskingProcessor::DONE)
        ->and(rowsOf($import))->toBe([2 => ['stored', null], 3 => ['stored', null]]);
});

it('tries a row whose job ended without an answer after the rows that have not, so a poison row never holds a healthy one back', function () {
    // The previous review's case: one row a run, the poison row first.
    config(['masking.batch_rows' => 1, 'masking.retries' => 1]);
    $this->bridge->script(['timed_out', 'ok', 'timed_out']);
    $import = ($this->import)(['Ada Lovelace poison', 'Ada Lovelace healthy']);

    expect(($this->run)($import)[0])->toBe(MaskingProcessor::PAUSED)
        ->and(rowsOf($import))->toBe([2 => ['pending', null], 3 => ['pending', null]]);

    $this->travel(config('masking.pause_seconds') + 1)->seconds();

    // The healthy row goes first and is stored.
    expect(($this->run)($import)[0])->toBe(MaskingProcessor::MORE)
        ->and(rowsOf($import))->toBe([2 => ['pending', null], 3 => ['stored', null]]);

    // Then the poison row ends so again, past the retries, and waits for the probe.
    expect(($this->run)($import)[0])->toBe(MaskingProcessor::MORE)
        ->and(rowsOf($import))->toBe([2 => ['pending', null], 3 => ['stored', null]]);

    // The probe is masked: quarantined.
    expect(($this->run)($import)[0])->toBe(MaskingProcessor::DONE)
        ->and(rowsOf($import))->toBe([2 => ['quarantined', 'mask_timed_out'], 3 => ['stored', null]])
        ->and(($this->status)($import))->toBe('finished');
});

it('tries the faulted rows the least recently tried first', function () {
    config(['masking.batch_rows' => 1]);
    $this->bridge->script(['crashed', 'crashed', 'crashed']);
    $import = ($this->import)(['Ada Lovelace one', 'Ada Lovelace two', 'Ada Lovelace three']);
    $faults = fn (): array => everywhere('import_rows')->where('import_id', $import)->orderBy('line_number')->pluck('mask_faults')->all();

    foreach ([[1, 0, 0], [1, 1, 0], [1, 1, 1]] as $expected) {
        ($this->run)($import);
        $this->travel(config('masking.pause_seconds') + 1)->seconds();
        expect($faults())->toBe($expected);
    }

    // Each has ended once; the one tried longest ago, line 2, goes first and is stored.
    ($this->run)($import);

    expect(rowsOf($import))->toBe([2 => ['stored', null], 3 => ['pending', null], 4 => ['pending', null]]);
});

it('stores a row whose job a restarted bridge failed, under a new key on the next run', function () {
    $this->bridge->script(['slow']);
    $import = ($this->import)(['Ada Lovelace one']);
    // The bridge restarts while the run waits on the job.
    $this->transport->afterFirstSubmission(fn () => $this->bridge->restart());

    expect(($this->mask)($import))->toBe(MaskingProcessor::PAUSED)
        ->and(rowsOf($import))->toBe([2 => ['pending', null]]);

    $this->travel(config('masking.pause_seconds') + 1)->seconds();

    expect(($this->mask)($import))->toBe(MaskingProcessor::DONE)
        ->and(rowsOf($import))->toBe([2 => ['stored', null]])
        ->and($this->bridge->made())->toBe(2);
});

it('quarantines a row at once for a failed job, a refused text or an answer that does not fit, and stores none of them', function () {
    $this->bridge->script(['failed', 'refuse', 'unmasked', 'bad_span', 'newline_label']);
    $import = ($this->import)(['Ada Lovelace one', 'Ada Lovelace two', 'Ada Lovelace three', 'Ada Lovelace four', 'ada@example.test five']);

    ($this->mask)($import);

    expect(rowsOf($import))->toBe([
        2 => ['quarantined', 'mask_failed'],
        3 => ['quarantined', 'mask_refused'],
        4 => ['quarantined', 'mask_invalid_answer'],
        5 => ['quarantined', 'mask_invalid_answer'],
        // "EMAIL\n" passes a check anchored with $; the answer is refused before it reaches a constraint.
        6 => ['quarantined', 'mask_invalid_answer'],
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

    [$outcome, $delay] = ($this->run)($import);

    expect($outcome)->toBe(MaskingProcessor::PAUSED)
        ->and($delay)->toBe(30)
        ->and(rowsOf($import))->toBe([2 => ['pending', null], 3 => ['pending', null]])
        ->and(($this->status)($import))->toBe('parsed')
        ->and(Storage::disk('uploads')->allFiles())->toHaveCount(1);

    // A run before the pause is over sends nothing.
    $submitted = $this->bridge->submissions();

    expect(($this->mask)($import))->toBe(MaskingProcessor::PAUSED)
        ->and($this->bridge->submissions())->toBe($submitted);

    // The bridge is back and the pause over: the next run masks everything and ends the import.
    $this->travel($delay + 1)->seconds();

    expect(($this->mask)($import))->toBe(MaskingProcessor::DONE)
        ->and(rowsOf($import))->toBe([2 => ['stored', null], 3 => ['stored', null]])
        ->and(Storage::disk('uploads')->allFiles())->toBe([]);
});

it('pauses on a bridge that is full for longer than the retries, and on a bridge that fails as a whole', function (array $script, string $reason) {
    config(['masking.retries' => 1]);
    $this->bridge->script($script);

    $outcome = ($this->masker)('Ada Lovelace');

    expect($outcome->kind)->toBe(MaskOutcome::PAUSED)->and($outcome->pauseReason)->toBe($reason);
})->with([
    'busy' => [['busy', 'busy'], MaskOutcome::BRIDGE_BUSY],
    'a server error' => [['error'], MaskOutcome::BRIDGE_UNAVAILABLE],
    'headers the worker refuses (431)' => [['header'], MaskOutcome::BRIDGE_UNAVAILABLE],
    'jobs that keep vanishing' => [['vanish', 'vanish'], MaskOutcome::BRIDGE_UNAVAILABLE],
]);

it('pauses without a bridge setting rather than quarantining every row', function () {
    app()->forgetInstance(Client::class);
    config(['ai_bridge.url' => null, 'ai_bridge.token' => null]);

    expect(($this->masker)('Ada Lovelace')->pauseReason)->toBe(MaskOutcome::BRIDGE_NOT_CONFIGURED);
});

it('queues the next run with a delay when the bridge is out of reach', function () {
    $this->bridge->script(array_fill(0, 10, 'unreachable'));
    $import = ($this->import)(['Ada Lovelace one']);
    // As when the worker takes the queued run: its lock is let go.
    releaseMaskingLock($import);

    app(WorkspaceContext::class)->run($this->workspace, fn () => (new MaskImportJob($this->workspace, $import))->handle(app(MaskingProcessor::class)));

    Bus::assertDispatched(MaskImportJob::class, fn (MaskImportJob $job): bool => $job->importId === $import && $job->delay === 30);
});

it('fails an import that has waited for the bridge for longer than an upload is kept, and deletes its upload', function () {
    $this->bridge->script(array_fill(0, 10, 'unreachable'));
    $import = ($this->import)(['Ada Lovelace one']);
    $this->travel(config('imports.failed_upload_hours') + 1)->hours();

    expect(($this->mask)($import))->toBe(MaskingProcessor::DONE)
        ->and(($this->status)($import))->toBe('failed')
        ->and(importOf($this->editor, $import)->report)->toBe(['reason' => ImportLifecycle::STALLED])
        ->and(Storage::disk('uploads')->allFiles())->toBe([]);
});

it('counts a run that cannot fit one bridge request toward the stall rule, so the upload does not stay', function () {
    // The review's settings: a request may take longer than the run has.
    config(['ai_bridge.request_timeout_ms' => 60000]);
    $import = ($this->import)(['Ada Lovelace one']);

    expect(($this->run)($import)[0])->toBe(MaskingProcessor::MORE)
        ->and(($this->status)($import))->toBe('parsed');

    $this->travel(config('imports.failed_upload_hours') + 1)->hours();

    expect(($this->run)($import)[0])->toBe(MaskingProcessor::DONE)
        ->and(($this->status)($import))->toBe('failed')
        ->and(importOf($this->editor, $import)->report)->toBe(['reason' => ImportLifecycle::STALLED])
        ->and(Storage::disk('uploads')->allFiles())->toBe([])
        ->and($this->bridge->submissions())->toBe(0);
});

it('refuses at boot the settings under which a run cannot finish one bridge request, or a token the worker would refuse', function () {
    $longest = MaskingSettings::longestToken('http://bridge:8090');

    expect(MaskingSettings::problems(40, 55, 2000, 90, 'http://bridge:8090', str_repeat('t', $longest)))->toBe([])
        // The worker's 16384-byte header block, less the client's other headers and this Host line.
        ->and($longest)->toBe(16384 - 128 - strlen("Host: bridge:8090\r\n"))
        ->and(MaskingSettings::problems(40, 55, 2000, 90, 'http://bridge:8090', str_repeat('t', $longest + 1)))->toHaveCount(1)
        ->and(MaskingSettings::problems(40, 55, 60000, 90, null, null)[0])->toContain('MASK_JOB_SECONDS')
        ->and(MaskingSettings::problems(40, 42, 2000, 90, null, null)[0])->toContain('MASK_JOB_TIMEOUT')
        ->and(MaskingSettings::problems(40, 55, 2000, 55, null, null)[0])->toContain('QUEUE_RETRY_AFTER');

    config(['ai_bridge.request_timeout_ms' => 60000]);
    $refuse = (new ReflectionMethod(AppServiceProvider::class, 'refuseMaskingSettingsThatCannotWork'))->getClosure(new AppServiceProvider(app()));

    expect($refuse)->toThrow(RuntimeException::class, 'MASK_JOB_SECONDS must be more than BRIDGE_REQUEST_TIMEOUT_MS');
});

it('decides the stall under the import\'s lock, on the import as it is then, not as the run loaded it', function () {
    config(['masking.retries' => 2, 'masking.batch_rows' => 1]);
    $import = ($this->import)(['Ada Lovelace one', 'Ada Lovelace two']);
    // The import was loaded long after its last step, and the bridge is out of reach for this run...
    $this->travel(config('imports.failed_upload_hours') + 1)->hours();
    $this->bridge->script(['unreachable', 'unreachable', 'unreachable']);
    // ...while the import steps forward in between, as a store does.
    $this->transport->afterFirstSubmission(fn () => app(WorkspaceContext::class)->run($this->workspace, fn () => Import::query()->findOrFail($import)->touch()));

    expect(($this->run)($import)[0])->toBe(MaskingProcessor::PAUSED)
        ->and(($this->status)($import))->toBe('parsed')
        ->and(rowsOf($import))->toBe([2 => ['pending', null], 3 => ['pending', null]]);
});

it('fails a parsed import that no run reaches once its hours are over, in the upload clean-up', function () {
    $import = ($this->import)(['Ada Lovelace one']);

    $this->travel(config('imports.failed_upload_hours') - 1)->hours();
    app(UploadCleanup::class)->sweep();
    expect(($this->status)($import))->toBe('parsed');

    $this->travel(2)->hours();
    app(UploadCleanup::class)->sweep();

    expect(($this->status)($import))->toBe('failed')
        ->and(importOf($this->editor, $import)->report)->toBe(['reason' => ImportLifecycle::STALLED])
        ->and(Storage::disk('uploads')->allFiles())->toBe([]);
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

    expect(($this->run)($import)[0])->toBe(MaskingProcessor::MORE)
        ->and(rowsOf($import))->toBe([2 => ['stored', null], 3 => ['pending', null]])
        ->and(($this->status)($import))->toBe('parsed')
        ->and(Storage::disk('uploads')->allFiles())->toHaveCount(1)
        ->and(($this->run)($import)[0])->toBe(MaskingProcessor::DONE)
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

it('goes on with more rows on the synchronous queue through the scheduled resume, never by running itself inside itself', function () {
    withMasking();
    config(['masking.batch_rows' => 1]);
    $import = ($this->import)(['Ada Lovelace one', 'Ada Lovelace two']);

    // One run, one row: the next run is not started from inside this one.
    expect(rowsOf($import))->toBe([2 => ['stored', null], 3 => ['pending', null]]);

    Artisan::call('imports:resume-masking');

    expect(rowsOf($import))->toBe([2 => ['stored', null], 3 => ['stored', null]])
        ->and(($this->status)($import))->toBe('finished');
});

it('resumes the masking of an import parsed before an upgrade, when nothing was queued for it, and queues it once', function () {
    // Parsed with the masking job held back, as by a version that had none: nothing waits for it.
    $import = ($this->import)(['Ada Lovelace one', 'Ada Lovelace two']);
    releaseMaskingLock($import);
    Bus::fake([MaskImportJob::class]);

    Artisan::call('imports:resume-masking');
    Artisan::call('imports:resume-masking');

    // The second resume finds the first one's run still waiting, and queues no other.
    Bus::assertDispatchedTimes(MaskImportJob::class, 1);
    Bus::assertDispatched(MaskImportJob::class, fn (MaskImportJob $job): bool => $job->importId === $import && $job->workspaceId === $this->workspace);

    // With a queue that runs it: the import is masked to the end.
    withMasking();
    releaseMaskingLock($import);
    Artisan::call('imports:resume-masking');

    expect(rowsOf($import))->toBe([2 => ['stored', null], 3 => ['stored', null]])
        ->and(($this->status)($import))->toBe('finished');
});

it('lets one run work on an import at a time: a resume or a second run while one works touches no row and counts no fault', function () {
    // The review's overlap: A's job crashes, and while A waits on it a resume and a second run B come.
    $this->bridge->script(['crashed']);
    $import = ($this->import)(['Ada Lovelace one', 'Ada Lovelace two']);
    releaseMaskingLock($import);
    Bus::fake([MaskImportJob::class]);
    $second = null;
    $this->transport->afterFirstSubmission(function () use ($import, &$second): void {
        Artisan::call('imports:resume-masking');
        $second = ($this->run)($import);
    });

    expect(($this->run)($import)[0])->toBe(MaskingProcessor::MORE)
        // B touched nothing, and waits for the end of A's lease.
        ->and($second[0])->toBe(MaskingProcessor::PAUSED)
        ->and($second[1])->toBeGreaterThan(config('masking.job_timeout'))
        ->and(everywhere('import_rows')->where('import_id', $import)->orderBy('line_number')->pluck('mask_faults')->all())->toBe([1, 0])
        ->and(rowsOf($import))->toBe([2 => ['pending', null], 3 => ['stored', null]])
        ->and($this->bridge->made())->toBe(2);
    Bus::assertNotDispatched(MaskImportJob::class);

    // Once A has ended, its lease is free and the next run goes on.
    expect(($this->run)($import)[0])->toBe(MaskingProcessor::DONE)
        ->and(rowsOf($import))->toBe([2 => ['stored', null], 3 => ['stored', null]]);
});

it('keeps a second run out when the unique lock expired while the first still waited, which the lease does', function () {
    $import = ($this->import)(['Ada Lovelace one', 'Ada Lovelace two']);
    Bus::fake([MaskImportJob::class]);
    // The first run waits in the queue; its unique lock is gone, so the resume queues a second.
    releaseMaskingLock($import);
    Artisan::call('imports:resume-masking');
    Bus::assertDispatchedTimes(MaskImportJob::class, 1);
    releaseMaskingLock($import);

    $first = new MaskImportJob($this->workspace, $import);
    $second = new MaskImportJob($this->workspace, $import);
    $handle = fn (MaskImportJob $job) => app(WorkspaceContext::class)->run($this->workspace, fn () => $job->handle(app(MaskingProcessor::class)));
    $this->transport->afterFirstSubmission(fn () => $handle($second));

    $handle($first);

    // The second sent nothing and queued itself for the end of the first's lease.
    Bus::assertDispatchedTimes(MaskImportJob::class, 2);
    Bus::assertDispatched(MaskImportJob::class, fn (MaskImportJob $job): bool => $job->delay > config('masking.job_timeout'));

    expect(rowsOf($import))->toBe([2 => ['stored', null], 3 => ['stored', null]])
        ->and($this->bridge->made())->toBe(2)
        ->and(everywhere('comments')->count())->toBe(2);
});

it('holds the unique lock a little over a run and the longest pause, so the resume queues a run whose job was lost once it ends', function () {
    // The import is parsed and its run queued, with its lock taken; then the queue loses the job.
    $import = ($this->import)(['Ada Lovelace one', 'Ada Lovelace two']);
    Bus::fake([MaskImportJob::class]);
    $life = (new MaskImportJob($this->workspace, $import))->uniqueFor();

    expect($life)->toBe(config('masking.job_timeout') + max(300, config('masking.pause_seconds')) + 5);

    // While the lock lives, the resume queues nothing: it reads as a run that still waits.
    $this->travel($life - 10)->seconds();
    Artisan::call('imports:resume-masking');
    Bus::assertNotDispatched(MaskImportJob::class);

    // Once it ends, the resume queues the run again, and that run masks the import.
    $this->travel(11)->seconds();
    Artisan::call('imports:resume-masking');
    Bus::assertDispatchedTimes(MaskImportJob::class, 1);
    $queued = Bus::dispatched(MaskImportJob::class)->first();
    releaseMaskingLock($import);
    app(WorkspaceContext::class)->run($this->workspace, fn () => $queued->handle(app(MaskingProcessor::class)));

    expect(rowsOf($import))->toBe([2 => ['stored', null], 3 => ['stored', null]])
        ->and(($this->status)($import))->toBe('finished');
});

it('writes nothing for a run whose lease another run took while it waited on the bridge, and ends it', function (string $step) {
    // The review's sequence: A's lease runs out while its job is with the bridge, and B takes the import.
    $this->bridge->script([$step]);
    $import = ($this->import)(['Ada Lovelace one']);
    releaseMaskingLock($import);
    Bus::fake([MaskImportJob::class]);
    $other = null;
    $this->transport->afterFirstSubmission(function () use ($import, &$other): void {
        $this->travel(config('masking.job_timeout') + MaskingLease::MARGIN_SECONDS + 1)->seconds();
        $other = app(MaskingLease::class)->take($import);
    });

    expect(($this->run)($import))->toBe([MaskingProcessor::DONE, 0])
        ->and($other)->not->toBeNull();

    $row = everywhere('import_rows')->where('import_id', $import)->first();
    $after = everywhere('imports')->where('id', $import)->first();

    // No fault, comment, quarantine or pause of A's, and B still holds the import.
    expect([$row->status, $row->mask_faults, $row->mask_fault_at])->toBe(['pending', 0, null])
        ->and(everywhere('comments')->count())->toBe(0)
        // The answer named a model; a run that may not store the row registers none.
        ->and(DB::table('models')->count())->toBe(0)
        ->and($after->status)->toBe('parsed')
        ->and($after->mask_paused_until)->toBeNull()
        ->and($after->mask_lease)->toBe($other);
    Bus::assertNotDispatched(MaskImportJob::class);
})->with([
    'a fault' => ['crashed'],
    'a store' => ['ok'],
    'a quarantine' => ['failed'],
    'a pause' => ['error'],
]);

it('writes nothing for a run that outlived its lease, though no other run has taken it yet', function (string $step) {
    $this->bridge->script([$step]);
    $import = ($this->import)(['Ada Lovelace one']);
    releaseMaskingLock($import);
    Bus::fake([MaskImportJob::class]);
    $this->transport->afterFirstSubmission(function (): void {
        $this->travel(config('masking.job_timeout') + MaskingLease::MARGIN_SECONDS + 1)->seconds();
    });

    expect(($this->run)($import))->toBe([MaskingProcessor::DONE, 0]);

    $row = everywhere('import_rows')->where('import_id', $import)->first();
    $after = everywhere('imports')->where('id', $import)->first();

    expect([$row->status, $row->mask_faults, $row->mask_fault_at])->toBe(['pending', 0, null])
        ->and(everywhere('comments')->count())->toBe(0)
        ->and(DB::table('models')->count())->toBe(0)
        ->and($after->status)->toBe('parsed')
        ->and($after->mask_paused_until)->toBeNull();
    Bus::assertNotDispatched(MaskImportJob::class);
})->with([
    'a fault' => ['crashed'],
    'a store' => ['ok'],
    'a quarantine' => ['failed'],
    'a pause' => ['error'],
]);

it('leaves the import of the run that holds the lease as it is when an older run\'s job fails for good, and that run finishes', function () {
    // The review's sequence: A's run died with its lease, which ran out; B took the import, and the queue gives up on A meanwhile.
    $import = ($this->import)(['Ada Lovelace one']);
    releaseMaskingLock($import);
    Bus::fake([MaskImportJob::class]);
    $old = app(WorkspaceContext::class)->run($this->workspace, fn (): ?string => app(MaskingLease::class)->take($import));
    $this->travel(config('masking.job_timeout') + MaskingLease::MARGIN_SECONDS + 1)->seconds();
    $seen = null;
    $this->transport->afterFirstSubmission(function () use ($import, &$seen): void {
        (new MaskImportJob($this->workspace, $import))->failed(new RuntimeException('the queue gave up'));
        $seen = everywhere('imports')->where('id', $import)->first(['status', 'report', 'mask_lease']);
    });

    expect($old)->not->toBeNull()
        ->and(($this->run)($import))->toBe([MaskingProcessor::DONE, 0])
        ->and([$seen->status, $seen->report])->toBe(['parsed', null])
        ->and($seen->mask_lease)->not->toBe($old)
        ->and(rowsOf($import))->toBe([2 => ['stored', null]])
        ->and(($this->status)($import))->toBe('finished');
});

it('fails the import itself when its run fails on the job\'s last attempt, and leaves it to a retry before that', function () {
    $import = ($this->import)(['Ada Lovelace one']);
    // An error the run does not expect, out of the middle of its work.
    $runOn = function (bool $last) use ($import): array {
        $this->transport->afterFirstSubmission(fn () => throw new LogicException('unexpected'));

        return app(WorkspaceContext::class)->run($this->workspace, fn (): array => app(MaskingProcessor::class)->run($import, microtime(true) + 30, microtime(true) + 50, $last));
    };

    expect(fn () => $runOn(false))->toThrow(LogicException::class)
        ->and(($this->status)($import))->toBe('parsed')
        ->and(everywhere('imports')->where('id', $import)->value('mask_lease'))->toBeNull();

    expect(fn () => $runOn(true))->toThrow(LogicException::class)
        ->and(($this->status)($import))->toBe('failed')
        ->and(importOf($this->editor, $import)->report)->toBe(['reason' => 'job_failed'])
        ->and(rowsOf($import))->toBe([2 => ['pending', null]]);
});

it('fails the import on the synchronous queue, where a job\'s one attempt is its last', function () {
    $import = ($this->import)(['Ada Lovelace one']);
    releaseMaskingLock($import);
    withMasking();
    $this->transport->afterFirstSubmission(fn () => throw new LogicException('unexpected'));

    $push = fn () => app(WorkspaceContext::class)->run($this->workspace, fn () => Queue::connection('sync')->push(new MaskImportJob($this->workspace, $import)));

    expect($push)->toThrow(LogicException::class, 'unexpected')
        ->and(($this->status)($import))->toBe('failed')
        ->and(importOf($this->editor, $import)->report)->toBe(['reason' => 'job_failed'])
        ->and(everywhere('imports')->where('id', $import)->value('mask_lease'))->toBeNull();
});

it('lets an older run\'s last failure through and fails nothing when another run took the lease before it failed', function () {
    // The review's sequence: on A's last attempt, B takes the lease, then A's bridge call throws.
    $import = ($this->import)(['Ada Lovelace one']);
    releaseMaskingLock($import);
    Bus::fake([MaskImportJob::class]);
    $other = null;
    $this->transport->afterFirstSubmission(function () use ($import, &$other): void {
        $this->travel(config('masking.job_timeout') + MaskingLease::MARGIN_SECONDS + 1)->seconds();
        $other = app(MaskingLease::class)->take($import);

        throw new LogicException('unexpected');
    });

    expect(fn () => app(WorkspaceContext::class)->run($this->workspace, fn (): array => app(MaskingProcessor::class)->run($import, microtime(true) + 30, microtime(true) + 50, true)))->toThrow(LogicException::class);

    $after = everywhere('imports')->where('id', $import)->first(['status', 'report', 'mask_lease']);

    expect($other)->not->toBeNull()
        ->and([$after->status, $after->report])->toBe(['parsed', null])
        ->and($after->mask_lease)->toBe($other)
        ->and(everywhere('audit_log')->where('action', Audit::IMPORT_FAILED)->count())->toBe(0);
});

it('rolls back the model it registered for a row whose comment cannot be stored, and leaves the row pending', function () {
    $import = ($this->import)(['Ada Lovelace one']);
    $registered = 0;
    RegisteredModel::created(function () use (&$registered): void {
        $registered++;
    });
    Comment::creating(fn () => throw new RuntimeException('refused for the test'));

    expect(DB::table('models')->count())->toBe(0)
        ->and(fn () => ($this->run)($import))->toThrow(RuntimeException::class)
        ->and($registered)->toBe(1)
        ->and(DB::table('models')->count())->toBe(0)
        ->and(everywhere('comments')->count())->toBe(0)
        ->and(rowsOf($import))->toBe([2 => ['pending', null]]);
});

it('does not end an import whose last row is resolved for a run that lost its lease to another', function () {
    // A's job is still with the bridge when its lease runs out; B takes the import and resolves its last row.
    $this->bridge->script(['slow']);
    $import = ($this->import)(['Ada Lovelace one']);
    releaseMaskingLock($import);
    Bus::fake([MaskImportJob::class]);
    $other = null;
    $this->transport->afterFirstSubmission(function () use ($import, &$other): void {
        $this->travel(config('masking.job_timeout') + MaskingLease::MARGIN_SECONDS + 1)->seconds();
        $other = app(MaskingLease::class)->take($import);
        everywhere('import_rows')->where('import_id', $import)->update(['status' => 'quarantined', 'reason' => 'mask_failed']);
    });

    // A's wait ends before the answer, so its next write is the finish, with no row pending.
    expect(($this->run)($import, 3.6))->toBe([MaskingProcessor::DONE, 0])
        ->and($other)->not->toBeNull();

    $after = everywhere('imports')->where('id', $import)->first();

    expect($after->status)->toBe('parsed')
        ->and($after->mask_lease)->toBe($other)
        ->and($after->stored_name)->not->toBeNull()
        ->and(Storage::disk('uploads')->allFiles())->toHaveCount(1)
        ->and(everywhere('audit_log')->where('action', Audit::IMPORT_FINISHED)->count())->toBe(0);
});

it('keeps a pause for a run queued before it began, and for the resume, then goes on', function () {
    $this->travelTo(now()->startOfSecond());
    $this->bridge->script(array_fill(0, 4, 'unreachable'));
    $import = ($this->import)(['Ada Lovelace one']);
    releaseMaskingLock($import);
    Bus::fake([MaskImportJob::class]);

    expect(($this->run)($import)[0])->toBe(MaskingProcessor::PAUSED);
    $submitted = $this->bridge->submissions();
    $faults = everywhere('import_rows')->where('import_id', $import)->value('mask_faults');

    // A run queued before the pause: it sends nothing, and queues itself for when the pause ends.
    $this->travel(10)->seconds();
    app(WorkspaceContext::class)->run($this->workspace, fn () => (new MaskImportJob($this->workspace, $import))->handle(app(MaskingProcessor::class)));
    releaseMaskingLock($import);
    Artisan::call('imports:resume-masking');

    expect($this->bridge->submissions())->toBe($submitted)
        ->and(everywhere('import_rows')->where('import_id', $import)->value('mask_faults'))->toBe($faults)
        ->and(rowsOf($import))->toBe([2 => ['pending', null]]);
    Bus::assertDispatchedTimes(MaskImportJob::class, 1);
    Bus::assertDispatched(MaskImportJob::class, fn (MaskImportJob $job): bool => $job->delay === config('masking.pause_seconds') - 10);

    // Once it is over, the resume queues a run, and a run masks.
    $this->travel(config('masking.pause_seconds'))->seconds();
    releaseMaskingLock($import);
    Artisan::call('imports:resume-masking');
    Bus::assertDispatchedTimes(MaskImportJob::class, 2);

    expect(($this->run)($import)[0])->toBe(MaskingProcessor::DONE)
        ->and(rowsOf($import))->toBe([2 => ['stored', null]]);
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
    expect(($this->run)($import, 3.6)[0])->toBe(MaskingProcessor::MORE)
        ->and(rowsOf($import))->toBe([2 => ['pending', null]]);

    $this->bridge->finishSlow();

    expect(($this->run)($import, 3.6)[0])->toBe(MaskingProcessor::DONE)
        ->and(rowsOf($import))->toBe([2 => ['stored', null]])
        ->and($this->bridge->made())->toBe(1);
});

it('submits nothing it could not finish before the run must end', function () {
    // Less than the request timeout (2000 ms) and the margin is left.
    $outcome = app(Masker::class)->mask('Ada Lovelace', [], 'fa-mask-1-abc', 0, microtime(true) + 2.5);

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
    // The no-break spaces after the sentence end in a piece of their own, which PHP's trim() would not call empty.
    $text = str_repeat('a', 57).'.'.str_repeat("\u{00A0}", 10);

    $outcome = ($this->masker)($text);

    // The first piece, and the window around the cut inside the sentence; not the piece of spaces.
    expect($outcome->kind)->toBe(MaskOutcome::MASKED)
        ->and($outcome->maskedText)->toBe($text)
        ->and($this->bridge->submissions())->toBe(2);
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

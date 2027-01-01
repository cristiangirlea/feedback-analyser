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
use App\Masking\MemorySubmissions;
use App\Masking\ModelProvenance;
use App\Masking\SentenceSplitter;
use App\Models\Comment;
use App\Models\Import;
use App\Models\ImportRow;
use App\Models\MaskSpan;
use App\Models\RegisteredModel;
use App\Providers\AppServiceProvider;
use App\Support\Audit;
use App\Support\WorkspaceContext;
use Illuminate\Bus\UniqueLock;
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
    // Each submission of the Masker called alone takes the next number, as a row's do.
    $this->submissions = new MemorySubmissions;
    $this->masker = fn (string $text, array $extras = []): MaskOutcome => app(Masker::class)->mask($text, $extras, 'fa-mask-1-abc', 'test-model-files', $this->submissions, microtime(true) + 30);
    // The entries of a row's `mask_jobs`: its jobs in flight and the spans of its batches done.
    $this->saved = fn (int $import): array => array_values(array_filter(explode(',', trim((string) everywhere('import_rows')->where('import_id', $import)->value('mask_jobs'), '{}')), fn (string $entry): bool => $entry !== ''));
    $this->attempts = fn (int $import): array => everywhere('import_rows')->where('import_id', $import)->orderBy('line_number')->get(['mask_faults', 'mask_attempts'])->map(fn (object $row): array => (array) $row)->all();
    // No key reaches the bridge twice.
    $this->keysOnce = function (): void {
        $keys = $this->bridge->sentKeys();

        expect($keys)->not->toContain(null)
            ->and(array_unique($keys))->toBe($keys);
    };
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
        ->and(array_map(fn (object $s): array => [$s->original_start, $s->original_end, $s->label, $s->rule, $s->model_id === null ? null : 'model'], $spans->all()))->toBe([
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

    $spans = everywhere('mask_spans')->orderBy('original_start')->get();
    $found = $spans->map(fn (object $s): string => mb_substr($text, $s->original_start, $s->original_end - $s->original_start, 'UTF-8'))->all();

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
        ->and([$span->original_start, $span->original_end, $span->label, $span->rule])->toBe([8189, 8198, 'IPV4', 'ipv4']);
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
        ->and([$spans[0]->original_start, $spans[0]->original_end, $spans[0]->label])->toBe([7928, 7945, 'PHONE']);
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
        ->and($spans->map(fn (object $s): array => [$s->original_start, $s->original_end, $s->label])->all())->toBe([[56, 72, 'PHONE']]);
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
        // One job for both rows: each one's comment, label and id together.
        ->and($this->bridge->made())->toBe(1);
});

it('places spans by code point after emoji and combining marks, as PHP and the bridge count them', function () {
    $text = "Zoe\u{0308} \u{1F469}\u{200D}\u{1F469}\u{200D}\u{1F467} wrote: Grace Hopper, grace@example.test";
    $import = ($this->import)([$text]);

    ($this->mask)($import);

    $spans = everywhere('mask_spans')->orderBy('original_start')->get();

    // "Zoë" is 4 code points, the family 5: "Grace" starts at 18, though at byte 32.
    expect($spans->pluck('original_start')->all())->toBe([18, 32])
        ->and(strpos($text, 'Grace'))->toBe(32)
        ->and($spans->map(fn (object $s): string => mb_substr($text, $s->original_start, $s->original_end - $s->original_start, 'UTF-8'))->all())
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

it('retries a busy bridge and a lost answer, each submission under a key of its own, and stores each row once', function () {
    // Three texts to a job, each row's comment, label and id: every job is one row's, as the script counts them.
    config(['masking.texts_per_job' => 3]);
    // The stub asks for a second, as the bridge does; a cap below that would pause instead.
    config(['masking.retry_max_ms' => 1000]);
    $this->bridge->script(['busy', 'draining', 'ok', 'lost_answer', 'ok']);
    $import = ($this->import)(['Ada Lovelace one', 'Ada Lovelace two']);

    ($this->mask)($import);

    // Two refusals made no job; the lost answer's job is left, and the row is sent again under its next number.
    expect($this->bridge->submissions())->toBe(5)
        ->and($this->bridge->made())->toBe(3)
        ->and($this->bridge->jobsPerText()[hash('sha256', 'Ada Lovelace one')])->toBe(1)
        ->and($this->bridge->jobsPerText()[hash('sha256', 'Ada Lovelace two')])->toBe(2)
        ->and(everywhere('import_rows')->where('import_id', $import)->orderBy('line_number')->pluck('mask_attempts')->all())->toBe([3, 2])
        ->and(everywhere('comments')->count())->toBe(2)
        ->and(rowsOf($import))->toBe([2 => ['stored', null], 3 => ['stored', null]]);
    ($this->keysOnce)();
});

it('rebuilds a text masked before from its saved spans without the bridge, and sends it again only under the next number once they are gone', function () {
    $first = ($this->masker)('Grace Hopper rang');
    // The bridge forgot the job: the saved answer alone rebuilds the text.
    $this->bridge->forget();
    $again = ($this->masker)('Grace Hopper rang');

    expect($first->kind)->toBe(MaskOutcome::MASKED)
        ->and($again->maskedText)->toBe($first->maskedText)
        ->and($again->spans)->toBe($first->spans)
        ->and($this->submissions->jobs)->toBe([])
        ->and($this->bridge->made())->toBe(1);

    $this->submissions->answers = [];
    $third = ($this->masker)('Grace Hopper rang');

    expect($third->maskedText)->toBe($first->maskedText)
        ->and($this->bridge->made())->toBe(2)
        ->and($this->bridge->sentKeys())->toBe(['fa-mask-1-abc-a1', 'fa-mask-1-abc-a2']);
});

it('refuses an answer with fewer or more results than the texts sent, for a comment, a label and an id in one job', function (string $step) {
    // The job of three texts, then the comment alone, as a failed job of several texts sends it.
    $this->bridge->script([$step, $step]);
    $import = importFile(
        $this->editor,
        $this->source,
        "ticket,comment,category\nT-1,Ada Lovelace wrote,shop\n",
        ['text' => 'comment', 'external_id' => 'ticket', 'labels' => ['category']],
    );

    ($this->mask)($import);

    expect(rowsOf($import))->toBe([2 => ['quarantined', 'mask_invalid_answer']])
        ->and($this->bridge->made())->toBe(2)
        ->and(everywhere('comments')->count())->toBe(0);
})->with(['two results for three texts' => ['fewer_results'], 'four results for three texts' => ['more_results']]);

it('holds the import, and quarantines nothing, when a row\'s jobs keep ending without an answer past the retries', function (string $ending, string $reason) {
    // Three texts to a job, each row's comment, label and id: every job is one row's. A row's first failed job sends
    // its comment again alone, and so does every later try of that row: a step that fails it first comes twice.
    config(['masking.texts_per_job' => 3]);
    config(['masking.retries' => 1]);
    // The first row's job ends so, the next two are masked, and the first row's next job ends so again.
    $this->bridge->script([$ending, $ending, 'ok', 'ok', $ending]);
    $import = ($this->import)(['Ada Lovelace one', 'Ada Lovelace two', 'Ada Lovelace three']);

    expect(($this->mask)($import))->toBe(MaskingProcessor::DONE);

    $held = importOf($this->editor, $import);

    expect(rowsOf($import))->toBe([2 => ['pending', null], 3 => ['stored', null], 4 => ['stored', null]])
        ->and([$held->status->value, $held->mask_held_line, $held->mask_held_reason])->toBe(['parsed', 2, $reason])
        ->and(everywhere('import_rows')->where('import_id', $import)->where('line_number', 2)->value('mask_faults'))->toBe(2)
        ->and($held->rows_rejected)->toBe(0)
        ->and(Storage::disk('uploads')->allFiles())->toHaveCount(1);

    // Held: a further run does no row work and asks the bridge nothing.
    expect(($this->mask)($import))->toBe(MaskingProcessor::DONE)
        ->and($this->bridge->submissions())->toBe(5)
        ->and(rowsOf($import)[2])->toBe(['pending', null]);
})->with([
    'crashed' => ['crashed', 'mask_failed'],
    'timed out' => ['timed_out', 'mask_timed_out'],
]);

it('holds the import for a lone row that keeps timing out with the default retries, and goes on once a person resumes it', function () {
    // Three texts to a job, each row's comment, label and id: every job is one row's. A row's first failed job sends
    // its comment again alone, and so does every later try of that row: a step that fails it first comes twice.
    config(['masking.texts_per_job' => 3]);
    // A always times out, B is stored in the first run, and no other row is left to store.
    $this->bridge->script(['timed_out', 'timed_out', 'ok', 'timed_out', 'timed_out', 'timed_out']);
    $import = ($this->import)(['Ada Lovelace poison', 'Ada Lovelace healthy']);
    $faults = fn (): array => everywhere('import_rows')->where('import_id', $import)->orderBy('line_number')->pluck('mask_faults')->all();

    expect(($this->run)($import)[0])->toBe(MaskingProcessor::MORE)
        ->and(rowsOf($import))->toBe([2 => ['pending', null], 3 => ['stored', null]]);

    foreach (range(1, 2) as $run) {
        expect(($this->run)($import)[0])->toBe(MaskingProcessor::PAUSED);
        $this->travel(config('masking.pause_seconds') + 1)->seconds();
    }

    // Its fourth ending is past the retries: the import is held, the row pending.
    expect(($this->run)($import)[0])->toBe(MaskingProcessor::DONE)
        ->and($faults())->toBe([4, 0])
        ->and(rowsOf($import))->toBe([2 => ['pending', null], 3 => ['stored', null]])
        ->and(importOf($this->editor, $import)->mask_held_line)->toBe(2)
        ->and(($this->status)($import))->toBe('parsed');

    // A person resumes it and the bridge masks it now: stored under a key no earlier job had.
    call($this->editor->token, 'POST', "api/v1/workspaces/{$this->workspace}/imports/{$import}/resume", holdOf($import))->assertOk();

    expect(($this->run)($import)[0])->toBe(MaskingProcessor::DONE)
        ->and(rowsOf($import))->toBe([2 => ['stored', null], 3 => ['stored', null]])
        ->and($this->bridge->made())->toBe(9)
        ->and(($this->status)($import))->toBe('finished')
        ->and(Storage::disk('uploads')->allFiles())->toBe([]);
});

it('starts the held row again with a fresh count of retries on resume, and holds again only past that many more', function () {
    config(['masking.retries' => 1]);
    // The first ending is the row's job of three texts, then its comment alone; every later one its comment alone.
    $this->bridge->script(array_fill(0, 5, 'crashed'));
    $import = ($this->import)(['Ada Lovelace one']);
    $row = fn (): array => (array) everywhere('import_rows')->where('import_id', $import)->first(['mask_faults', 'mask_retry_from']);

    expect(($this->run)($import)[0])->toBe(MaskingProcessor::PAUSED);
    $this->travel(config('masking.pause_seconds') + 1)->seconds();

    expect(($this->run)($import)[0])->toBe(MaskingProcessor::DONE)
        ->and($row())->toBe(['mask_faults' => 2, 'mask_retry_from' => 0])
        ->and(importOf($this->editor, $import)->mask_held_line)->toBe(2);

    call($this->editor->token, 'POST', "api/v1/workspaces/{$this->workspace}/imports/{$import}/resume", holdOf($import))->assertOk();

    // One more ending is within the fresh retries: a pause, not a hold.
    expect(($this->run)($import)[0])->toBe(MaskingProcessor::PAUSED)
        ->and($row())->toBe(['mask_faults' => 3, 'mask_retry_from' => 2])
        ->and(importOf($this->editor, $import)->mask_held_line)->toBeNull();
    $this->travel(config('masking.pause_seconds') + 1)->seconds();

    // The next is past them: held again. Every job was a new one, so no old answer was read back.
    expect(($this->run)($import)[0])->toBe(MaskingProcessor::DONE)
        ->and($row())->toBe(['mask_faults' => 4, 'mask_retry_from' => 2])
        ->and(importOf($this->editor, $import)->mask_held_line)->toBe(2)
        ->and($this->bridge->made())->toBe(5)
        ->and(rowsOf($import))->toBe([2 => ['pending', null]]);
});

it('writes the hold of a row that ends past the retries at the very end of its run, and asks the bridge nothing more', function () {
    // One text to a job at the retry limit: the comment's job takes 30 seconds and the label's ends at second 50 of 52.
    config(['masking.retries' => 0, 'masking.texts_per_job' => 1]);
    $clock = new FakeClock;
    app()->instance(MaskingClock::class, $clock);
    $this->bridge->script(['ok', 'timed_out']);
    $this->transport->afterEachSubmission(fn (int $n) => $clock->advance([1 => 30, 2 => 20][$n] ?? 0));
    $import = ($this->import)(['Ada Lovelace one']);
    $run = fn (): array => app(WorkspaceContext::class)->run($this->workspace, fn (): array => app(MaskingProcessor::class)->run($import, $clock->now() + 40, $clock->now() + 52));

    expect($run()[0])->toBe(MaskingProcessor::DONE)
        ->and($this->bridge->submissions())->toBe(2)
        ->and((array) everywhere('import_rows')->where('import_id', $import)->first(['status', 'mask_faults']))->toBe(['status' => 'pending', 'mask_faults' => 1])
        ->and(importOf($this->editor, $import)->mask_held_reason)->toBe('mask_timed_out');

    // The bridge forgets its jobs meanwhile; the held import sends nothing.
    $this->bridge->forget();

    expect($run()[0])->toBe(MaskingProcessor::DONE)
        ->and($this->bridge->submissions())->toBe(2)
        ->and(($this->status)($import))->toBe('parsed');
});

it('only pauses, and never holds or charges a row, when the bridge\'s children keep failing to start, for more runs than the retries', function () {
    // Three texts to a job, each row's comment, label and id: every job is one row's, as the script counts them.
    config(['masking.texts_per_job' => 3]);
    config(['masking.retries' => 1]);
    $this->bridge->script(array_fill(0, 4, 'start_failed'));
    $import = ($this->import)(['Ada Lovelace one', 'Ada Lovelace two']);
    $counts = fn (): array => everywhere('import_rows')->where('import_id', $import)->orderBy('line_number')->get(['mask_faults', 'mask_attempts'])->map(fn (object $row): array => (array) $row)->all();

    foreach (range(1, 4) as $run) {
        expect(($this->mask)($import))->toBe(MaskingProcessor::PAUSED)
            ->and(importOf($this->editor, $import)->mask_held_line)->toBeNull();
        $this->travel(config('masking.pause_seconds') + 1)->seconds();
    }

    // Four endings, three past the retries, and none of them counted against the row; each run's job was a new one.
    expect($counts())->toBe([['mask_faults' => 0, 'mask_attempts' => 4], ['mask_faults' => 0, 'mask_attempts' => 0]])
        ->and(rowsOf($import))->toBe([2 => ['pending', null], 3 => ['pending', null]])
        ->and($this->bridge->made())->toBe(4)
        ->and(Storage::disk('uploads')->allFiles())->toHaveCount(1);

    // The bridge is well again: both are stored without anyone acting, the first under a key no earlier job had.
    expect(($this->mask)($import))->toBe(MaskingProcessor::DONE)
        ->and(rowsOf($import))->toBe([2 => ['stored', null], 3 => ['stored', null]])
        ->and($this->bridge->made())->toBe(6);
});

it('holds when a worker crashes on the same row past the retries, since a crash may come from the text', function () {
    config(['masking.retries' => 1]);
    // The first ending is the row's job of three texts, then its comment alone; the second its comment alone.
    $this->bridge->script(array_fill(0, 3, 'crashed'));
    $import = ($this->import)(['Ada Lovelace one']);

    expect(($this->mask)($import))->toBe(MaskingProcessor::PAUSED);
    $this->travel(config('masking.pause_seconds') + 1)->seconds();

    expect(($this->mask)($import))->toBe(MaskingProcessor::DONE)
        ->and(importOf($this->editor, $import)->mask_held_reason)->toBe('mask_failed')
        ->and((array) everywhere('import_rows')->where('import_id', $import)->first(['mask_faults', 'mask_attempts']))->toBe(['mask_faults' => 2, 'mask_attempts' => 3]);
});

it('never sends a resumed row under a key the bridge has seen, though a job vanished just before the ending that held it', function () {
    config(['masking.retries' => 1]);
    // First run: a timeout. Second run: a job that vanishes, then a timeout past the retries. After the resume: an answer.
    // The first timeout is the row's job of three texts, then its comment alone; from then on its texts go alone.
    $this->bridge->script(['timed_out', 'timed_out', 'vanish', 'timed_out', 'ok']);
    $import = ($this->import)(['Ada Lovelace one']);

    expect(($this->run)($import)[0])->toBe(MaskingProcessor::PAUSED);
    $this->travel(config('masking.pause_seconds') + 1)->seconds();

    expect(($this->run)($import)[0])->toBe(MaskingProcessor::DONE)
        ->and(importOf($this->editor, $import)->mask_held_line)->toBe(2)
        ->and($this->bridge->made())->toBe(4);

    call($this->editor->token, 'POST', "api/v1/workspaces/{$this->workspace}/imports/{$import}/resume", holdOf($import))->assertOk();

    // A key used before would be answered with its old timeout and hold the import again; a new one is masked.
    expect(($this->run)($import)[0])->toBe(MaskingProcessor::DONE)
        ->and($this->bridge->submissions())->toBe(7)
        ->and($this->bridge->made())->toBe(7)
        ->and(rowsOf($import))->toBe([2 => ['stored', null]]);
    ($this->keysOnce)();
});

it('never sends a key twice when a job vanishes and the run ends before its next submission, and a new run starts', function () {
    config(['masking.retries' => 1]);
    $clock = new FakeClock;
    app()->instance(MaskingClock::class, $clock);
    $this->bridge->script(['vanish', 'ok']);
    // The first submission takes most of the run: once its job is gone, too little is left to send the row again.
    $this->transport->afterEachSubmission(fn (int $n) => $clock->advance($n === 1 ? 6 : 0));
    $import = ($this->import)(['Ada Lovelace one']);
    $run = fn (): array => app(WorkspaceContext::class)->run($this->workspace, fn (): array => app(MaskingProcessor::class)->run($import, $clock->now() + 5, $clock->now() + 9));

    expect($run()[0])->toBe(MaskingProcessor::MORE)
        ->and(rowsOf($import))->toBe([2 => ['pending', null]])
        ->and($this->bridge->submissions())->toBe(1)
        ->and((array) everywhere('import_rows')->where('import_id', $import)->first(['mask_faults', 'mask_attempts']))->toBe(['mask_faults' => 0, 'mask_attempts' => 1]);

    // The bridge lost the job and its key; the next run takes the next number.
    $this->bridge->forget();

    expect($run()[0])->toBe(MaskingProcessor::DONE)
        ->and(rowsOf($import))->toBe([2 => ['stored', null]])
        ->and($this->bridge->made())->toBe(2);

    $row = everywhere('import_rows')->where('import_id', $import)->first(['id', 'dedup_key', 'mask_attempts']);
    $prefix = 'fa-mask-'.$row->id.'-'.substr($row->dedup_key, 0, 16);

    expect($this->bridge->sentKeys())->toBe(["{$prefix}-a1", "{$prefix}-a2"])
        ->and($row->mask_attempts)->toBe(2);
    ($this->keysOnce)();
});

it('only pauses for a cancelled job, charges the row nothing, and sends it under a new key on the next run', function () {
    $this->bridge->script(['cancelled']);
    $import = ($this->import)(['Ada Lovelace one']);

    expect(($this->mask)($import))->toBe(MaskingProcessor::PAUSED)
        ->and(rowsOf($import))->toBe([2 => ['pending', null]])
        ->and(importOf($this->editor, $import)->mask_held_line)->toBeNull()
        ->and((array) everywhere('import_rows')->where('import_id', $import)->first(['mask_faults', 'mask_attempts']))->toBe(['mask_faults' => 0, 'mask_attempts' => 1]);

    $this->travel(config('masking.pause_seconds') + 1)->seconds();

    expect(($this->mask)($import))->toBe(MaskingProcessor::DONE)
        ->and(rowsOf($import))->toBe([2 => ['stored', null]])
        ->and($this->bridge->made())->toBe(2)
        ->and(count($this->bridge->sentKeys()))->toBe(2);
    ($this->keysOnce)();
});

it('holds, and quarantines no good row, when an outage begins just after another row was stored', function () {
    // One row a run: A crash, B crash, A crash, B crash, A crash, B stored, then the outage and A's fourth crash.
    // Each row's first crash is its job of three texts, then its comment alone; from then on its texts go alone.
    config(['masking.batch_rows' => 1]);
    $this->bridge->script([...array_fill(0, 7, 'crashed'), 'ok', 'ok', 'ok', ...array_fill(0, 6, 'crashed')]);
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

    // The outage: A's fourth ending is past the retries, so the import is held, and runs after it do nothing.
    $next(MaskingProcessor::DONE);
    $next(MaskingProcessor::DONE);

    expect(rowsOf($import))->toBe([2 => ['pending', null], 3 => ['stored', null]])
        ->and($faults())->toBe([4, 2])
        ->and($this->bridge->submissions())->toBe(11);

    // The bridge is back and a person resumes: A is stored.
    $this->bridge->script([]);
    call($this->editor->token, 'POST', "api/v1/workspaces/{$this->workspace}/imports/{$import}/resume", holdOf($import))->assertOk();

    expect(($this->run)($import)[0])->toBe(MaskingProcessor::DONE)
        ->and(rowsOf($import))->toBe([2 => ['stored', null], 3 => ['stored', null]]);
});

it('tries a row whose job ended without an answer after the rows that have not, so a poison row never holds a healthy one back', function () {
    // One row a run, the poison row first.
    // The poison row's first timeout is its job of three texts, then its comment alone; the second its comment alone.
    config(['masking.batch_rows' => 1, 'masking.retries' => 1]);
    $this->bridge->script(['timed_out', 'timed_out', 'ok', 'timed_out']);
    $import = ($this->import)(['Ada Lovelace poison', 'Ada Lovelace healthy']);

    expect(($this->run)($import)[0])->toBe(MaskingProcessor::PAUSED)
        ->and(rowsOf($import))->toBe([2 => ['pending', null], 3 => ['pending', null]]);

    $this->travel(config('masking.pause_seconds') + 1)->seconds();

    // The healthy row goes first and is stored.
    expect(($this->run)($import)[0])->toBe(MaskingProcessor::MORE)
        ->and(rowsOf($import))->toBe([2 => ['pending', null], 3 => ['stored', null]]);

    // Then the poison row ends so again, past the retries, and holds the import.
    expect(($this->run)($import)[0])->toBe(MaskingProcessor::DONE)
        ->and(rowsOf($import))->toBe([2 => ['pending', null], 3 => ['stored', null]])
        ->and(importOf($this->editor, $import)->mask_held_line)->toBe(2);

    // A person skips it: quarantined with its reason, and the import ends.
    call($this->editor->token, 'POST', "api/v1/workspaces/{$this->workspace}/imports/{$import}/skip", holdOf($import))->assertOk();

    expect(($this->run)($import)[0])->toBe(MaskingProcessor::DONE)
        ->and(rowsOf($import))->toBe([2 => ['quarantined', 'mask_timed_out'], 3 => ['stored', null]])
        ->and(($this->status)($import))->toBe('finished');
});

it('tries the faulted rows the least recently tried first', function () {
    // Each row's crash is its job of three texts, then its comment alone.
    config(['masking.batch_rows' => 1]);
    $this->bridge->script(array_fill(0, 6, 'crashed'));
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

    // A pause that charges the row nothing.
    expect(($this->mask)($import))->toBe(MaskingProcessor::PAUSED)
        ->and(rowsOf($import))->toBe([2 => ['pending', null]])
        ->and((array) everywhere('import_rows')->where('import_id', $import)->first(['mask_faults', 'mask_attempts']))->toBe(['mask_faults' => 0, 'mask_attempts' => 1]);

    $this->travel(config('masking.pause_seconds') + 1)->seconds();

    expect(($this->mask)($import))->toBe(MaskingProcessor::DONE)
        ->and(rowsOf($import))->toBe([2 => ['stored', null]])
        ->and($this->bridge->made())->toBe(2);
});

it('quarantines a row at once for a failed job, a refused text or an answer that does not fit, and stores none of them', function () {
    // Three texts to a job, each row's comment, label and id: every job is one row's. A row's first failed job sends
    // its comment again alone, and so does every later try of that row: a step that fails it first comes twice.
    config(['masking.texts_per_job' => 3]);
    $this->bridge->script(['failed', 'failed', 'refuse', 'refuse', 'unmasked', 'unmasked', 'bad_span', 'bad_span', 'newline_label', 'newline_label']);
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

it('only pauses through an outage of more runs than the retries allow: it never holds the import, quarantines a row or counts a fault', function (string $step, bool $configured) {
    config(['masking.retries' => 1]);

    if (! $configured) {
        app()->forgetInstance(Client::class);
        config(['ai_bridge.url' => null, 'ai_bridge.token' => null]);
    }

    $this->bridge->script(array_fill(0, 40, $step));
    $import = ($this->import)(['Ada Lovelace one', 'Ada Lovelace two']);

    foreach (range(1, 4) as $run) {
        expect(($this->run)($import)[0])->toBe(MaskingProcessor::PAUSED);
        // Past any pause: Retry-After is at most 300 seconds.
        $this->travel(301)->seconds();
    }

    expect(everywhere('imports')->where('id', $import)->value('mask_held_line'))->toBeNull()
        ->and(rowsOf($import))->toBe([2 => ['pending', null], 3 => ['pending', null]])
        ->and(everywhere('import_rows')->where('import_id', $import)->orderBy('line_number')->pluck('mask_faults')->all())->toBe([0, 0])
        ->and(($this->status)($import))->toBe('parsed');
})->with([
    'busy' => ['busy', true],
    'draining' => ['draining', true],
    'unreachable' => ['unreachable', true],
    'unavailable' => ['error', true],
    'not configured' => ['ok', false],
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
    // The second row's job of three texts fails, then its comment alone.
    config(['masking.batch_rows' => 1]);
    $this->bridge->script(['ok', 'failed', 'failed']);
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
    workUntilEmpty();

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
    // Three texts to a job, each row's comment, label and id: every job is one row's. A row's first failed job sends
    // its comment again alone, and so does every later try of that row: a step that fails it first comes twice.
    config(['masking.texts_per_job' => 3]);
    // The review's overlap: A's job crashes, and while A waits on it a resume and a second run B come.
    $this->bridge->script(['crashed', 'crashed']);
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
        ->and($this->bridge->made())->toBe(3);
    Bus::assertNotDispatched(MaskImportJob::class);

    // Once A has ended, its lease is free and the next run goes on.
    expect(($this->run)($import)[0])->toBe(MaskingProcessor::DONE)
        ->and(rowsOf($import))->toBe([2 => ['stored', null], 3 => ['stored', null]]);
});

it('keeps a second run out when the unique lock expired while the first still waited, which the lease does', function () {
    // Three texts to a job, each row's comment, label and id: every job is one row's, as the script counts them.
    config(['masking.texts_per_job' => 3]);
    $import = ($this->import)(['Ada Lovelace one', 'Ada Lovelace two']);
    Bus::fake([MaskImportJob::class]);
    // The first run is in no queue the resume can read, and its unique lock is gone, so the resume queues a second.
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

it('keeps one masking job waiting per import through every resume while no worker runs, and queues a lost one again', function () {
    $first = ($this->import)(['Ada Lovelace one']);
    $second = ($this->import)(['Grace Hopper two']);
    // Both parsed with nothing queued for them, as before an upgrade.
    releaseMaskingLock($first);
    releaseMaskingLock($second);
    withMasking();
    config(['queue.default' => 'database']);
    $this->freezeSecond();
    $waiting = fn (): array => DB::table('jobs')->orderBy('id')->pluck('payload')
        ->map(fn (string $payload): int => json_decode($payload, true)['importId'])->sort()->values()->all();
    $resume = function (): void {
        foreach (range(1, 3) as $ignored) {
            Artisan::call('imports:resume-masking');
        }
    };
    $past = (new MaskImportJob($this->workspace, $first))->uniqueFor() + 1;

    $resume();
    expect($waiting())->toBe([$first, $second]);

    // Past the unique lock, with the workers still stopped: only the queue says that each run still waits, also one whose worker died with it.
    DB::table('jobs')->whereRaw("payload::jsonb ->> 'importId' = ?", [(string) $second])->update(['reserved_at' => now()->getTimestamp(), 'attempts' => 1]);
    $this->travel($past)->seconds();
    $lock = Cache::lock(UniqueLock::getKey(new MaskImportJob($this->workspace, $first)));
    expect($lock->get())->toBeTrue();
    $lock->release();
    $resume();
    expect($waiting())->toBe([$first, $second]);

    // One import's job is lost: that import is queued again, and the other's job does not stand for it.
    DB::table('jobs')->whereRaw("payload::jsonb ->> 'importId' = ?", [(string) $first])->delete();
    $resume();
    expect($waiting())->toBe([$first, $second]);

    workUntilEmpty();

    expect(($this->status)($first))->toBe('finished')
        ->and(($this->status)($second))->toBe('finished');
});

it('writes nothing for a run whose lease another run took while it waited on the bridge, and ends it', function (string $step, int $retries = 3) {
    // A's lease runs out while its job is with the bridge, and B takes the import.
    config(['masking.retries' => $retries]);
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

    // No fault, comment, quarantine, hold or pause of A's, and B still holds the import.
    expect([$row->status, $row->mask_faults, $row->mask_fault_at])->toBe(['pending', 0, null])
        ->and(everywhere('comments')->count())->toBe(0)
        // The answer named a model; a run that may not store the row registers none.
        ->and(DB::table('models')->count())->toBe(0)
        ->and($after->status)->toBe('parsed')
        ->and($after->mask_paused_until)->toBeNull()
        ->and([$after->mask_held_line, $after->mask_held_reason, $after->mask_held_at])->toBe([null, null, null])
        ->and($after->mask_lease)->toBe($other);
    Bus::assertNotDispatched(MaskImportJob::class);
})->with([
    'a fault' => ['crashed'],
    'a hold' => ['crashed', 0],
    'a store' => ['ok'],
    'a quarantine' => ['failed'],
    'a pause' => ['error'],
]);

it('writes nothing for a run that outlived its lease, though no other run has taken it yet', function (string $step, int $retries = 3) {
    config(['masking.retries' => $retries]);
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
        ->and($after->mask_paused_until)->toBeNull()
        ->and($after->mask_held_line)->toBeNull();
    Bus::assertNotDispatched(MaskImportJob::class);
})->with([
    'a fault' => ['crashed'],
    'a hold' => ['crashed', 0],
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

it('leaves a row pending when the run ends before the bridge answers, and the next run reads the same job instead of sending it again', function () {
    $this->bridge->script(['slow']);
    $import = ($this->import)(['Ada Lovelace one']);

    // Room for one submission (the request timeout and the margin) and a short wait, not for the bridge's deadline.
    expect(($this->run)($import, 3.6)[0])->toBe(MaskingProcessor::MORE)
        ->and(rowsOf($import))->toBe([2 => ['pending', null]]);

    $this->bridge->finishSlow();

    expect(($this->run)($import, 3.6)[0])->toBe(MaskingProcessor::DONE)
        ->and(rowsOf($import))->toBe([2 => ['stored', null]])
        ->and($this->bridge->submissions())->toBe(1)
        ->and(($this->attempts)($import))->toBe([['mask_faults' => 0, 'mask_attempts' => 1]])
        ->and(everywhere('comments')->count())->toBe(1);
    ($this->keysOnce)();
});

it('keeps the jobs the bridge accepted for a row of several batches across runs, and sends only the batch that never got one', function () {
    // A comment of two sentences cut into two pieces, then the label and the id: three batches.
    config(['masking.max_text_chars' => 20]);
    $clock = new FakeClock;
    app()->instance(MaskingClock::class, $clock);
    // The second answer comes late: too little of the run is left to send the third batch.
    $this->transport->afterEachSubmission(fn (int $n) => $clock->advance($n === 2 ? 7 : 0));
    $import = ($this->import)(['Ada Lovelace one. Grace Hopper two.']);
    $run = fn (): array => app(WorkspaceContext::class)->run($this->workspace, fn (): array => app(MaskingProcessor::class)->run($import, $clock->now() + 5, $clock->now() + 9));

    expect($run()[0])->toBe(MaskingProcessor::MORE)
        ->and(rowsOf($import))->toBe([2 => ['pending', null]])
        ->and($this->bridge->submissions())->toBe(2)
        // The first two batches are done and saved; the third was never sent.
        ->and(preg_grep('/:done:/', ($this->saved)($import)))->toHaveCount(2);

    // The next run rebuilds the first two batches and sends the third alone.
    expect($run()[0])->toBe(MaskingProcessor::DONE)
        ->and(rowsOf($import))->toBe([2 => ['stored', null]])
        ->and($this->bridge->submissions())->toBe(3)
        ->and($this->bridge->made())->toBe(3)
        ->and(($this->attempts)($import))->toBe([['mask_faults' => 0, 'mask_attempts' => 3]])
        ->and(everywhere('comments')->value('masked_text'))->toBe('[PER] one. [PER] two.');
    ($this->keysOnce)();
});

it('reads the job of an earlier run that the bridge still has, and sends nothing again, when the run ended while it waited for the last', function () {
    config(['masking.max_text_chars' => 20]);
    $this->bridge->script(['ok', 'ok', 'slow']);
    $import = ($this->import)(['Ada Lovelace one. Grace Hopper two.']);

    // Room for each submission and a short wait: the third job is still running when the run ends.
    expect(($this->run)($import, 3.6)[0])->toBe(MaskingProcessor::MORE)
        ->and($this->bridge->submissions())->toBe(3);

    $this->bridge->finishSlow();

    expect(($this->run)($import, 3.6)[0])->toBe(MaskingProcessor::DONE)
        ->and(rowsOf($import))->toBe([2 => ['stored', null]])
        ->and($this->bridge->submissions())->toBe(3)
        ->and(($this->attempts)($import))->toBe([['mask_faults' => 0, 'mask_attempts' => 3]]);
    ($this->keysOnce)();
});

it('sends a batch again under the next number when its saved job is gone, without counting that toward a pause', function () {
    config(['masking.retries' => 0]);
    $this->bridge->script(['slow']);
    $import = ($this->import)(['Ada Lovelace one']);

    expect(($this->run)($import, 3.6)[0])->toBe(MaskingProcessor::MORE);

    // The bridge's retention passed meanwhile: the saved job is gone, and the row is sent again.
    $this->bridge->forget();

    expect(($this->run)($import)[0])->toBe(MaskingProcessor::DONE)
        ->and(rowsOf($import))->toBe([2 => ['stored', null]])
        ->and($this->bridge->made())->toBe(2)
        ->and(($this->attempts)($import))->toBe([['mask_faults' => 0, 'mask_attempts' => 2]]);
    ($this->keysOnce)();
});

it('rebuilds the batches it checked from their saved spans once the bridge has forgotten every job, and sends only the batch that was still out', function () {
    // A comment of two sentences cut into two pieces, then the label and the id: three batches.
    config(['masking.max_text_chars' => 20]);
    $this->bridge->script(['ok', 'ok', 'slow']);
    $import = ($this->import)(['Ada Lovelace one. Grace Hopper two.']);

    // The run's time ends while the third job is still running.
    expect(($this->run)($import, 3.6)[0])->toBe(MaskingProcessor::MORE)
        ->and($this->bridge->submissions())->toBe(3);

    $saved = ($this->saved)($import);

    // Two batches done, kept as offsets and codes; the third as its job.
    expect(preg_grep('/:done:/', $saved))->toHaveCount(2)
        ->and(preg_grep('/\A[0-9]+:[0-9a-f]{16}:[a-f0-9]{32}:[0-9]+:[0-9]+:[0-9]+\z/', $saved))->toHaveCount(1)
        ->and(implode(',', $saved))->not->toContain('Lovelace')->not->toContain('Hopper')->not->toContain('email');

    // The bridge's retention passed: all three jobs are gone.
    $this->bridge->forget();

    expect(($this->run)($import)[0])->toBe(MaskingProcessor::DONE)
        ->and(rowsOf($import))->toBe([2 => ['stored', null]])
        ->and($this->bridge->submissions())->toBe(4)
        ->and(($this->attempts)($import))->toBe([['mask_faults' => 0, 'mask_attempts' => 4]])
        ->and(everywhere('comments')->value('masked_text'))->toBe('[PER] one. [PER] two.')
        ->and(everywhere('mask_spans')->orderBy('original_start')->get(['original_start', 'original_end', 'label', 'score'])->map(fn (object $span): array => (array) $span)->all())->toBe([
            ['original_start' => 0, 'original_end' => 12, 'label' => 'PER', 'score' => 0.97],
            ['original_start' => 18, 'original_end' => 30, 'label' => 'PER', 'score' => 0.97],
        ])
        ->and(($this->saved)($import))->toBe([]);
    ($this->keysOnce)();
});

it('sends again only the batch whose job expired at the bridge, under the next number', function () {
    config(['masking.max_text_chars' => 20]);
    $this->bridge->script(['ok', 'ok', 'slow']);
    $import = ($this->import)(['Ada Lovelace one. Grace Hopper two.']);

    expect(($this->run)($import, 3.6)[0])->toBe(MaskingProcessor::MORE);

    // The third job alone expired; the first two are still at the bridge.
    $this->bridge->forgetLast();

    expect(($this->run)($import)[0])->toBe(MaskingProcessor::DONE)
        ->and(rowsOf($import))->toBe([2 => ['stored', null]])
        ->and($this->bridge->made())->toBe(4)
        ->and(array_map(fn (string $key): string => substr($key, strrpos($key, '-') + 1), $this->bridge->sentKeys()))->toBe(['a1', 'a2', 'a3', 'a4'])
        ->and(everywhere('comments')->value('masked_text'))->toBe('[PER] one. [PER] two.');
    ($this->keysOnce)();
});

it('drops the work saved under another split limit and sends every batch of the new split, never reading an old job for a new text', function () {
    // No sentence ends: every cut has a window, and a change of the limit moves them.
    config(['masking.max_text_chars' => 200]);
    $text = str_repeat('a', 400).str_repeat('b', 1600);
    $this->bridge->script(['ok', 'ok', 'slow']);
    $import = ($this->import)([$text]);

    expect(($this->run)($import, 3.6)[0])->toBe(MaskingProcessor::MORE)
        ->and($this->bridge->submissions())->toBe(3)
        ->and(($this->saved)($import))->not->toBe([]);

    // The batches saved under the old limit, by place and fingerprint.
    $old = array_unique(array_map(fn (string $entry): string => implode(':', array_slice(explode(':', $entry), 0, 2)), ($this->saved)($import)));
    // The old third job now has an answer, for the text it was given under the old limit.
    $this->bridge->finishSlow();
    config(['masking.max_text_chars' => 210]);
    $before = $this->bridge->submissions();
    $this->bridge->script(['ok', 'slow']);

    // The run ends with the row still pending, before storing it could empty the column.
    expect(($this->run)($import, 3.6)[0])->toBe(MaskingProcessor::MORE)
        ->and(rowsOf($import))->toBe([2 => ['pending', null]]);

    $kept = ($this->saved)($import);

    expect($kept)->not->toBe([])
        ->and(array_filter($kept, fn (string $entry): bool => array_any($old, fn (string $batch): bool => str_starts_with($entry, "{$batch}:"))))->toBe([]);

    $this->bridge->finishSlow();

    expect(($this->run)($import)[0])->toBe(MaskingProcessor::DONE)
        ->and(rowsOf($import))->toBe([2 => ['stored', null]])
        ->and(everywhere('comments')->value('masked_text'))->toBe($text)
        ->and(($this->saved)($import))->toBe([]);

    $sent = $this->bridge->submissions() - $before;
    // The same row masked afresh under the new limit sends as many batches: none came from old work.
    $fresh = $this->bridge->submissions();
    ($this->masker)($text, ['label:channel' => 'email', 'external_id' => 'T-0']);

    expect($sent)->toBe($this->bridge->submissions() - $fresh)
        ->and($sent)->toBeGreaterThan(3);
    ($this->keysOnce)();
});

it('sends again every batch checked under other model files of the same name, and records the new files', function (Closure $change, string $field, string $recorded) {
    config(['masking.max_text_chars' => 20]);
    $this->bridge->script(['ok', 'ok', 'slow']);
    $import = ($this->import)(['Ada Lovelace one. Grace Hopper two.']);

    expect(($this->run)($import, 3.6)[0])->toBe(MaskingProcessor::MORE)
        ->and(preg_grep('/:done:/', ($this->saved)($import)))->toHaveCount(2);

    // The model files are upgraded under the same name: one manifest changes.
    $path = config('masking.model_manifest_dir').'/redact/manifest.json';
    $before = ModelProvenance::redact();
    file_put_contents($path, json_encode($change(json_decode((string) file_get_contents($path), true)), JSON_THROW_ON_ERROR));

    // Only the field the case names differs from before.
    expect(array_keys(array_diff_assoc((array) ModelProvenance::redact(), (array) $before)))->toBe([$field]);
    $this->bridge->finishSlow();

    expect(($this->run)($import)[0])->toBe(MaskingProcessor::DONE)
        ->and(rowsOf($import))->toBe([2 => ['stored', null]])
        // Three batches before, all three again: nothing of the old files was read back.
        ->and($this->bridge->submissions())->toBe(6)
        ->and(DB::table('models')->pluck($field)->all())->toBe([$recorded])
        ->and(DB::table('models')->pluck('name')->all())->toBe([StubBridge::MODEL])
        ->and(everywhere('mask_spans')->whereNotNull('model_id')->distinct()->pluck('model_id')->all())->toBe(DB::table('models')->pluck('id')->all());
    ($this->keysOnce)();
})->with([
    'a new revision' => [function (array $manifest): array {
        $manifest['revision'] = str_repeat('3', 40);

        return $manifest;
    }, 'revision', 'Example/stub-ner-0@'.str_repeat('3', 40).',Example/stub-ner-1@'.str_repeat('2', 40)],
    'a new file hash under the same revision' => [function (array $manifest): array {
        $manifest['files']['model.onnx']['sha256'] = str_repeat('c', 64);

        return $manifest;
    }, 'file_hash', implode(',', [
        'redact/model.onnx:'.str_repeat('c', 64),
        'redact/tokenizer.json:'.str_repeat('a', 63).'0',
        'redact-uncased/model.onnx:'.str_repeat('b', 63).'1',
        'redact-uncased/tokenizer.json:'.str_repeat('a', 63).'1',
    ])],
]);

it('sends again a batch checked by a model of another name than the bridge now answers with', function () {
    config(['masking.max_text_chars' => 20]);
    $this->bridge->script(['ok', 'ok', 'slow']);
    $import = ($this->import)(['Ada Lovelace one. Grace Hopper two.']);

    $named = fn (string $model): array => preg_grep('/:done:[0-9]+:'.preg_quote($model, '/').'\z/', ($this->saved)($import));

    expect(($this->run)($import, 3.6)[0])->toBe(MaskingProcessor::MORE)
        ->and($named(StubBridge::MODEL))->toHaveCount(2);

    // The bridge comes back with another model and none of its jobs; the first batch sent again stays out.
    $this->bridge->forget();
    $this->bridge->reportModel('stub-names-renamed');
    $this->bridge->script(['ok', 'slow']);

    // The row is still pending, and the checkpoints of the old name are already gone.
    expect(($this->run)($import, 3.6)[0])->toBe(MaskingProcessor::MORE)
        ->and(rowsOf($import))->toBe([2 => ['pending', null]])
        ->and($this->bridge->submissions())->toBe(5)
        ->and($named(StubBridge::MODEL))->toBe([])
        ->and($named('stub-names-renamed'))->toHaveCount(1);

    $this->bridge->finishSlow();

    expect(($this->run)($import)[0])->toBe(MaskingProcessor::DONE)
        ->and(rowsOf($import))->toBe([2 => ['stored', null]])
        // The batch still out, then the two checkpoints of the old name.
        ->and($this->bridge->submissions())->toBe(6)
        ->and(DB::table('models')->pluck('name')->all())->toBe(['stub-names-renamed'])
        ->and(everywhere('mask_spans')->whereNotNull('model_id')->count())->toBe(2);
    ($this->keysOnce)();
});

it('removes the checkpoints of the old name with the first one saved under the new, so a worker that stops right after leaves the new name alone', function () {
    config(['masking.max_text_chars' => 20]);
    $this->bridge->script(['ok', 'ok', 'slow']);
    $import = ($this->import)(['Ada Lovelace one. Grace Hopper two.']);
    $named = fn (string $model): array => preg_grep('/:done:[0-9]+:'.preg_quote($model, '/').'\z/', ($this->saved)($import));

    expect(($this->run)($import, 3.6)[0])->toBe(MaskingProcessor::MORE)
        ->and($named(StubBridge::MODEL))->toHaveCount(2);

    $this->bridge->forget();
    $this->bridge->reportModel('stub-names-renamed');
    $stop = true;
    $saved = false;
    // What the first write that removes a checkpoint of the old name holds: a worker may stop right after it.
    $firstRemoval = null;
    $oldDone = fn (string $column): int => preg_match_all('/:done:[0-9]+:'.preg_quote(StubBridge::MODEL, '/').'[,}]/', $column);
    // The worker dies at the first write to the row after the checkpoint of the new name was saved.
    ImportRow::updating(function (ImportRow $row) use (&$stop, &$saved, &$firstRemoval, $oldDone): void {
        if ($stop && $saved) {
            throw new RuntimeException('stopped for the test');
        }

        $renamed = $row->isDirty('mask_jobs') && preg_match('/:done:[0-9]+:stub-names-renamed[,}]/', (string) $row->mask_jobs) === 1;

        if ($firstRemoval === null && $row->isDirty('mask_jobs') && $oldDone((string) $row->mask_jobs) < $oldDone((string) $row->getOriginal('mask_jobs'))) {
            $firstRemoval = (string) $row->mask_jobs;
        }

        $saved = $renamed;
    });

    expect(fn () => ($this->run)($import))->toThrow(RuntimeException::class)
        ->and($firstRemoval)->not->toBeNull()
        ->and(preg_match('/:done:[0-9]+:stub-names-renamed[,}]/', (string) $firstRemoval))->toBe(1)
        ->and($this->bridge->submissions())->toBe(4)
        ->and($named(StubBridge::MODEL))->toBe([])
        ->and($named('stub-names-renamed'))->toHaveCount(1);

    $stop = false;

    expect(($this->run)($import)[0])->toBe(MaskingProcessor::DONE)
        ->and(rowsOf($import))->toBe([2 => ['stored', null]])
        // Both batches saved under the old name went to the bridge again.
        ->and($this->bridge->submissions())->toBe(6)
        ->and(DB::table('models')->pluck('name')->all())->toBe(['stub-names-renamed'])
        ->and(everywhere('mask_spans')->whereNotNull('model_id')->count())->toBe(2);
    ($this->keysOnce)();
});

it('stores only the new name\'s answers when the batches of the old name are sent again and answered in the same run', function () {
    config(['masking.max_text_chars' => 20]);
    $this->bridge->script(['ok', 'ok', 'slow']);
    $import = ($this->import)(['Ada Lovelace one. Grace Hopper two.']);

    expect(($this->run)($import, 3.6)[0])->toBe(MaskingProcessor::MORE)
        ->and(preg_grep('/:done:/', ($this->saved)($import)))->toHaveCount(2);

    // The bridge comes back with another name and none of its jobs; every batch is answered at once.
    $this->bridge->forget();
    $this->bridge->reportModel('stub-names-renamed');
    $this->bridge->script(['ok', 'ok', 'ok']);

    expect(($this->run)($import)[0])->toBe(MaskingProcessor::DONE)
        ->and(rowsOf($import))->toBe([2 => ['stored', null]])
        // The third batch, then the two checked under the old name, all in this run.
        ->and($this->bridge->submissions())->toBe(6)
        ->and(DB::table('models')->pluck('name')->all())->toBe(['stub-names-renamed'])
        ->and(everywhere('mask_spans')->whereNotNull('model_id')->count())->toBe(2)
        ->and(everywhere('mask_spans')->whereNotNull('model_id')->distinct()->pluck('model_id')->all())->toBe(DB::table('models')->where('name', 'stub-names-renamed')->pluck('id')->all())
        ->and(everywhere('comments')->value('masked_text'))->toBe('[PER] one. [PER] two.');
    ($this->keysOnce)();
});

it('empties a row\'s checkpoints in the same transaction as every change that ends it or its import', function (Closure $end, int $line, array $row, string $status) {
    config(['masking.max_text_chars' => 20]);
    // The second row never gets an answer, so the import stays open unless the change ends it.
    $this->bridge->byText(['Turing' => 'slow']);
    $this->bridge->script(['ok', 'ok', 'slow']);
    // A combining mark: a split limit of one code point cannot cut it.
    $import = ($this->import)(["Ada Lovelace one. Grace Hopper two\u{301}.", 'Alan Turing waits']);
    $column = fn (int $line): string => (string) everywhere('import_rows')->where('import_id', $import)->where('line_number', $line)->value('mask_jobs');

    expect(($this->run)($import, 3.6)[0])->toBe(MaskingProcessor::MORE)
        ->and(rowsOf($import))->toBe([2 => ['pending', null], 3 => ['pending', null]])
        ->and(substr_count($column(2), ':done:'))->toBe(2);

    $end->call($this, $import, $column(2));

    expect(rowsOf($import)[$line])->toBe($row)
        ->and(($this->status)($import))->toBe($status)
        ->and($column($line))->toBe('{}');

    if ($status !== 'parsed') {
        expect(everywhere('import_rows')->where('import_id', $import)->where('mask_jobs', '!=', '{}')->count())->toBe(0);
    }
})->with([
    'stored' => [function (int $import): void {
        $this->bridge->finishSlow();
        ($this->run)($import, 3.6);
    }, 2, ['stored', null], 'parsed'],
    'duplicate' => [function (int $import): void {
        $key = everywhere('import_rows')->where('import_id', $import)->where('line_number', 2)->value('dedup_key');
        app(WorkspaceContext::class)->run($this->workspace, fn () => Comment::query()->create(['source_id' => $this->source->id, 'masked_text' => '[PER] one', 'dedup_key' => $key, 'labels' => '{}']));
        ($this->run)($import, 3.6);
    }, 2, ['duplicate', null], 'parsed'],
    'skipped by a maintainer' => [function (int $import, string $saved): void {
        config(['masking.retries' => 0]);
        $this->bridge->forgetLast();
        $this->bridge->script(['timed_out', 'timed_out']);
        ($this->run)($import, 3.6);

        // The hold keeps the checked batches; only the skip ends them.
        expect(importOf($this->editor, $import)->mask_held_line)->toBe(2)
            ->and(substr_count((string) everywhere('import_rows')->where('import_id', $import)->where('line_number', 2)->value('mask_jobs'), ':done:'))->toBe(2);

        call($this->editor->token, 'POST', "api/v1/workspaces/{$this->workspace}/imports/{$import}/skip", holdOf($import))->assertOk();
    }, 2, ['quarantined', 'mask_timed_out'], 'parsed'],
    'quarantined for a failed job' => [function (int $import): void {
        $this->bridge->forgetLast();
        $this->bridge->script(['failed', 'failed']);
        ($this->run)($import, 3.6);
    }, 2, ['quarantined', 'mask_failed'], 'parsed'],
    'quarantined for an answer that does not fit' => [function (int $import): void {
        $this->bridge->forgetLast();
        $this->bridge->script(['fewer_results', 'fewer_results']);
        ($this->run)($import, 3.6);
    }, 2, ['quarantined', 'mask_invalid_answer'], 'parsed'],
    'quarantined for a refused text' => [function (int $import): void {
        $this->bridge->forgetLast();
        $this->bridge->script(['refuse', 'refuse']);
        ($this->run)($import, 3.6);
    }, 2, ['quarantined', 'mask_refused'], 'parsed'],
    'quarantined for a grapheme longer than a piece' => [function (int $import): void {
        config(['masking.max_text_chars' => 1]);
        // Under this limit no batch of the second row holds its marker.
        $this->bridge->otherwise('slow');
        ($this->run)($import, 3.6);
    }, 2, ['quarantined', 'mask_grapheme_too_long'], 'parsed'],
    'quarantined as a row the upload no longer reads' => [function (int $import, string $saved): void {
        // A line past the end of the file, carrying the checkpoints the first row has.
        app(WorkspaceContext::class)->run($this->workspace, function () use ($import, $saved): void {
            // Rows tried before come last: the new row is reached before the slow one.
            ImportRow::query()->where('import_id', $import)->update(['mask_fault_at' => now()->utc()->format('Y-m-d H:i:s.u')]);
            ImportRow::query()->create(['import_id' => $import, 'line_number' => 99, 'dedup_key' => str_repeat('b', 64), 'status' => RowStatus::Pending, 'mask_jobs' => $saved]);
        });
        ($this->run)($import, 3.6);
    }, 99, ['quarantined', 'malformed_row'], 'parsed'],
    'finished' => [function (int $import, string $saved): void {
        $this->bridge->finishSlow();
        ($this->run)($import, 3.6);

        // A checkpoint left on the stored row, which only the import's end clears.
        app(WorkspaceContext::class)->run($this->workspace, fn () => ImportRow::query()->where('import_id', $import)->where('line_number', 2)->update(['mask_jobs' => $saved]));

        expect(rowsOf($import)[2])->toBe(['stored', null])
            ->and(substr_count((string) everywhere('import_rows')->where('import_id', $import)->where('line_number', 2)->value('mask_jobs'), ':done:'))->toBe(2);

        // The second row's job ends, and with it the import; the first try fails while it clears the checkpoints.
        $this->bridge->byText([]);
        $this->bridge->finishSlow();
        $fail = true;
        DB::listen(function (QueryExecuted $query) use (&$fail): void {
            // The import's end clears its rows by import id; a row's own end names the row.
            if ($fail && preg_match('/\Aupdate "import_rows" set "mask_jobs" = \? where \("import_id" = \? and "mask_jobs" != \?\)/', $query->sql) === 1) {
                throw new RuntimeException('clean-up failed for the test');
            }
        });

        expect(fn () => ($this->run)($import))->toThrow(RuntimeException::class)
            ->and(($this->status)($import))->toBe('parsed')
            ->and(substr_count((string) everywhere('import_rows')->where('import_id', $import)->where('line_number', 2)->value('mask_jobs'), ':done:'))->toBe(2);

        $fail = false;
        ($this->run)($import);
    }, 2, ['stored', null], 'finished'],
    'the import failed' => [function (int $import): void {
        Storage::disk('uploads')->delete(Storage::disk('uploads')->allFiles());
        ($this->run)($import);
    }, 2, ['pending', null], 'failed'],
    'the import stalled' => [function (int $import): void {
        $this->travel(config('imports.failed_upload_hours') + 1)->hours();
        ($this->run)($import, 3.6);
    }, 2, ['pending', null], 'failed'],
    'the hold ran out' => [function (int $import): void {
        config(['masking.retries' => 0]);
        $this->bridge->forgetLast();
        $this->bridge->script(['timed_out', 'timed_out']);
        ($this->run)($import, 3.6);
        $this->travel(config('imports.failed_upload_hours') + 1)->hours();
        ($this->run)($import, 3.6);
    }, 2, ['pending', null], 'failed'],
]);

it('keeps the job that ended past the retries saved when the hold cannot be written, and counts it once when the run is tried again', function () {
    config(['masking.retries' => 0]);
    // The row's job of three texts, then its comment alone.
    $this->bridge->script(['timed_out', 'timed_out']);
    $import = ($this->import)(['Ada Lovelace one']);
    $refuse = true;
    // The worker dies in the hold's transaction, after the job's ending was read.
    Import::updating(function (Import $import) use (&$refuse): void {
        if ($refuse && $import->isDirty('mask_hold_id')) {
            throw new RuntimeException('refused for the test');
        }
    });

    expect(fn () => ($this->run)($import))->toThrow(RuntimeException::class)
        ->and(($this->attempts)($import))->toBe([['mask_faults' => 0, 'mask_attempts' => 2]])
        ->and(($this->saved)($import))->toHaveCount(2)
        ->and(importOf($this->editor, $import)->mask_held_line)->toBeNull();

    $refuse = false;

    // The retry reads the same ended job, counts it once and holds; nothing is sent again.
    expect(($this->run)($import)[0])->toBe(MaskingProcessor::DONE)
        ->and(importOf($this->editor, $import)->mask_held_line)->toBe(2)
        ->and(($this->attempts)($import))->toBe([['mask_faults' => 1, 'mask_attempts' => 2]])
        ->and($this->bridge->made())->toBe(2)
        // The ended job is forgotten; the row still sends its texts one to a job.
        ->and(($this->saved)($import))->toBe(['alone'])
        ->and(rowsOf($import))->toBe([2 => ['pending', null]]);
});

it('reads the same job again after a status read that does not get through, and sends nothing more', function () {
    $this->transport->unreachableReads(1);
    $import = ($this->import)(['Ada Lovelace one']);

    expect(($this->run)($import)[0])->toBe(MaskingProcessor::DONE)
        ->and(rowsOf($import))->toBe([2 => ['stored', null]])
        ->and($this->bridge->submissions())->toBe(1)
        ->and(($this->attempts)($import))->toBe([['mask_faults' => 0, 'mask_attempts' => 1]])
        ->and(everywhere('comments')->count())->toBe(1);
});

it('sends nothing when saving the submission number took the time the request needed', function () {
    $clock = new FakeClock;
    app()->instance(MaskingClock::class, $clock);
    // Saving the number waits two seconds for the workspace's lock.
    $submissions = new MemorySubmissions(fn () => $clock->advance(2));

    // Three seconds left: enough for a request of two and the margin before the number, not after it.
    $outcome = app(Masker::class)->mask('Ada Lovelace', [], 'fa-mask-1-abc', 'test-model-files', $submissions, $clock->now() + 4);

    expect($outcome->kind)->toBe(MaskOutcome::LATER)
        ->and($submissions->number)->toBe(1)
        ->and($this->bridge->submissions())->toBe(0);
});

it('counts a row whose key another import stored while its job failed as a duplicate, and never holds, faults or quarantines it', function (string $step, int $retries) {
    config(['masking.retries' => $retries]);
    // Every job of the first import's row, its job of two texts and then its comment alone.
    $this->bridge->byText(['Ada Lovelace first' => $step]);
    $mapping = ['text' => 'comment', 'external_id' => 'ticket'];
    Bus::fake([MaskImportJob::class]);
    $first = importFile($this->editor, $this->source, "ticket,comment\n42,Ada Lovelace first\n", $mapping);
    $second = importFile($this->editor, $this->source, "ticket,comment\n42,Ada Lovelace second\n", $mapping);
    releaseMaskingLock($first);
    releaseMaskingLock($second);
    // While the first import's job is with the bridge, the second stores the same key.
    $this->transport->afterFirstSubmission(fn () => expect(($this->run)($second)[0])->toBe(MaskingProcessor::DONE));

    expect(($this->run)($first)[0])->toBe(MaskingProcessor::DONE)
        ->and(rowsOf($first))->toBe([2 => ['duplicate', null]])
        ->and(importOf($this->editor, $first)->rows_duplicate)->toBe(1)
        ->and(importOf($this->editor, $first)->mask_held_line)->toBeNull()
        ->and(importOf($this->editor, $first)->status->value)->toBe('finished')
        ->and(($this->attempts)($first))->toBe([['mask_faults' => 0, 'mask_attempts' => 2]])
        ->and(rowsOf($second))->toBe([2 => ['stored', null]])
        ->and(everywhere('comments')->count())->toBe(1)
        ->and(Storage::disk('uploads')->allFiles())->toBe([]);
})->with([
    'a timeout past the retries' => ['timed_out', 0],
    'a timeout below the retries' => ['timed_out', 1],
    'a failed task' => ['failed', 0],
]);

it('submits nothing it could not finish before the run must end', function () {
    // Less than the request timeout (2000 ms) and the margin is left.
    $outcome = app(Masker::class)->mask('Ada Lovelace', [], 'fa-mask-1-abc', 'test-model-files', $this->submissions, microtime(true) + 2.5);

    expect($outcome->kind)->toBe(MaskOutcome::LATER)
        ->and($this->bridge->submissions())->toBe(0);
});

it('stores a row once when a second run masks the same import meanwhile, and the bridge makes one job per key', function () {
    // Three texts to a job, each row's comment, label and id: every job is one row's, as the script counts them.
    config(['masking.texts_per_job' => 3]);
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

it('counts a row the upload no longer reads as a duplicate when another import stored its key, and does not quarantine it', function () {
    $mapping = ['text' => 'comment', 'external_id' => 'ticket'];
    Bus::fake([MaskImportJob::class]);
    $first = importFile($this->editor, $this->source, "ticket,comment\n42,Ada Lovelace first\n", $mapping);
    $second = importFile($this->editor, $this->source, "ticket,comment\n42,All fine\n", $mapping);
    releaseMaskingLock($first);
    releaseMaskingLock($second);

    expect(($this->run)($second)[0])->toBe(MaskingProcessor::DONE)
        ->and(rowsOf($second))->toBe([2 => ['stored', null]]);

    // A lower limit: the reader no longer returns the first import's row.
    config(['imports.max_text_chars' => 10]);

    expect(($this->run)($first)[0])->toBe(MaskingProcessor::DONE)
        ->and(rowsOf($first))->toBe([2 => ['duplicate', null]])
        ->and(importOf($this->editor, $first)->rows_duplicate)->toBe(1)
        ->and(importOf($this->editor, $first)->status->value)->toBe('finished')
        ->and($this->bridge->made())->toBe(1);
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

    expect(fn () => app(WorkspaceContext::class)->run($this->workspace, fn () => DB::transaction(fn () => MaskSpan::query()->create(['comment_id' => $comment->id, 'original_start' => 0, 'original_end' => 1, 'masked_start' => 0, 'masked_end' => 7, 'score' => 1.0] + $values))))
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

// Values longer and shorter than their labels, after emoji and combining marks, so the two pairs of offsets differ.
const TWO_PAIRS_TEXTS = [
    "Zoe\u{0308} \u{1F469}\u{200D}\u{1F469}\u{200D}\u{1F467} wrote: Grace Hopper, grace@example.test, call +44 20 7946 0958",
    // An e-mail shorter than its label, before other spans, so the masked text grows there.
    "Mail a@b.c: Ada Lovelace and Alan Turing met at 192.0.2.1 \u{1F61E} today",
    'Nothing personal here',
];

it('stores each span where its label sits in the masked text, which the original text and the original pair rebuild', function () {
    ($this->mask)(($this->import)(TWO_PAIRS_TEXTS));

    $comments = ($this->comments)();
    expect($comments)->toHaveCount(3);

    foreach ($comments as $index => $comment) {
        $spans = everywhere('mask_spans')->where('comment_id', $comment->id)->orderBy('masked_start')->get();
        $text = TWO_PAIRS_TEXTS[$index];
        $rebuilt = '';
        $cursor = 0;
        $placed = [];

        foreach ($spans as $span) {
            expect(mb_substr($comment->masked_text, $span->masked_start, $span->masked_end - $span->masked_start, 'UTF-8'))->toBe("[{$span->label}]");

            $rebuilt .= mb_substr($text, $cursor, $span->original_start - $cursor, 'UTF-8');
            $label = "[{$span->label}]";
            $placed[] = [mb_strlen($rebuilt, 'UTF-8'), mb_strlen($rebuilt.$label, 'UTF-8')];
            $rebuilt .= $label;
            $cursor = $span->original_end;
        }

        expect($rebuilt.mb_substr($text, $cursor, null, 'UTF-8'))->toBe($comment->masked_text)
            ->and($spans->map(fn (object $s): array => [$s->masked_start, $s->masked_end])->all())->toBe($placed);
    }

    expect(everywhere('mask_spans')->count())->toBe(7);
});

it('stores the original pair of each span as long as the value the bridge reported', function () {
    ($this->mask)(($this->import)(TWO_PAIRS_TEXTS));

    foreach (($this->comments)() as $index => $comment) {
        $stored = everywhere('mask_spans')->where('comment_id', $comment->id)->orderBy('original_start')->get();
        $reported = StubBridge::spansOf(TWO_PAIRS_TEXTS[$index]);

        expect($stored->map(fn (object $s): array => [$s->label, $s->original_end - $s->original_start])->all())
            ->toBe(array_map(fn (array $s): array => [$s['label'], $s['end'] - $s['start']], $reported));
    }

    // Values shorter and longer than their label, so the masked pair alone would not give these lengths.
    expect(everywhere('mask_spans')->where('label', 'EMAIL')->get()->map(fn (object $s): int => $s->original_end - $s->original_start)->sort()->values()->all())->toBe([5, 18]);
});

it('gives through the comment API span offsets that cut each placeholder out of the masked text', function () {
    ($this->mask)(($this->import)([TWO_PAIRS_TEXTS[0]]));

    $comment = ($this->comments)()[0];
    $response = call($this->editor->token, 'GET', "api/v1/workspaces/{$this->workspace}/comments/{$comment->id}")->assertOk();
    $masked = $response->json('data.masked_text');
    $spans = $response->json('data.spans');

    expect($masked)->toBe("Zoe\u{0308} \u{1F469}\u{200D}\u{1F469}\u{200D}\u{1F467} wrote: [PER], [EMAIL], call [PHONE]")
        ->and(array_map(fn (array $s): string => mb_substr($masked, $s['start'], $s['end'] - $s['start'], 'UTF-8'), $spans))->toBe(['[PER]', '[EMAIL]', '[PHONE]'])
        ->and(array_column($spans, 'label'))->toBe(['PER', 'EMAIL', 'PHONE']);
});

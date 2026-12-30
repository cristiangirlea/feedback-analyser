<?php

use App\Enums\Role;
use App\Jobs\MaskImportJob;
use App\Masking\Masker;
use App\Masking\MaskingClock;
use App\Masking\MaskingLease;
use App\Masking\MaskingProcessor;
use App\Masking\MaskOutcome;
use App\Masking\MaskRow;
use App\Masking\RowSubmissions;
use App\Masking\SentenceSplitter;
use App\Models\Comment;
use App\Models\ImportRow;
use App\Support\WorkspaceContext;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use PhpAiBridge\Client;
use PhpAiBridge\Transport;
use PhpAiBridge\TransportResponse;
use Tests\Support\FakeClock;
use Tests\Support\MemorySubmissions;
use Tests\Support\StubBridge;
use Tests\Support\StubTransport;

/*
 * The masking stage with the texts of several rows to a job, against the stub bridge in this
 * process: each row ends as it would with one text to a job, whatever its neighbours do.
 */

beforeEach(function () {
    // The client's limit: a test that counts texts to a job does not lean on the default. Each row here is three texts.
    config(['masking.texts_per_job' => 32]);
    // What the expectations below count on, whatever the environment says: every row of an import in one run, a fault
    // left pending rather than held, whole texts, the stub's labels, and a request that fits a run of a few seconds.
    config([
        'masking.batch_rows' => 100,
        'masking.retries' => 3,
        'masking.max_text_chars' => 8192,
        'masking.entities' => ['PER'],
        'masking.min_score' => 0.85,
        'masking.task_timeout_ms' => 20000,
        'ai_bridge.request_timeout_ms' => 2000,
    ]);
    // The importer's limits at their defaults, so every fixture row reaches the masking stage whatever the environment says.
    config([
        'imports.max_file_bytes' => 20 * 1024 * 1024,
        'imports.max_rows' => 100000,
        'imports.max_line_bytes' => 1024 * 1024,
        'imports.max_text_chars' => 20000,
        'imports.max_keys' => 200,
        'imports.batch_rows' => 500,
        'imports.failure_share' => 0.5,
        'imports.job_seconds' => 40,
    ]);
    $this->bridge = stubBridge($transport);
    $this->transport = $transport;
    // The texts of every submission, as the bridge was given them.
    $this->sent = new ArrayObject;
    $recorder = new class($transport, $this->sent) implements Transport
    {
        /** @param ArrayObject<int, list<string>> $sent */
        public function __construct(private readonly StubTransport $inner, private readonly ArrayObject $sent) {}

        public function send(string $method, string $url, #[SensitiveParameter] array $headers, ?string $body, int $timeoutMs): TransportResponse
        {
            if ($method === 'POST' && parse_url($url, PHP_URL_PATH) === '/v1/jobs') {
                $this->sent->append(json_decode((string) $body, true)['input']['texts'] ?? []);
            }

            return $this->inner->send($method, $url, $headers, $body, $timeoutMs);
        }
    };
    app()->instance(Client::class, new Client('http://bridge.invalid:8090', StubBridge::TOKEN, 2000, $recorder));

    // A workspace of its own for each import, so the same file can be imported twice and stored twice.
    $this->space = function (): object {
        $editor = actor(Role::Editor);

        return (object) ['editor' => $editor, 'id' => $editor->workspace->id, 'source' => sourceIn($editor->workspace)];
    };
    $this->main = ($this->space)();
    $this->csv = fn (array $rows): string => "ticket,comment,when,stars,lang,channel\n".implode("\n", array_map(
        fn (int $i, array|string $row): string => is_array($row)
            ? "{$row[0]},\"{$row[1]}\",2026-03-0".(($i % 9) + 1).",4,en,web{$i}"
            : "T-{$i},\"{$row}\",2026-03-0".(($i % 9) + 1).",4,en,web{$i}",
        array_keys($rows),
        $rows,
    ))."\n";
    $this->mapping = ['text' => 'comment', 'external_id' => 'ticket', 'date' => 'when', 'rating' => 'stars', 'language' => 'lang', 'labels' => ['channel']];
    $this->import = fn (array $rows, ?object $space = null): int => importFile(($space ?? $this->main)->editor, ($space ?? $this->main)->source, ($this->csv)($rows), $this->mapping);
    // The limits by the masking clock, so a test that puts in its own clock moves them with it.
    $this->run = fn (int $import, float $deadline = 50, ?object $space = null): array => app(WorkspaceContext::class)->run(($space ?? $this->main)->id, fn (): array => app(MaskingProcessor::class)->run($import, app(MaskingClock::class)->now() + 30, app(MaskingClock::class)->now() + $deadline));
    $this->column = fn (int $import, int $line): string => (string) everywhere('import_rows')->where('import_id', $import)->where('line_number', $line)->value('mask_jobs');
    $this->faults = fn (int $import): array => everywhere('import_rows')->where('import_id', $import)->orderBy('line_number')->pluck('mask_faults')->all();
    $this->masked = fn (int $import): array => array_map(
        fn (string $key): ?string => everywhere('comments')->where('dedup_key', $key)->value('masked_text'),
        everywhere('import_rows')->where('import_id', $import)->orderBy('line_number')->pluck('dedup_key', 'line_number')->all(),
    );
    // What a run stores, by line: the row's status, reason and faults, and its comment with every span; and the import's report.
    $this->result = function (int $import): array {
        $lines = [];

        foreach (everywhere('import_rows')->where('import_id', $import)->orderBy('line_number')->get() as $row) {
            $comment = everywhere('comments')->where('dedup_key', $row->dedup_key)->first(['id', 'masked_text', 'external_id', 'labels', 'commented_at', 'rating', 'language']);
            $spans = $comment === null ? [] : everywhere('mask_spans')->where('comment_id', $comment->id)->orderBy('original_start')->get()
                ->map(fn (object $s): array => [$s->original_start, $s->original_end, $s->masked_start, $s->masked_end, $s->label, $s->rule, $s->model_id === null ? null : DB::table('models')->where('id', $s->model_id)->value('name'), $s->score])->all();
            unset($comment->id);
            $lines[$row->line_number] = [$row->status, $row->reason, $row->mask_faults, (array) $comment, $spans];
        }

        return ['rows' => $lines, 'report' => (array) everywhere('imports')->where('id', $import)->first(['status', 'rows_read', 'rows_new', 'rows_duplicate', 'rows_rejected', 'report', 'mask_held_line'])];
    };
    // No key reaches the bridge twice, and no text is masked twice.
    $this->once = function (): void {
        $keys = $this->bridge->sentKeys();

        expect($keys)->not->toContain(null)
            ->and(array_unique($keys))->toBe($keys)
            ->and(array_unique(array_values($this->bridge->jobsPerText())))->toBe([1]);
    };
});

it('stores exactly what one text to a job stores, from fewer jobs of at most 32 texts and the character limit', function () {
    config(['masking.max_text_chars' => 400]);
    $this->bridge->byText(['XREFUSEX' => 'refuse', 'XFAILX' => 'failed']);
    $rows = [];

    foreach (range(0, 71) as $i) {
        $name = StubBridge::NAMES[$i % 3];
        // Short rows at the end, so a job fills to its count of texts before its characters.
        $rows[] = $i >= 48 ? "Hi {$i}" : match ($i % 6) {
            // Sentences, cut between them.
            1 => implode(' ', array_map(fn (int $n): string => "Sentence {$n} of row {$i}: {$name} wrote from mail{$i}@example.test.", range(1, 14))),
            // One sentence of words, cut at white space with a window round each cut.
            4 => trim(str_repeat("word{$i} ", 60))." call +44 20 7946 0{$i} {$name}",
            default => "Row {$i} from {$name}",
        };
    }

    // A grapheme longer than a piece, two rows the bridge fails, and two copies of one ticket.
    $rows[10] = 'e'.str_repeat("\u{0301}", 450);
    $rows[20] = 'Please XREFUSEX this one';
    $rows[33] = 'And XFAILX this one';
    $rows[41] = ['T-40', $rows[40]];
    $masked = function (int $perJob) use ($rows): array {
        config(['masking.texts_per_job' => $perJob]);
        $space = ($this->space)();
        $import = ($this->import)($rows, $space);
        // Another import stored line 52's key meanwhile: a copy.
        $key = everywhere('import_rows')->where('import_id', $import)->where('line_number', 52)->value('dedup_key');
        app(WorkspaceContext::class)->run($space->id, fn () => Comment::query()->create(['source_id' => $space->source->id, 'masked_text' => '[PER] stored before', 'dedup_key' => $key, 'labels' => '{}']));
        $made = $this->bridge->made();
        $this->sent->exchangeArray([]);

        expect(maskImport($space->id, $import))->toBe(MaskingProcessor::DONE);

        return [($this->result)($import), $this->bridge->made() - $made, $this->sent->getArrayCopy()];
    };

    [$alone, $aloneJobs, $aloneSent] = $masked(1);
    [$batched, $batchedJobs, $batchedSent] = $masked(32);
    $statuses = array_count_values(array_map(fn (array $line): string => $line[1] ?? $line[0], $alone['rows']));
    $sizes = array_map(count(...), $batchedSent);
    $characters = array_map(fn (array $texts): int => array_sum(array_map(fn (string $text): int => mb_strlen($text, 'UTF-8'), $texts)), $batchedSent);

    expect($batched)->toBe($alone)
        ->and($statuses)->toBe(['stored' => 67, 'mask_grapheme_too_long' => 1, 'mask_refused' => 1, 'mask_failed' => 1, 'duplicate' => 2])
        ->and($alone['report']['status'])->toBe('finished')
        // Long rows were cut into several pieces, and every text had a job of its own.
        ->and(max(array_map(fn (array $line): int => count($line[4]), $alone['rows'])))->toBeGreaterThan(5)
        ->and(array_unique(array_map(count(...), $aloneSent)))->toBe([1])
        ->and($batchedJobs)->toBeLessThan(intdiv($aloneJobs, 2))
        ->and(max($sizes))->toBe(32)
        ->and(max($characters))->toBeLessThanOrEqual(400);
});

it('stores the other rows of a job that fails for one row as they would be alone, and gives that row its own outcome', function (string $step, array $jobs) {
    // A fault leaves the row pending, not held, and all three rows go in one job.
    config(['masking.retries' => 3, 'masking.batch_rows' => 3, 'masking.texts_per_job' => 32]);
    $this->bridge->byText(['XBADX' => $step]);
    $rows = ['Ada Lovelace one', 'Grace Hopper XBADX two', 'Alan Turing three'];
    $import = ($this->import)($rows);

    ($this->run)($import);
    $sent = array_map(count(...), $this->sent->getArrayCopy());

    // The same row in an import of its own, with one text to a job.
    config(['masking.texts_per_job' => 1]);
    $space = ($this->space)();
    $alone = ($this->import)([1 => $rows[1]], $space);
    ($this->run)($alone, 50, $space);
    $outcome = fn (int $import, int $line): array => (array) everywhere('import_rows')->where('import_id', $import)->where('line_number', $line)->first(['status', 'reason', 'mask_faults']);

    expect($sent)->toBe($jobs)
        ->and(array_values(($this->masked)($import)))->toBe(['[PER] one', null, '[PER] three'])
        ->and(rowsOf($import)[2])->toBe(['stored', null])
        ->and(rowsOf($import)[4])->toBe(['stored', null])
        ->and($outcome($import, 3))->toBe($outcome($alone, 2))
        ->and($outcome($import, 3)['status'] === 'stored')->toBeFalse()
        ->and(importOf($this->main->editor, $import)->mask_held_line)->toBeNull();
    // Only the failed job's rows went again: every key once.
    $keys = $this->bridge->sentKeys();
    expect(array_unique($keys))->toBe($keys);
})->with([
    // The whole job fails: every row's texts go again, one to a job, and the bad row's first one ends it.
    'a refused text' => ['refuse', [9, 1, 1, 1, 1, 1, 1, 1]],
    'a failed task' => ['failed', [9, 1, 1, 1, 1, 1, 1, 1]],
    'a timeout' => ['timed_out', [9, 1, 1, 1, 1, 1, 1, 1]],
    'a crash' => ['crashed', [9, 1, 1, 1, 1, 1, 1, 1]],
    'too few results' => ['fewer_results', [9, 1, 1, 1, 1, 1, 1, 1]],
    // Only the bad row's slice is wrong: the others keep theirs, and only that row's text goes again.
    'an answer that does not mask' => ['unmasked_text', [9, 1]],
    'a span past its text' => ['bad_span_text', [9, 1]],
]);

it('gives no row an outcome when a job of several rows fails for a reason that stops the stage, and the rerun stores what one row at a time would', function (array $script, int $retries = 3) {
    config(['masking.retries' => $retries]);
    $this->bridge->script($script);
    $import = ($this->import)(['Ada Lovelace one', 'Grace Hopper two', 'ada@example.test three']);

    expect(($this->run)($import)[0])->toBe(MaskingProcessor::PAUSED)
        ->and(rowsOf($import))->toBe([2 => ['pending', null], 3 => ['pending', null], 4 => ['pending', null]])
        ->and(($this->faults)($import))->toBe([0, 0, 0])
        ->and(everywhere('comments')->count())->toBe(0)
        ->and(importOf($this->main->editor, $import)->mask_held_line)->toBeNull()
        ->and(array_unique(array_map(count(...), $this->sent->getArrayCopy())))->toBe([9]);

    $this->travel(301)->seconds();

    expect(($this->run)($import)[0])->toBe(MaskingProcessor::DONE)
        ->and(array_values(($this->masked)($import)))->toBe(['[PER] one', '[PER] two', '[EMAIL] three'])
        ->and(($this->faults)($import))->toBe([0, 0, 0]);
    $keys = $this->bridge->sentKeys();
    expect(array_unique($keys))->toBe($keys);
})->with([
    'a server error' => [['error']],
    'a bridge out of reach' => [['unreachable', 'unreachable'], 1],
    'a full bridge' => [['busy']],
    'a worker that never started' => [['start_failed']],
    'a cancelled job' => [['cancelled']],
]);

it('reads the job of several rows an earlier run saved, though one of its rows was stored elsewhere since, and sends none of its texts again', function () {
    $this->bridge->script(['slow']);
    $clock = new FakeClock;
    app()->instance(MaskingClock::class, $clock);
    // Forty seconds to the deadline, so a slow start still submits; once the bridge has the job, a second is left past the run's margin.
    $this->transport->afterFirstSubmission(fn () => $clock->advance(38));
    $import = ($this->import)(['Ada Lovelace one', 'Grace Hopper two', 'Alan Turing three']);

    // The run's time ends while the one job of all three rows is running.
    expect(($this->run)($import, 40)[0])->toBe(MaskingProcessor::MORE)
        ->and(rowsOf($import))->toBe([2 => ['pending', null], 3 => ['pending', null], 4 => ['pending', null]]);

    // Each row keeps the job, its three texts, where they sit among the job's nine.
    foreach ([2 => 0, 3 => 3, 4 => 6] as $line => $offset) {
        expect(($this->column)($import, $line))->toMatch("/\\A\\{0:[0-9a-f]{16}:[a-f0-9]{32}:3:{$offset}:9\\}\\z/");
    }

    // Another import stores the first row's key meanwhile, so the rerun holds two of the job's rows.
    $key = everywhere('import_rows')->where('import_id', $import)->where('line_number', 2)->value('dedup_key');
    app(WorkspaceContext::class)->run($this->main->id, fn () => Comment::query()->create(['source_id' => $this->main->source->id, 'masked_text' => '[PER] stored before', 'dedup_key' => $key, 'labels' => '{}']));
    $this->bridge->finishSlow();

    expect(($this->run)($import)[0])->toBe(MaskingProcessor::DONE)
        ->and(rowsOf($import))->toBe([2 => ['duplicate', null], 3 => ['stored', null], 4 => ['stored', null]])
        ->and(array_values(($this->masked)($import)))->toBe(['[PER] stored before', '[PER] two', '[PER] three'])
        ->and($this->bridge->submissions())->toBe(1);
    ($this->once)();
});

it('sends the rows of a saved job of several rows that failed again alone, with no other job of several rows first', function () {
    config(['masking.retries' => 0]);
    $this->bridge->byText(['XBADX' => 'failed']);
    // The status read does not get through: the run pauses with the job saved for all three rows.
    $this->transport->unreachableReads(1);
    $import = ($this->import)(['Ada Lovelace one', 'Grace Hopper XBADX two', 'Alan Turing three']);

    expect(($this->run)($import)[0])->toBe(MaskingProcessor::PAUSED)
        ->and(substr_count(($this->column)($import, 3), ':3:3:9'))->toBe(1);

    $this->travel(31)->seconds();

    expect(($this->run)($import)[0])->toBe(MaskingProcessor::DONE)
        ->and(rowsOf($import))->toBe([2 => ['stored', null], 3 => ['quarantined', 'mask_failed'], 4 => ['stored', null]])
        // The job of all three, then each text alone; the failed row's first text ends it.
        ->and(array_map(count(...), $this->sent->getArrayCopy()))->toBe([9, 1, 1, 1, 1, 1, 1, 1]);
});

it('reads the job of several rows again when the worker died before its answer was saved', function () {
    $import = ($this->import)(['Ada Lovelace one', 'Grace Hopper two', 'Alan Turing three']);
    $stop = true;
    $answers = 0;
    // The worker dies in the transaction that saves the answer, after the first row's answer is written and before the second's.
    ImportRow::updating(function (ImportRow $row) use (&$stop, &$answers): void {
        if ($stop && str_contains((string) $row->mask_jobs, ':done:') && ++$answers === 2) {
            throw new RuntimeException('stopped for the test');
        }
    });

    // The first row's answer went in the same transaction as the second's: it was undone with it.
    expect(fn () => ($this->run)($import))->toThrow(RuntimeException::class)
        ->and($answers)->toBe(2)
        ->and(array_map(fn (int $line): int => preg_match('/\A\{0:[0-9a-f]{16}:[a-f0-9]{32}:3:[036]:9\}\z/', ($this->column)($import, $line)), [2, 3, 4]))->toBe([1, 1, 1]);

    $stop = false;

    expect(($this->run)($import)[0])->toBe(MaskingProcessor::DONE)
        ->and(array_values(($this->masked)($import)))->toBe(['[PER] one', '[PER] two', '[PER] three'])
        ->and($this->bridge->submissions())->toBe(1);
    ($this->once)();
});

it('stores the rest of a job of several rows from their saved answers when the worker died between two rows\' writes', function () {
    $import = ($this->import)(['Ada Lovelace one', 'Grace Hopper two', 'Alan Turing three']);
    $comments = 0;
    // The worker dies while it stores the second row, after the first was stored.
    Comment::creating(function () use (&$comments): void {
        if (++$comments === 2) {
            throw new RuntimeException('stopped for the test');
        }
    });

    expect(fn () => ($this->run)($import))->toThrow(RuntimeException::class)
        ->and(rowsOf($import))->toBe([2 => ['stored', null], 3 => ['pending', null], 4 => ['pending', null]])
        ->and(substr_count(($this->column)($import, 3), ':done:'))->toBe(1)
        ->and(substr_count(($this->column)($import, 4), ':done:'))->toBe(1);

    // The rerun holds two rows where the job had three: both are rebuilt from their own checkpoints.
    expect(($this->run)($import)[0])->toBe(MaskingProcessor::DONE)
        ->and(array_values(($this->masked)($import)))->toBe(['[PER] one', '[PER] two', '[PER] three'])
        ->and($this->bridge->submissions())->toBe(1)
        ->and(array_map(fn (int $line): string => ($this->column)($import, $line), [2, 3, 4]))->toBe(['{}', '{}', '{}']);
    ($this->once)();
});

it('writes nothing for a run whose lease another run took while a job of several rows was with the bridge', function (string $step) {
    $this->bridge->script([$step]);
    $import = ($this->import)(['Ada Lovelace one', 'Grace Hopper two', 'Alan Turing three']);
    releaseMaskingLock($import);
    Bus::fake([MaskImportJob::class]);
    $other = null;
    $this->transport->afterFirstSubmission(function () use ($import, &$other): void {
        $this->travel(config('masking.job_timeout') + MaskingLease::MARGIN_SECONDS + 1)->seconds();
        $other = app(MaskingLease::class)->take($import);
    });

    expect(($this->run)($import))->toBe([MaskingProcessor::DONE, 0])
        ->and($other)->not->toBeNull()
        ->and(count($this->sent[0]))->toBe(9)
        ->and(rowsOf($import))->toBe([2 => ['pending', null], 3 => ['pending', null], 4 => ['pending', null]])
        ->and(($this->faults)($import))->toBe([0, 0, 0])
        ->and(array_map(fn (int $line): string => ($this->column)($import, $line), [2, 3, 4]))->toBe(['{}', '{}', '{}'])
        ->and(everywhere('comments')->count())->toBe(0)
        ->and(everywhere('imports')->where('id', $import)->value('mask_lease'))->toBe($other);
})->with([
    'an answer' => ['ok'],
    'a failure of one row' => ['refuse'],
]);

it('keeps what was answered when the run\'s time ends between two jobs, and sends only the texts still out', function (int $until, int $deadline) {
    // Four texts to a job: the second carries the end of one row and the start of the next.
    config(['masking.texts_per_job' => 4]);
    $clock = new FakeClock;
    app()->instance(MaskingClock::class, $clock);
    $this->transport->afterEachSubmission(fn (int $n) => $clock->advance($n === 2 ? 7 : 0));
    $import = ($this->import)(['Ada Lovelace one', 'Grace Hopper two', 'Alan Turing three']);
    $run = fn (): array => app(WorkspaceContext::class)->run($this->main->id, fn (): array => app(MaskingProcessor::class)->run($import, $clock->now() + $until, $clock->now() + $deadline));

    expect($run()[0])->toBe(MaskingProcessor::MORE)
        ->and(array_map(count(...), $this->sent->getArrayCopy()))->toBe([4, 4])
        ->and(rowsOf($import))->toBe([2 => ['stored', null], 3 => ['stored', null], 4 => ['pending', null]])
        // The third row's first two texts are answered and saved; its last was never sent.
        ->and(($this->column)($import, 4))->toContain('0:')->toContain(':done:2:');

    expect($run()[0])->toBe(MaskingProcessor::DONE)
        ->and(array_map(count(...), $this->sent->getArrayCopy()))->toBe([4, 4, 1])
        ->and(array_values(($this->masked)($import)))->toBe(['[PER] one', '[PER] two', '[PER] three']);
    ($this->once)();
})->with([
    // The second answer comes seven seconds in.
    'no new job after the time to start one' => [5, 40],
    'no job that could not end before the deadline' => [30, 9],
]);

it('reads the number of texts to a job between 1 and 32, and pauses for any other', function (mixed $perJob, ?int $largest) {
    config(['masking.texts_per_job' => $perJob]);
    $import = ($this->import)(array_map(fn (int $i): string => "Ada Lovelace {$i}", range(1, 12)));

    if ($largest === null) {
        $outcome = app(Masker::class)->mask('Ada Lovelace', [], 'fa-mask-1-abc', 'test-model-files', new MemorySubmissions, microtime(true) + 30);

        expect(($this->run)($import)[0])->toBe(MaskingProcessor::PAUSED)
            ->and($outcome->pauseReason)->toBe(MaskOutcome::BRIDGE_NOT_CONFIGURED)
            ->and($this->bridge->submissions())->toBe(0)
            ->and(array_unique(array_column(rowsOf($import), 0)))->toBe(['pending']);

        return;
    }

    expect(($this->run)($import)[0])->toBe(MaskingProcessor::DONE)
        ->and(max(array_map(count(...), $this->sent->getArrayCopy())))->toBe($largest)
        ->and(array_unique(array_column(rowsOf($import), 0)))->toBe(['stored']);
})->with([
    'none' => [0, null],
    'one' => [1, 1],
    'the client\'s limit' => [32, 32],
    'past the client\'s limit' => [33, null],
    'not a number' => ['10 texts', null],
]);

it('reads a setting that is not a number as none, and pauses', function () {
    $_SERVER['MASK_TEXTS_PER_JOB'] = $_ENV['MASK_TEXTS_PER_JOB'] = 'many';

    try {
        $kept = config('masking.model_manifest_dir');
        config(['masking' => require config_path('masking.php')]);
        config(['masking.model_manifest_dir' => $kept]);
    } finally {
        unset($_SERVER['MASK_TEXTS_PER_JOB'], $_ENV['MASK_TEXTS_PER_JOB']);
    }

    $import = ($this->import)(['Ada Lovelace one']);

    expect(config('masking.texts_per_job'))->toBe(0)
        ->and(($this->run)($import)[0])->toBe(MaskingProcessor::PAUSED)
        ->and($this->bridge->submissions())->toBe(0);
});

it('keeps a failed job\'s rows on one text to a job across runs, and never builds that job again', function () {
    // All three rows in the one first job, and a request that fits the nine seconds of a run.
    config(['masking.batch_rows' => 3, 'masking.texts_per_job' => 32, 'ai_bridge.request_timeout_ms' => 2000]);
    $clock = new FakeClock;
    app()->instance(MaskingClock::class, $clock);
    $this->bridge->byText(['XBADX' => 'failed']);
    // The failed job's answer comes six seconds in, and so does the second answer after it.
    $this->transport->afterEachSubmission(fn (int $n) => $clock->advance(in_array($n, [1, 3], true) ? 6 : 0));
    $import = ($this->import)(['Ada Lovelace one', 'Grace Hopper XBADX two', 'Alan Turing three']);
    $run = fn (float $deadline): array => app(WorkspaceContext::class)->run($this->main->id, fn (): array => app(MaskingProcessor::class)->run($import, $clock->now() + 30, $clock->now() + $deadline));
    $sizes = fn (): array => array_map(count(...), $this->sent->getArrayCopy());

    // Too little time is left for a text alone: the run ends, and each row keeps only that it goes alone.
    expect($run(9)[0])->toBe(MaskingProcessor::MORE)
        ->and($sizes())->toBe([9])
        ->and(rowsOf($import))->toBe([2 => ['pending', null], 3 => ['pending', null], 4 => ['pending', null]])
        ->and(array_map(fn (int $line): string => ($this->column)($import, $line), [2, 3, 4]))->toBe(['{alone}', '{alone}', '{alone}']);

    // The next run sends texts alone, and ends after two.
    expect($run(9)[0])->toBe(MaskingProcessor::MORE)
        ->and($sizes())->toBe([9, 1, 1])
        ->and(($this->column)($import, 2))->toStartWith('{alone,')->toContain(':done:1:');

    expect($run(50)[0])->toBe(MaskingProcessor::DONE)
        ->and($sizes())->toBe([9, 1, 1, 1, 1, 1, 1, 1])
        ->and(rowsOf($import))->toBe([2 => ['stored', null], 3 => ['quarantined', 'mask_failed'], 4 => ['stored', null]])
        ->and(array_values(($this->masked)($import)))->toBe(['[PER] one', null, '[PER] three']);
});

it('stores a row whose texts each pass alone but fail together exactly as one text to a job does', function () {
    // A job fails when it carries both the comment's marker and the id's.
    $this->bridge->byText(['XAX&XBX' => 'failed']);
    $rows = ['Ada Lovelace one', ['T-XBX', 'Grace Hopper XAX two'], 'Alan Turing three'];
    $result = function (int $perJob) use ($rows): array {
        config(['masking.texts_per_job' => $perJob]);
        $space = ($this->space)();
        $import = ($this->import)($rows, $space);
        $this->sent->exchangeArray([]);

        expect(maskImport($space->id, $import))->toBe(MaskingProcessor::DONE);

        return [($this->result)($import), array_map(count(...), $this->sent->getArrayCopy())];
    };

    [$alone] = $result(1);
    [$batched, $sizes] = $result(32);

    expect($batched)->toBe($alone)
        ->and(array_column($alone['rows'], 0))->toBe(['stored', 'stored', 'stored'])
        // The job of all three failed; then every text went alone, the two of the second row in jobs of their own.
        ->and($sizes)->toBe([9, 1, 1, 1, 1, 1, 1, 1, 1, 1]);
});

it('stores a row alone in its import whose texts each pass alone but fail together exactly as one text to a job does', function () {
    $this->bridge->byText(['XAX&XBX' => 'failed']);
    $rows = [['T-XBX', 'Grace Hopper XAX two']];
    $result = function (int $perJob) use ($rows): array {
        config(['masking.texts_per_job' => $perJob]);
        $space = ($this->space)();
        $import = ($this->import)($rows, $space);
        $this->sent->exchangeArray([]);

        expect(maskImport($space->id, $import))->toBe(MaskingProcessor::DONE);

        return [($this->result)($import), array_map(count(...), $this->sent->getArrayCopy())];
    };

    [$alone] = $result(1);
    [$batched, $sizes] = $result(32);

    expect($batched)->toBe($alone)
        ->and(array_column($alone['rows'], 0))->toBe(['stored'])
        // The row's one job failed; then each of its texts went alone.
        ->and($sizes)->toBe([3, 1, 1, 1]);
});

it('sends a row\'s texts still out alone from the moment one of the jobs that send its texts again fails, and stores what one text to a job does', function () {
    // The comment, five labels and the id: seven texts.
    $csv = "ticket,comment,a,b,c,d,e\nT-1,Ada Lovelace one,Grace Hopper,two,Alan Turing,three,four\n";
    $mapping = ['text' => 'comment', 'external_id' => 'ticket', 'labels' => ['a', 'b', 'c', 'd', 'e']];
    $result = function (int $perJob, int $renamed, array $script) use ($csv, $mapping): array {
        config(['masking.texts_per_job' => $perJob]);
        $this->bridge->reportModel(StubBridge::MODEL);
        $this->bridge->script($script);
        $space = ($this->space)();
        $import = importFile($space->editor, $space->source, $csv, $mapping);
        $this->sent->exchangeArray([]);
        // The job that carries the seventh text, and every one after it, answers under another model name.
        $this->transport->afterEachSubmission(function () use ($renamed): void {
            if (count($this->sent) === $renamed - 1) {
                $this->bridge->reportModel('stub-names-renamed');
            }
        });

        // One run: the fallback ends within it rather than in a later run after MORE.
        expect(($this->run)($import, 50, $space)[0])->toBe(MaskingProcessor::DONE);

        return [($this->result)($import), array_map(count(...), $this->sent->getArrayCopy())];
    };

    [$alone, $aloneSizes] = $result(1, 7, []);
    // The first of the jobs that send the six texts of the old name again times out.
    [$batched, $sizes] = $result(2, 4, ['ok', 'ok', 'ok', 'ok', 'timed_out']);
    $keys = $this->bridge->sentKeys();

    expect($batched)->toBe($alone)
        ->and(array_column($alone['rows'], 0))->toBe(['stored'])
        ->and(array_column($alone['rows'], 2))->toBe([0])
        ->and(array_unique(array_column(end($alone['rows'])[4], 6)))->toBe(['stub-names-renamed'])
        ->and($aloneSizes)->toBe(array_fill(0, 13, 1))
        // Four jobs, the first again of two texts, then each text still out alone.
        ->and($sizes)->toBe([2, 2, 2, 1, 2, 1, 1, 1, 1, 1, 1])
        ->and(array_unique($keys))->toBe($keys);
});

it('sends again in jobs of several texts a row\'s texts answered under an old model name, and stores what one text to a job does', function () {
    // The comment, five labels and the id: seven texts.
    $csv = "ticket,comment,a,b,c,d,e\nT-1,Ada Lovelace one,Grace Hopper,two,Alan Turing,three,four\n";
    $mapping = ['text' => 'comment', 'external_id' => 'ticket', 'labels' => ['a', 'b', 'c', 'd', 'e']];
    $result = function (int $perJob, int $renamed) use ($csv, $mapping): array {
        config(['masking.texts_per_job' => $perJob]);
        $this->bridge->reportModel(StubBridge::MODEL);
        $space = ($this->space)();
        $import = importFile($space->editor, $space->source, $csv, $mapping);
        $this->sent->exchangeArray([]);
        // The job that carries the seventh text, and every one after it, answers under another model name.
        $this->transport->afterEachSubmission(function () use ($renamed): void {
            if (count($this->sent) === $renamed - 1) {
                $this->bridge->reportModel('stub-names-renamed');
            }
        });

        expect(($this->run)($import, 50, $space)[0])->toBe(MaskingProcessor::DONE);

        return [($this->result)($import), array_map(count(...), $this->sent->getArrayCopy())];
    };

    [$alone, $aloneSizes] = $result(1, 7);
    [$batched, $sizes] = $result(2, 4);
    $keys = $this->bridge->sentKeys();

    expect($batched)->toBe($alone)
        ->and(array_column($alone['rows'], 0))->toBe(['stored'])
        ->and(array_unique(array_column(end($alone['rows'])[4], 6)))->toBe(['stub-names-renamed'])
        ->and($aloneSizes)->toBe(array_fill(0, 13, 1))
        // Three pairs and the seventh text under the first name; the fourth job answers under the new one, so the six
        // texts of the old name go again, and with every repair job answered they stay in pairs.
        ->and($sizes)->toBe([2, 2, 2, 1, 2, 2, 2])
        ->and(array_unique($keys))->toBe($keys);
});

it('keeps a repair pair that was answered when a later repair job fails, sends only the texts still out alone, and stores what one text to a job does', function () {
    // The comment, five labels and the id: seven texts.
    $csv = "ticket,comment,a,b,c,d,e\nT-1,Ada Lovelace one,Grace Hopper,two,Alan Turing,three,four\n";
    $mapping = ['text' => 'comment', 'external_id' => 'ticket', 'labels' => ['a', 'b', 'c', 'd', 'e']];
    $result = function (int $perJob, int $renamed, array $script) use ($csv, $mapping): array {
        config(['masking.texts_per_job' => $perJob]);
        $this->bridge->reportModel(StubBridge::MODEL);
        $this->bridge->script($script);
        $space = ($this->space)();
        $import = importFile($space->editor, $space->source, $csv, $mapping);
        $this->sent->exchangeArray([]);
        // The job that carries the seventh text, and every one after it, answers under another model name.
        $this->transport->afterEachSubmission(function () use ($renamed): void {
            if (count($this->sent) === $renamed - 1) {
                $this->bridge->reportModel('stub-names-renamed');
            }
        });

        expect(($this->run)($import, 50, $space)[0])->toBe(MaskingProcessor::DONE);

        return [($this->result)($import), array_map(count(...), $this->sent->getArrayCopy()), $this->sent->getArrayCopy()];
    };

    [$alone, $aloneSizes] = $result(1, 7, []);
    // The second of the jobs that send the six texts of the old name again times out; the first was answered.
    [$batched, $sizes, $sent] = $result(2, 4, ['ok', 'ok', 'ok', 'ok', 'ok', 'timed_out']);
    $keys = $this->bridge->sentKeys();

    expect($batched)->toBe($alone)
        ->and(array_column($alone['rows'], 0))->toBe(['stored'])
        ->and(array_column($alone['rows'], 2))->toBe([0])
        ->and(array_unique(array_column(end($alone['rows'])[4], 6)))->toBe(['stub-names-renamed'])
        ->and($aloneSizes)->toBe(array_fill(0, 13, 1))
        // Three pairs and the seventh text under the first name; the fourth job answers under the new one, so the six
        // texts of the old name go again in pairs. The first repair pair is answered, the second times out, and the four
        // texts still out (that pair's two and the third pair's two) go one to a job: the answered pair is not sent again.
        ->and($sizes)->toBe([2, 2, 2, 1, 2, 2, 1, 1, 1, 1])
        ->and(array_merge(...array_slice($sent, 6)))->toBe(array_merge($sent[5], $sent[2]))
        ->and(array_intersect(array_merge(...array_slice($sent, 6)), $sent[4]))->toBe([])
        ->and(array_unique($keys))->toBe($keys);
});

it('keeps an answered repair pair when the run ends right after the next repair job times out, sends only the texts still out alone in the next run, and stores what one text to a job does', function () {
    // The comment, five labels and the id: seven texts.
    $csv = "ticket,comment,a,b,c,d,e\nT-1,Ada Lovelace one,Grace Hopper,two,Alan Turing,three,four\n";
    $mapping = ['text' => 'comment', 'external_id' => 'ticket', 'labels' => ['a', 'b', 'c', 'd', 'e']];
    $clock = new FakeClock;
    app()->instance(MaskingClock::class, $clock);
    $result = function (int $perJob, int $renamed, array $script, ?int $stopAt) use ($csv, $mapping, $clock): array {
        config(['masking.texts_per_job' => $perJob]);
        $this->bridge->reportModel(StubBridge::MODEL);
        $this->bridge->script($script);
        $space = ($this->space)();
        $import = importFile($space->editor, $space->source, $csv, $mapping);
        $this->sent->exchangeArray([]);
        $deadline = 0.0;
        $this->transport->afterEachSubmission(function () use ($renamed, $stopAt, $clock, &$deadline): void {
            // The job that carries the seventh text, and every one after it, answers under another model name.
            if (count($this->sent) === $renamed - 1) {
                $this->bridge->reportModel('stub-names-renamed');
            }

            // A second and a half past the run's margin: this job's answer is read, and no request after it fits.
            if (count($this->sent) === $stopAt) {
                $clock->advance($deadline - 2.5 - $clock->now());
            }
        });
        $run = function () use ($space, $import, $clock, &$deadline): string {
            $deadline = $clock->now() + 50;

            return app(WorkspaceContext::class)->run($space->id, fn (): array => app(MaskingProcessor::class)->run($import, $deadline, $deadline))[0];
        };

        $outcomes = [$run()];
        $first = array_map(count(...), $this->sent->getArrayCopy());
        $column = ($this->column)($import, 2);

        if ($outcomes[0] === MaskingProcessor::MORE) {
            $outcomes[] = $run();
        }

        return [($this->result)($import), $outcomes, $first, $column, array_map(count(...), $this->sent->getArrayCopy()), $this->sent->getArrayCopy()];
    };

    [$alone, $aloneOutcomes, , , $aloneSizes] = $result(1, 7, [], null);
    // The second of the jobs that send the six texts of the old name again times out, and the run's time ends with it.
    [$batched, $outcomes, $first, $column, $sizes, $sent] = $result(2, 4, ['ok', 'ok', 'ok', 'ok', 'ok', 'timed_out'], 6);
    $keys = $this->bridge->sentKeys();

    expect($batched)->toBe($alone)
        ->and($aloneOutcomes)->toBe([MaskingProcessor::DONE])
        ->and($aloneSizes)->toBe(array_fill(0, 13, 1))
        ->and(array_column($alone['rows'], 0))->toBe(['stored'])
        ->and($outcomes)->toBe([MaskingProcessor::MORE, MaskingProcessor::DONE])
        // The first run ends with the timed-out pair: the row goes alone, and keeps the answered pair and the seventh text.
        ->and($first)->toBe([2, 2, 2, 1, 2, 2])
        ->and($column)->toStartWith('{alone,')
        ->and(substr_count($column, ':done:2:stub-names-renamed'))->toBe(1)
        ->and(substr_count($column, ':done:1:stub-names-renamed'))->toBe(1)
        // The next run sends the four texts still out one to a job, and not the answered pair.
        ->and($sizes)->toBe([2, 2, 2, 1, 2, 2, 1, 1, 1, 1])
        ->and(array_merge(...array_slice($sent, 6)))->toBe(array_merge($sent[5], $sent[2]))
        ->and(array_intersect(array_merge(...array_slice($sent, 6)), $sent[4]))->toBe([])
        ->and(array_unique($keys))->toBe($keys);
});

it('writes a row that needs no bridge once its earlier rows have their outcomes, before the next job, so a pause leaves it as one text to a job does', function (string $status, string $counter) {
    // The first row fills a job, and the last row's job gets a server error that pauses the run.
    config(['masking.retries' => 3]);
    $this->bridge->byText(['XDOWNX' => 'error']);
    // The second row's comment is the longest: a lower limit of the reader leaves only that line unread.
    $rows = ['Ada Lovelace one', 'Grace Hopper two, with a comment longer than the others', 'Alan Turing XDOWNX three'];
    $paused = function (int $perJob) use ($rows, $status): array {
        config(['masking.texts_per_job' => $perJob, 'imports.max_text_chars' => 20000]);
        $space = ($this->space)();
        $import = ($this->import)($rows, $space);

        if ($status === 'duplicate') {
            // Another import stored the second row's key meanwhile: a copy, which needs no bridge.
            $key = everywhere('import_rows')->where('import_id', $import)->where('line_number', 3)->value('dedup_key');
            app(WorkspaceContext::class)->run($space->id, fn () => Comment::query()->create(['source_id' => $space->source->id, 'masked_text' => '[PER] stored before', 'dedup_key' => $key, 'labels' => '{}']));
        } else {
            config(['imports.max_text_chars' => 40]);
        }

        $this->sent->exchangeArray([]);
        // The second row and the import's counters as each job is sent.
        $seen = [];
        $this->transport->afterEachSubmission(function () use ($import, &$seen): void {
            $seen[] = [
                everywhere('import_rows')->where('import_id', $import)->where('line_number', 3)->value('status'),
                (array) everywhere('imports')->where('id', $import)->first(['rows_duplicate', 'rows_rejected']),
            ];
        });

        expect(($this->run)($import, 50, $space)[0])->toBe(MaskingProcessor::PAUSED);

        return [($this->result)($import), array_map(count(...), $this->sent->getArrayCopy()), $seen];
    };

    [$alone] = $paused(1);
    [$batched, $sizes, $seen] = $paused(3);
    $counts = fn (int $count): array => ['rows_duplicate' => $counter === 'rows_duplicate' ? $count : 0, 'rows_rejected' => $counter === 'rows_rejected' ? $count : 0];

    expect($batched)->toBe($alone)
        ->and(array_column($alone['rows'], 0))->toBe(['stored', $status, 'pending'])
        ->and($alone['report'][$counter])->toBe(1)
        ->and($sizes)->toBe([3, 3])
        // Not yet at the first row's job; written, counted, when the last row's job is sent.
        ->and($seen)->toBe([['pending', $counts(0)], [$status, $counts(1)]]);
})->with([
    'a copy of a stored comment' => ['duplicate', 'rows_duplicate'],
    'a line the upload no longer reads' => ['quarantined', 'rows_rejected'],
]);

it('charges a row whose own job timed out before a later job can stop the run, and sends none of its other texts', function () {
    // Two texts to a job: the first row's comment and label go together, then its comment alone, and its id would open the next job.
    // One timeout leaves the row pending, counted, rather than held.
    config(['masking.texts_per_job' => 2, 'masking.retries' => 3]);
    $this->bridge->byText(['XSLOWX' => 'timed_out', 'XDOWNX' => 'error']);
    $import = ($this->import)([['T-ONE', 'Ada Lovelace XSLOWX one'], 'Grace Hopper XDOWNX two']);

    expect(($this->run)($import)[0])->toBe(MaskingProcessor::PAUSED)
        ->and(($this->faults)($import))->toBe([1, 0])
        ->and(rowsOf($import))->toBe([2 => ['pending', null], 3 => ['pending', null]])
        ->and(array_map(count(...), $this->sent->getArrayCopy()))->toBe([2, 1, 2])
        ->and(array_merge(...$this->sent->getArrayCopy()))->not->toContain('T-ONE');
});

it('leaves a copy after the row that holds the import pending, with the report one text to a job gives at the hold', function () {
    config(['masking.retries' => 0]);
    $this->bridge->byText(['XSLOWX' => 'timed_out']);
    $rows = ['Ada Lovelace one', 'Grace Hopper XSLOWX two', 'Alan Turing three'];
    $held = function (int $perJob) use ($rows): array {
        config(['masking.texts_per_job' => $perJob]);
        $space = ($this->space)();
        $import = ($this->import)($rows, $space);
        // Another import stored the last row's key meanwhile: a copy, after the row that holds the import.
        $key = everywhere('import_rows')->where('import_id', $import)->where('line_number', 4)->value('dedup_key');
        app(WorkspaceContext::class)->run($space->id, fn () => Comment::query()->create(['source_id' => $space->source->id, 'masked_text' => '[PER] stored before', 'dedup_key' => $key, 'labels' => '{}']));

        expect(($this->run)($import, 50, $space)[0])->toBe(MaskingProcessor::DONE);

        return ($this->result)($import);
    };

    $alone = $held(1);
    $batched = $held(32);

    expect($batched)->toBe($alone)
        ->and($alone['report']['mask_held_line'])->toBe(3)
        ->and(array_column($alone['rows'], 0))->toBe(['stored', 'pending', 'pending'])
        ->and($alone['report']['rows_duplicate'])->toBe(0);
});

it('refuses in the column a checkpoint element that is not one record, or a slice that cannot be', function (string $element) {
    $import = ($this->import)(['Ada Lovelace one']);
    $job = '0:'.str_repeat('a', 16).':'.str_repeat('b', 32);
    $write = fn (string $saved) => DB::transaction(fn () => app(WorkspaceContext::class)->run($this->main->id, fn () => ImportRow::query()->where('import_id', $import)->update(['mask_jobs' => $saved])));

    $write("{alone,{$job}:3:6:9,{$job}:1:31:32}");

    expect(($this->column)($import, 2))->toBe("{alone,{$job}:3:6:9,{$job}:1:31:32}")
        ->and(fn () => $write('{'.str_replace('JOB', $job, $element).'}'))->toThrow(QueryException::class, 'import_rows_mask_jobs_check');
})->with([
    'two records in one element' => ['"JOB:3:0:9,JOB:3:3:9"'],
    'a slice past its job' => ['JOB:3:8:9'],
    'no texts' => ['JOB:0:0:9'],
    'a job of no texts' => ['JOB:1:0:0'],
    'a job past the client\'s limit' => ['JOB:1:0:33'],
    'a number past an int' => ['JOB:3:0:99999999999999999999'],
    'an answer of no texts' => ['0:'.str_repeat('c', 16).':done:0:stub-model'],
    'a missing element' => ['NULL'],
    'another word' => ['alone2'],
]);

it('sends again the texts of saved entries of one job that disagree, and stores what one text to a job does', function (string $from, string $to) {
    $this->bridge->script(['slow']);
    $clock = new FakeClock;
    app()->instance(MaskingClock::class, $clock);
    // Forty seconds to the deadline, so a slow start still submits; once the bridge has the job, a second is left past the run's margin.
    $this->transport->afterFirstSubmission(fn () => $clock->advance(38));
    $import = ($this->import)(['Ada Lovelace one', 'Grace Hopper two', 'Alan Turing three']);

    expect(($this->run)($import, 40)[0])->toBe(MaskingProcessor::MORE);

    $saved = str_replace($from, $to, ($this->column)($import, 3));
    app(WorkspaceContext::class)->run($this->main->id, fn () => ImportRow::query()->where('import_id', $import)->where('line_number', 3)->update(['mask_jobs' => $saved]));
    $this->bridge->finishSlow();

    expect(($this->column)($import, 3))->toContain($to)
        ->and(($this->run)($import)[0])->toBe(MaskingProcessor::DONE)
        ->and(array_values(($this->masked)($import)))->toBe(['[PER] one', '[PER] two', '[PER] three'])
        // The saved job is never read: all three rows' texts go in a new one.
        ->and(array_map(count(...), $this->sent->getArrayCopy()))->toBe([9, 9]);
})->with([
    'a total of its own' => [':3:3:9', ':3:3:6'],
    'overlapping slices' => [':3:3:9', ':3:0:9'],
]);

it('sends again a saved answer with one span outside the bridge\'s ranges, and keeps the other rows\' answers', function () {
    $import = ($this->import)(['Ada Lovelace one', 'Grace Hopper two', 'Alan Turing three']);
    $comments = 0;
    // The worker dies while it stores the second row: the second and third rows keep their answers.
    Comment::creating(function () use (&$comments): void {
        if (++$comments === 2) {
            throw new RuntimeException('stopped for the test');
        }
    });

    expect(fn () => ($this->run)($import))->toThrow(RuntimeException::class);

    // A score past 1 in one record of the second row's answer.
    $saved = ($this->column)($import, 3);
    app(WorkspaceContext::class)->run($this->main->id, fn () => ImportRow::query()->where('import_id', $import)->where('line_number', 3)->update(['mask_jobs' => str_replace(':model:PER:0.97', ':model:PER:9.7', $saved)]));

    expect(($this->column)($import, 3))->toContain(':9.7')
        ->and(($this->run)($import)[0])->toBe(MaskingProcessor::DONE)
        ->and(array_values(($this->masked)($import)))->toBe(['[PER] one', '[PER] two', '[PER] three'])
        ->and((float) everywhere('mask_spans')->get()->max('score'))->toBeLessThanOrEqual(1.0)
        // Only the second row's texts went again.
        ->and(array_map(count(...), $this->sent->getArrayCopy()))->toBe([9, 3]);
});

it('leaves out whole a saved segment with a record it cannot read, and every segment for a record of none', function (string $bad, array $kept) {
    $a = '0:'.str_repeat('a', 16);
    $b = '3:'.str_repeat('b', 16);
    $saved = new RowSubmissions(fn (Closure $change): mixed => null, "{{$a}:0:0:4:PER:model:PER:0.97,{$bad},{$a}:done:1:stub-model,{$b}:done:1:stub-model}");

    expect(array_keys($saved->saved()))->toBe(array_map(fn (string $name): string => ['a' => $a, 'b' => $b][$name], $kept));
})->with([
    'a span of the segment that does not read' => ['0:'.str_repeat('a', 16).':0:5:9:per:model:PER:0.97', ['b']],
    'a record that names no segment' => ['Ada Lovelace', []],
]);

it('reads the graphemes of a comment of one sentence near the importer\'s limit once, though a small piece limit cuts it into many windows, so a text twice as long costs twice the reading', function () {
    config(['masking.max_text_chars' => 256]);
    $splitters = [];
    app()->bind(SentenceSplitter::class, function ($app, array $parameters) use (&$splitters): SentenceSplitter {
        return $splitters[] = new SentenceSplitter($parameters['limit']);
    });
    // One sentence of words with the name at its end: half the importer's limit, and 19,992 characters.
    $long = fn (int $i, int $chars): string => substr(str_repeat("word{$i} ", 4000), 0, $chars - 12).'Ada Lovelace';
    $texts = [$long(1, 9996), $long(2, 19992)];
    $import = ($this->import)($texts);
    $outcome = ($this->run)($import)[0];
    // The boundaries each splitter read: one per grapheme and one at the end, for each reading of its text.
    $read = array_map(fn (SentenceSplitter $splitter, string $text): int => $splitter->scans() * (mb_strlen($text, 'UTF-8') + 1), $splitters, $texts);

    expect($outcome)->toBe(MaskingProcessor::DONE)
        ->and(array_map(fn (string $text): int => mb_strlen($text, 'UTF-8'), $texts))->toBe([9996, 19992])
        ->and(rowsOf($import))->toBe([2 => ['stored', null], 3 => ['stored', null]])
        ->and(array_map(fn (string $masked): string => substr($masked, -6), array_values(($this->masked)($import))))->toBe([' [PER]', ' [PER]'])
        // About forty and eighty pieces and a window round each cut, beside the two extras, for each row.
        ->and(count(array_merge(...$this->sent->getArrayCopy())))->toBeGreaterThan(220)
        // One splitter to a row, and each read its comment's graphemes once.
        ->and(array_map(fn (SentenceSplitter $splitter): int => $splitter->scans(), $splitters))->toBe([1, 1])
        // Twice the text, about twice the reading, though it has twice the windows.
        ->and($read[1] / $read[0])->toBeGreaterThan(1.9)->toBeLessThan(2.1);
});

it('holds no segments of a settled row, and restores nothing from what it no longer holds', function () {
    $a = '0:'.str_repeat('a', 16);
    $writes = 0;
    $saved = new RowSubmissions(function (Closure $change) use (&$writes): mixed {
        $writes++;

        return null;
    }, "{{$a}:0:0:4:PER:model:PER:0.97,{$a}:done:1:stub-model}");
    $before = array_keys($saved->saved());
    $saved->settled();

    expect($before)->toBe([$a])
        ->and(fn () => $saved->saved())->toThrow(LogicException::class)
        // The column is the record a later run reads: settling a row writes nothing to it.
        ->and($writes)->toBe(0);
});

// Room for one row's texts, answers and outcome at a time, and for the job being answered; far less than a batch's.
const MASK_BATCH_PEAK_BYTES = 16 * 1024 * 1024;

it('lets go of each row\'s texts and answers once its outcome is written, so a full batch of the longest comments dense with spans stays small', function () {
    config(['masking.batch_rows' => 100, 'masking.texts_per_job' => 32, 'masking.max_text_chars' => 8192]);
    // The stub's own client: the recorder of this file keeps every text sent, which is not the Masker's.
    app()->instance(Client::class, new Client('http://bridge.invalid:8090', StubBridge::TOKEN, 2000, $this->transport));
    // Pending rows of an import, whose columns take each row's submissions as a run writes them.
    $import = ($this->import)(array_map(fn (int $i): string => "Row {$i}", range(1, config('masking.batch_rows'))));
    $ids = everywhere('import_rows')->where('import_id', $import)->orderBy('line_number')->pluck('id')->all();
    $rows = [];

    foreach ($ids as $index => $id) {
        $i = $index + 1;
        // The importer's longest comment, a name or an address every few words.
        $text = mb_substr(str_repeat("Ada Lovelace met Grace Hopper at mail{$i}@example.test and Alan Turing. ", 300), 0, config('imports.max_text_chars'), 'UTF-8');
        $onRow = fn (Closure $change): mixed => app(WorkspaceContext::class)->run($this->main->id, fn (): mixed => DB::transaction(fn (): mixed => $change(ImportRow::query()->lockForUpdate()->findOrFail($id))));
        $saved = (string) everywhere('import_rows')->where('id', $id)->value('mask_jobs');
        $rows[] = new MaskRow($text, ['external_id' => "T-{$i}"], "fa-mask-{$i}-abc", 'test-model-files', new RowSubmissions($onRow, $saved));
    }

    $length = mb_strlen($rows[99]->text, 'UTF-8');
    $masker = app(Masker::class);
    $kinds = [];
    $spans = 0;
    $limit = (string) ini_get('memory_limit');
    gc_collect_cycles();

    try {
        // Room for a Masker or submissions that keep every row, so they fail the bound below rather than ending the run.
        ini_set('memory_limit', '1024M');
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $stop = $masker->maskRows($rows, PHP_FLOAT_MAX, microtime(true) + 600, function (int $index, MaskOutcome $outcome) use (&$kinds, &$spans): bool {
            $kinds[] = $outcome->kind;
            $spans += count($outcome->spans);
            // The bridge's own record of the jobs answered so far is not the Masker's either.
            $this->bridge->forget();

            return true;
        });
        $added = memory_get_peak_usage() - $before;
    } finally {
        // What the test and the run hold goes back to the system first: the limit cannot be set below what PHP still holds.
        $rows = $masker = null;
        gc_mem_caches();

        if (ini_set('memory_limit', $limit) === false) {
            throw new RuntimeException("The memory limit stays raised: {$limit} was refused.");
        }
    }

    expect($stop)->toBeNull()
        ->and(array_count_values($kinds))->toBe([MaskOutcome::MASKED => 100])
        ->and($length)->toBe(20000)
        // Four spans to a sentence of 71 characters, in every row.
        ->and($spans)->toBeGreaterThan(100 * 1100)
        // Every row's answers went to its column, where a later run reads them.
        ->and(everywhere('import_rows')->where('import_id', $import)->where('mask_jobs', 'like', '%:done:%')->count())->toBe(100)
        ->and($added)->toBeLessThan(MASK_BATCH_PEAK_BYTES)
        ->and(ini_get('memory_limit'))->toBe($limit);
});

it('plans only the next job, reading its texts and one past it, and sends the same jobs as planning them all would', function () {
    config(['masking.batch_rows' => 100, 'masking.texts_per_job' => 32, 'masking.max_text_chars' => 400]);
    $rows = [];

    foreach (range(1, 100) as $i) {
        // Sentences of different lengths, so jobs end on the character limit and on the count of texts.
        $text = $i % 3 === 0 ? "Row {$i} from Ada Lovelace." : implode(' ', array_map(fn (int $n): string => "Sentence {$n} of row {$i} by Grace Hopper.".str_repeat(' And more', $n % 4), range(1, 24)));
        $rows[] = new MaskRow($text, ['external_id' => "T-{$i}"], "fa-mask-{$i}-abc", 'test-model-files', new MemorySubmissions);
    }

    $masker = app(Masker::class);
    $kinds = [];
    $stop = $masker->maskRows($rows, PHP_FLOAT_MAX, microtime(true) + 600, function (int $index, MaskOutcome $outcome) use (&$kinds): bool {
        $kinds[] = $outcome->kind;

        return true;
    });
    $sent = $this->sent->getArrayCopy();
    $texts = array_merge(...$sent);
    $length = fn (array $job): int => array_sum(array_map(fn (string $text): int => mb_strlen($text, 'UTF-8'), $job));
    $greedy = true;

    // Each job is as full as the order allows: the next job's first text would not have fitted in it.
    foreach (array_slice($sent, 0, -1) as $index => $job) {
        $greedy = $greedy && $length($job) <= 400 && count($job) <= 32
            && (count($job) === 32 || $length($job) + mb_strlen($sent[$index + 1][0], 'UTF-8') > 400);
    }

    // The jobs the design gives: every row's pieces and then its extra, in row order, packed greedily to 400 characters and 32 texts.
    $ordered = [];

    foreach ($rows as $index => $row) {
        $ordered = [...$ordered, ...array_column((new SentenceSplitter(400))->split($row->text), 1), 'T-'.($index + 1)];
    }

    $expected = [[]];

    foreach ($ordered as $text) {
        $last = count($expected) - 1;

        if ($expected[$last] !== [] && ($length($expected[$last]) + mb_strlen($text, 'UTF-8') > 400 || count($expected[$last]) >= 32)) {
            $expected[] = [];
            $last++;
        }

        $expected[$last][] = $text;
    }

    expect($stop)->toBeNull()
        ->and(array_count_values($kinds))->toBe([MaskOutcome::MASKED => 100])
        ->and(count($sent))->toBeGreaterThan(150)
        ->and($greedy)->toBeTrue()
        // Every text of a job, and for every job but the last the one after it that did not fit, read once; planning them all reads thousands of times more.
        ->and($masker->planned)->toBe(count($texts) + count($sent) - 1)
        // Each text sent once, and for every job but the last the one after it that did not fit; neither a list built whole nor one built again per job gives this.
        ->and($masker->handed)->toBe(count($texts) + count($sent) - 1)
        // The same jobs in the same order, the last included.
        ->and($sent)->toBe($expected);
});

/**
 * The rows masked in one run, against the stub bridge: what stopped it, each row's index and kind of outcome, and the Masker.
 *
 * @param  list<array{string, array<string, string>}>  $rows  each row's comment and extras
 * @return array{MaskOutcome|null, array<int, string>, Masker}
 */
function maskedInOneRun(array $rows): array
{
    $masker = app(Masker::class);
    $kinds = [];
    $stop = $masker->maskRows(array_map(
        fn (int $i, array $row): MaskRow => new MaskRow($row[0], $row[1], "fa-mask-{$i}-abc", 'test-model-files', new MemorySubmissions),
        array_keys($rows),
        $rows,
    ), PHP_FLOAT_MAX, microtime(true) + 600, function (int $index, MaskOutcome $outcome) use (&$kinds): bool {
        $kinds[$index] = $outcome->kind;

        return true;
    });

    return [$stop, $kinds, $masker];
}

it('starts a new job at the text past the count a job takes, however short the texts', function () {
    $letters = [...range('A', 'Z'), ...range('a', 'g')];
    [$stop, $kinds, $masker] = maskedInOneRun(array_map(fn (string $letter): array => [$letter, []], $letters));
    $sent = $this->sent->getArrayCopy();

    expect($stop)->toBeNull()
        ->and($kinds)->toBe(array_fill(0, 33, MaskOutcome::MASKED))
        // Thirty-two texts of one character each, far below the character limit; the thirty-third goes on.
        ->and($sent)->toBe([array_slice($letters, 0, 32), ['g']])
        ->and($masker->handed)->toBe(33 + 2 - 1);
});

it('sends a window one character past the limit alone, and groups the texts before and after it as any others', function () {
    config(['masking.max_text_chars' => 511]);
    // One sentence of 856 characters: cut after its white space at 256 and after the limit at 767, so the first window is 2 x 256 characters.
    $long = str_repeat('a', 255).' '.str_repeat('b', 600);
    [$stop, $kinds, $masker] = maskedInOneRun([['Before.', ['external_id' => 'T-1']], [$long, ['external_id' => 'T-2']], ['After.', ['external_id' => 'T-3']]]);
    $sent = $this->sent->getArrayCopy();

    expect($stop)->toBeNull()
        ->and($kinds)->toBe(array_fill(0, 3, MaskOutcome::MASKED))
        ->and($sent)->toBe([
            ['Before.', 'T-1', str_repeat('a', 255).' '],
            // The window around the first cut, alone.
            [str_repeat('a', 255).' '.str_repeat('b', 256)],
            // The second piece, at the limit: the window after it does not fit beside it.
            [str_repeat('b', 511)],
            // The window around the second cut, the last piece, and the texts of the next row.
            [str_repeat('b', 345), str_repeat('b', 89), 'T-2', 'After.', 'T-3'],
        ])
        ->and(mb_strlen($sent[1][0], 'UTF-8'))->toBe(511 + 1)
        ->and($masker->handed)->toBe(10 + 4 - 1);
});

it('sends nothing of a row of white space alone, and the next row\'s texts follow on in the same job', function () {
    [$stop, $kinds, $masker] = maskedInOneRun([['First.', ['external_id' => 'T-1']], [" \t\n ", []], ['Third.', ['external_id' => 'T-3']]]);
    $sent = $this->sent->getArrayCopy();

    expect($stop)->toBeNull()
        ->and($kinds)->toBe(array_fill(0, 3, MaskOutcome::MASKED))
        ->and($sent)->toBe([['First.', 'T-1', 'Third.', 'T-3']])
        ->and($masker->handed)->toBe(4 + 1 - 1);
});

<?php

use App\Enums\Role;
use App\Jobs\MaskImportJob;
use App\Masking\Masker;
use App\Masking\MaskingClock;
use App\Masking\MaskingLease;
use App\Masking\MaskingProcessor;
use App\Masking\MaskOutcome;
use App\Models\Comment;
use App\Models\ImportRow;
use App\Support\WorkspaceContext;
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
    $this->run = fn (int $import, float $deadline = 50, ?object $space = null): array => app(WorkspaceContext::class)->run(($space ?? $this->main)->id, fn (): array => app(MaskingProcessor::class)->run($import, microtime(true) + 30, microtime(true) + $deadline));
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

it('stores the other rows of a job that fails for one row as they would be alone, and gives that row its own outcome', function (string $step) {
    $this->bridge->byText(['XBADX' => $step]);
    $rows = ['Ada Lovelace one', 'Grace Hopper XBADX two', 'Alan Turing three'];
    $import = ($this->import)($rows);

    ($this->run)($import);

    // The same row in an import of its own, so every job it has is its own.
    $space = ($this->space)();
    $alone = ($this->import)([1 => $rows[1]], $space);
    ($this->run)($alone, 50, $space);
    $outcome = fn (int $import, int $line): array => (array) everywhere('import_rows')->where('import_id', $import)->where('line_number', $line)->first(['status', 'reason', 'mask_faults']);

    expect(count($this->sent[0]))->toBe(9)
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
    'a refused text' => ['refuse'],
    'a failed task' => ['failed'],
    'a timeout' => ['timed_out'],
    'a crash' => ['crashed'],
    'too few results' => ['fewer_results'],
    'an answer that does not mask' => ['unmasked'],
    'a span past its text' => ['bad_span'],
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
    $import = ($this->import)(['Ada Lovelace one', 'Grace Hopper two', 'Alan Turing three']);

    // The run's time ends while the one job of all three rows is running.
    expect(($this->run)($import, 3.6)[0])->toBe(MaskingProcessor::MORE)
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
        // The job of all three, then one of each row alone.
        ->and(array_map(count(...), $this->sent->getArrayCopy()))->toBe([9, 3, 3, 3]);
});

it('reads the job of several rows again when the worker died before its answer was saved', function () {
    $import = ($this->import)(['Ada Lovelace one', 'Grace Hopper two', 'Alan Turing three']);
    $stop = true;
    // The worker dies in the transaction that saves the answer, after the job was saved for all three rows.
    ImportRow::updating(function (ImportRow $row) use (&$stop): void {
        if ($stop && str_contains((string) $row->mask_jobs, ':done:')) {
            throw new RuntimeException('stopped for the test');
        }
    });

    expect(fn () => ($this->run)($import))->toThrow(RuntimeException::class)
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

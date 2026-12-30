<?php

use App\Enums\Role;
use App\Jobs\EmbedWorkspaceJob;
use App\Jobs\MaskImportJob;
use App\Masking\MaskingProcessor;
use App\Models\Comment;
use App\Models\Segment;
use App\Segmentation\Segmenter;
use App\Support\WorkspaceContext;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Testing\Fakes\BusFake;

/*
 * Where segments are stored: by the masking stage with each comment, in its transaction, and by
 * `segments:backfill` for comments stored before that. The segmenter's own rules are in
 * tests/Unit/SegmenterTest.php; here a stored segment must be exactly what it gives.
 */

beforeEach(function () {
    // The isolation test's second run: before any write, since the policies cannot change under this test's open transaction.
    if ($this->providedData() === [true]) {
        withoutDatabasePolicies(['workspaces', 'comments', 'segments']);
    }

    // Set here, so a different setting in the environment cannot change what is expected.
    // The batch settings too: the tests below count on an import's rows going to the bridge in one job.
    config([
        'segments.clauses' => true, 'segments.default_language' => 'en',
        'masking.texts_per_job' => 32, 'masking.batch_rows' => 100, 'masking.max_text_chars' => 8192,
    ]);
    $this->editor = actor(Role::Editor);
    $this->workspace = $this->editor->workspace->id;
    $this->source = sourceIn($this->editor->workspace);
    $this->bridge = stubBridge($transport);
    $this->transport = $transport;
    $this->import = fn (string $csv): int => importFile($this->editor, $this->source, $csv, ['text' => 'comment', 'language' => 'lang']);
    $this->run = fn (int $import, bool $last = false): array => app(WorkspaceContext::class)->run($this->workspace, fn (): array => app(MaskingProcessor::class)->run($import, microtime(true) + 30, microtime(true) + 50, $last));
    // Each comment's stored segments, as [ordinal, start, end, text], by comment id.
    $this->stored = fn (): array => everywhere('segments')->orderBy('comment_id')->orderBy('ordinal')->get()
        ->groupBy('comment_id')
        ->map(fn ($rows): array => $rows->map(fn (object $row): array => [$row->ordinal, $row->start_offset, $row->end_offset, $row->masked_text])->all())
        ->all();
    $this->expected = fn (string $text, ?string $language): array => array_map(
        fn ($segment): array => [$segment->ordinal, $segment->start, $segment->end, $segment->text],
        app(Segmenter::class)->segment($text, $language),
    );
    $this->backfill = function (int $workspace, array $options = []): array {
        $code = Artisan::call('segments:backfill', ['--workspace' => $workspace] + $options);

        return [$code, Artisan::output()];
    };
});

it('stores with each comment of an import the segmenter\'s segments of its masked text in its language, offsets included, which joined are the text', function () {
    // An English comment is cut at clauses; "xx" has no rule file, so its comment is cut at sentences only; no language takes the default.
    $text = 'Ada Lovelace wrote, but the parcel was late; support was kind. Grace Hopper agreed – the box was crushed.';
    $import = ($this->import)("comment,lang\n\"{$text}\",en\n\"{$text}\",xx\n\"Prices went up, however the service stayed good.\",\n");

    expect(maskImport($this->workspace, $import))->toBe(MaskingProcessor::DONE);

    $comments = everywhere('comments')->orderBy('id')->get();
    $stored = ($this->stored)();

    // The three comments went to the bridge in one job, so each row's segments come from the shared job's answer.
    expect($this->bridge->submissions())->toBe(1)
        ->and($this->bridge->made())->toBe(1)
        ->and(array_sum($this->bridge->jobsPerText()))->toBe(3)
        ->and($comments)->toHaveCount(3)
        ->and($comments->pluck('language')->all())->toBe(['en', 'xx', null])
        ->and(count($stored[$comments[0]->id]))->toBeGreaterThan(count($stored[$comments[1]->id]));

    foreach ($comments as $comment) {
        expect($stored[$comment->id])->toBe(($this->expected)($comment->masked_text, $comment->language))
            ->and(implode('', array_column($stored[$comment->id], 3)))->toBe($comment->masked_text);
    }

    expect(everywhere('segments')->distinct()->pluck('workspace_id')->all())->toBe([$this->workspace]);
});

it('stores no segments for quarantined, held and duplicate rows', function () {
    config(['masking.retries' => 0]);
    // A quarantined row, a stored one, and a row whose key a comment has already. The three go in one job, which
    // fails for the first row's text; each row's text then goes alone, and only the first row's fails again.
    $this->bridge->byText(['one, but' => 'failed']);
    $import = ($this->import)("comment,lang\n\"Ada Lovelace one, but late.\",en\n\"Grace Hopper two, but late.\",en\n\"Alan Turing three, but late.\",en\n");
    $key = everywhere('import_rows')->where('import_id', $import)->where('line_number', 4)->value('dedup_key');
    $earlier = app(WorkspaceContext::class)->run($this->workspace, fn (): Comment => Comment::query()->create(['source_id' => $this->source->id, 'masked_text' => '[PER] three, but late.', 'dedup_key' => $key, 'labels' => '{}']));

    maskImport($this->workspace, $import);

    // A held row: its job times out past the retries.
    $this->bridge->script(['timed_out']);
    $held = ($this->import)("comment,lang\n\"Ada Lovelace four, but late.\",en\n");
    maskImport($this->workspace, $held);

    $storedComment = everywhere('comments')->where('masked_text', '[PER] two, but late.')->value('id');

    expect(rowsOf($import))->toBe([2 => ['quarantined', 'mask_failed'], 3 => ['stored', null], 4 => ['duplicate', null]])
        ->and(rowsOf($held))->toBe([2 => ['pending', null]])
        ->and(importOf($this->editor, $held)->mask_held_line)->toBe(2)
        ->and(($this->stored)())->toBe([$storedComment => ($this->expected)('[PER] two, but late.', 'en')])
        ->and(everywhere('segments')->where('comment_id', $earlier->id)->count())->toBe(0);
});

it('stores no comment whose segments cannot be written: the transaction rolls back and the row stays pending', function () {
    $import = ($this->import)("comment,lang\n\"Ada Lovelace one, but late.\",en\n");
    Segment::creating(fn () => throw new RuntimeException('refused for the test'));

    expect(fn () => ($this->run)($import))->toThrow(RuntimeException::class, 'refused for the test')
        ->and(everywhere('comments')->count())->toBe(0)
        ->and(everywhere('mask_spans')->count())->toBe(0)
        ->and(everywhere('segments')->count())->toBe(0)
        ->and(DB::table('models')->count())->toBe(0)
        ->and(rowsOf($import))->toBe([2 => ['pending', null]]);
});

/*
 * The database refuses, once, to insert a segment that meets the condition (SQL on `new`): a
 * trigger of the owning role, made before the test writes a segment and dropped once its
 * transaction has ended. "Once" is a sequence, which a rollback does not undo.
 */
function refuseSegmentOnce(string $condition): void
{
    $drop = function (): void {
        asOwner()->statement('drop trigger if exists test_refuse_segment on segments');
        asOwner()->statement('drop function if exists test_refuse_segment()');
        asOwner()->statement('drop sequence if exists test_refuse_segment_once');
    };
    test()->beforeApplicationDestroyed($drop);
    $drop();

    asOwner()->statement('create sequence test_refuse_segment_once');
    asOwner()->statement("create function test_refuse_segment() returns trigger language plpgsql security definer set search_path from current as \$\$ begin if {$condition} then if nextval('test_refuse_segment_once') = 1 then raise exception 'refused for the test'; end if; end if; return new; end \$\$");
    asOwner()->statement('create trigger test_refuse_segment before insert on segments for each row execute function test_refuse_segment()');
}

it('keeps the earlier rows of a shared job when the database refuses a later row\'s segments, and stores that row once from the saved answer', function (string $second, string $refused, array $failedInserts, array $retriedInserts) {
    refuseSegmentOnce($refused);
    $import = ($this->import)("comment,lang\n\"Ada Lovelace one, but late.\",en\n\"Grace Hopper {$second}\",en\n\"Alan Turing three, but late.\",en\n");
    $keys = everywhere('import_rows')->where('import_id', $import)->orderBy('line_number')->pluck('dedup_key', 'line_number')->all();
    $commentsOf = fn (int $line): array => everywhere('comments')->where('dedup_key', $keys[$line])->pluck('id')->all();
    $segmentIdsOf = fn (int $comment): array => everywhere('segments')->where('comment_id', $comment)->orderBy('ordinal')->pluck('id')->all();
    // The rows each segment insert carried, six values to a row; a statement that failed raises no event.
    $inserts = [];
    DB::listen(function (QueryExecuted $query) use (&$inserts): void {
        if (str_starts_with($query->sql, 'insert into "segments"')) {
            $inserts[] = intdiv(count($query->bindings), 6);
        }
    });

    expect(fn () => ($this->run)($import))->toThrow(QueryException::class, 'refused for the test')
        ->and($inserts)->toBe($failedInserts)
        ->and($this->bridge->submissions())->toBe(1)
        ->and(array_sum($this->bridge->jobsPerText()))->toBe(3)
        ->and(rowsOf($import))->toBe([2 => ['stored', null], 3 => ['pending', null], 4 => ['pending', null]])
        ->and($commentsOf(2))->toHaveCount(1)
        ->and($commentsOf(3))->toBe([])
        ->and(everywhere('mask_spans')->distinct()->pluck('comment_id')->all())->toBe($commentsOf(2))
        ->and(($this->stored)())->toBe([$commentsOf(2)[0] => ($this->expected)('[PER] one, but late.', 'en')]);

    $earlier = $commentsOf(2)[0];
    $earlierSegments = $segmentIdsOf($earlier);
    // The bridge no longer knows the job: a second read of it, or a new submission, would show.
    $this->bridge->forget();
    $inserts = [];

    expect(($this->run)($import)[0])->toBe(MaskingProcessor::DONE)
        ->and($inserts)->toBe($retriedInserts)
        ->and($this->bridge->submissions())->toBe(1)
        ->and($this->bridge->made())->toBe(1)
        ->and(rowsOf($import))->toBe([2 => ['stored', null], 3 => ['stored', null], 4 => ['stored', null]])
        ->and(array_map(fn (int $line): int => count($commentsOf($line)), [2, 3, 4]))->toBe([1, 1, 1])
        ->and($commentsOf(2))->toBe([$earlier])
        ->and($segmentIdsOf($earlier))->toBe($earlierSegments);

    $stored = ($this->stored)();

    expect(array_keys($stored))->toBe([$commentsOf(2)[0], $commentsOf(3)[0], $commentsOf(4)[0]]);

    foreach ([2 => '[PER] one, but late.', 3 => "[PER] {$second}", 4 => '[PER] three, but late.'] as $line => $text) {
        expect($stored[$commentsOf($line)[0]])->toBe(($this->expected)($text, 'en'));
    }
})->with([
    // Its first insert, of its two segments.
    'on the row\'s first insert' => ['two, but late.', "new.masked_text like '[PER] two%'", [2], [2, 2]],
    // 501 segments, written 500 to an insert: the second insert fails, and the first is rolled back with the comment.
    'on the second insert of a row of 501 segments' => ['two; '.str_repeat('ok; ', 499).'ok.', 'new.ordinal = 500', [2, 500], [500, 1, 2]],
]);

it('marks a row a duplicate, with no comment or segments of its own, when another import stores its key while its shared job is in flight', function () {
    $import = ($this->import)("comment,lang\n\"Ada Lovelace one, but late.\",en\n\"Grace Hopper two, but late.\",en\n\"Alan Turing three, but late.\",en\n");
    $keys = everywhere('import_rows')->where('import_id', $import)->orderBy('line_number')->pluck('dedup_key', 'line_number')->all();
    $other = null;
    // Once the bridge has made the job of all three rows, before its answer is read, a comment of the second row's key is stored.
    $this->transport->afterFirstSubmission(function () use (&$other, $keys): void {
        $other = app(WorkspaceContext::class)->run($this->workspace, fn (): int => Comment::query()->create(['source_id' => $this->source->id, 'masked_text' => '[PER] two, but late.', 'dedup_key' => $keys[3], 'labels' => '{}'])->id);
    });

    expect(($this->run)($import)[0])->toBe(MaskingProcessor::DONE)
        ->and($other)->toBeInt()
        ->and($this->bridge->submissions())->toBe(1)
        ->and(array_sum($this->bridge->jobsPerText()))->toBe(3)
        ->and(rowsOf($import))->toBe([2 => ['stored', null], 3 => ['duplicate', null], 4 => ['stored', null]])
        ->and(everywhere('comments')->where('dedup_key', $keys[3])->pluck('id')->all())->toBe([$other]);

    $first = everywhere('comments')->where('dedup_key', $keys[2])->value('id');
    $third = everywhere('comments')->where('dedup_key', $keys[4])->value('id');

    expect(($this->stored)())->toBe([
        $first => ($this->expected)('[PER] one, but late.', 'en'),
        $third => ($this->expected)('[PER] three, but late.', 'en'),
    ]);
});

it('fails the import as job_failed when a segment write fails on the last attempt, and names no text in the log or the failure record', function () {
    $import = ($this->import)("comment,lang\n\"Ada Lovelace saw Quillfeather crates, but late.\",en\n");
    releaseMaskingLock($import);
    withMasking();
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
        $logged[] = $event->message.' '.json_encode($event->context);
    });
    // A database error whose statement carries the segment's masked text.
    Segment::creating(function (Segment $segment): void {
        $segment->start_offset = $segment->end_offset + 1;
    });

    $caught = null;

    try {
        app(WorkspaceContext::class)->run($this->workspace, fn () => Queue::connection('sync')->push(new MaskImportJob($this->workspace, $import)));
    } catch (Throwable $e) {
        $caught = $e;
        // As the framework does with what comes out of a job.
        report($e);
    }

    $reported = implode("\n", $logged)."\n".DB::table('failed_jobs')->get()->toJson()."\n".json_encode(importOf($this->editor, $import)->report);

    expect($caught?->getMessage())->toContain('Quillfeather')
        ->and(($this->stored)())->toBe([])
        ->and(everywhere('comments')->count())->toBe(0)
        ->and(importOf($this->editor, $import)->status->value)->toBe('failed')
        ->and(importOf($this->editor, $import)->report)->toBe(['reason' => 'job_failed'])
        ->and(DB::table('failed_jobs')->count())->toBe(1)
        ->and($logged)->not->toBe([])
        ->and($reported)->not->toContain('Quillfeather')
        ->and($reported)->not->toContain('crates');
});

it('segments only the comments of the named workspace that have none, in batches, and queues its embedding', function (bool $scopeAlone) {
    Bus::fake([EmbedWorkspaceJob::class]);
    $texts = ['Prices went up, however the service stayed good.', 'The parcel was late; support was kind.', 'Short one.', 'Grace Hopper wrote – the box was crushed, but fixed.', 'Nothing to cut here'];
    $comments = array_map(fn (string $text): Comment => commentIn($this->editor->workspace, $this->source, $text, attributes: ['language' => 'en']), $texts);
    // One already has segments, which are kept as they are, though they are not what the segmenter would give now.
    $kept = app(WorkspaceContext::class)->run($this->workspace, fn (): Segment => Segment::query()->create(['comment_id' => $comments[1]->id, 'ordinal' => 0, 'start_offset' => 0, 'end_offset' => 38, 'masked_text' => $texts[1]]));
    $other = actor(Role::Editor);
    $theirs = commentIn($other->workspace, sourceIn($other->workspace), 'Theirs went up, however it stayed good.');
    // Bare SQL in the command's workspace, past the scope: only without row security does it see their comment.
    $seen = app(WorkspaceContext::class)->run($this->workspace, fn (): array => array_column(DB::select('select id from comments where id = ?', [$theirs->id]), 'id'));

    expect($seen)->toBe($scopeAlone ? [$theirs->id] : []);

    [$code, $output] = ($this->backfill)($this->workspace, ['--batch' => 2]);
    $stored = ($this->stored)();

    expect($code)->toBe(0)
        ->and($stored[$comments[1]->id])->toBe([[0, 0, 38, $texts[1]]])
        ->and(everywhere('segments')->where('comment_id', $comments[1]->id)->value('id'))->toBe($kept->id)
        ->and(array_key_exists($theirs->id, $stored))->toBeFalse()
        ->and(everywhere('segments')->where('workspace_id', $other->workspace->id)->count())->toBe(0)
        ->and($output)->toContain('comments segmented: 4', 'comments still without segments: 0', 'embedding: queued');

    foreach ([0, 2, 3, 4] as $index) {
        expect($stored[$comments[$index]->id])->toBe(($this->expected)($texts[$index], 'en'));
    }

    $segmentCount = array_sum(array_map(fn (int $index): int => count($stored[$comments[$index]->id]), [0, 2, 3, 4]));

    expect($output)->toContain("segments stored: {$segmentCount}");
    Bus::assertDispatched(EmbedWorkspaceJob::class, fn (EmbedWorkspaceJob $job): bool => $job->workspaceId === $this->workspace);
    Bus::assertNotDispatched(EmbedWorkspaceJob::class, fn (EmbedWorkspaceJob $job): bool => $job->workspaceId === $other->workspace->id);
})->with([
    'with row security' => [false],
    // Only the global workspace scope keeps the other workspace's comments out.
    'with the scope alone' => [true],
]);

it('changes nothing when run again, and prints counts but no comment text', function () {
    Bus::fake([EmbedWorkspaceJob::class]);
    $texts = ['Prices went up, however the service stayed good.', 'The parcel was late; support was kind.'];

    foreach ($texts as $text) {
        commentIn($this->editor->workspace, $this->source, $text);
    }

    [, $first] = ($this->backfill)($this->workspace);
    $before = everywhere('segments')->orderBy('id')->get()->toJson();
    [$code, $second] = ($this->backfill)($this->workspace);

    expect($code)->toBe(0)
        ->and(everywhere('segments')->orderBy('id')->get()->toJson())->toBe($before)
        ->and($second)->toContain('comments segmented: 0', 'segments stored: 0')
        ->and($second)->not->toContain('embedding:');

    foreach (['Prices', 'parcel', 'support', 'service'] as $word) {
        expect($first.$second)->not->toContain($word);
    }
});

it('refuses a workspace that does not exist, and a batch out of range, and writes nothing', function () {
    Bus::fake([EmbedWorkspaceJob::class]);
    commentIn($this->editor->workspace, $this->source, 'Prices went up, however the service stayed good.');

    [$unknown, $unknownOutput] = ($this->backfill)($this->workspace + 1000);
    [$batch] = ($this->backfill)($this->workspace, ['--batch' => 0]);
    [$tooLarge] = ($this->backfill)($this->workspace, ['--batch' => 1001]);
    [$noSegments, $noSegmentsOutput] = ($this->backfill)($this->workspace, ['--segments' => 0]);
    [$tooManySegments] = ($this->backfill)($this->workspace, ['--segments' => 20001]);
    [$notANumber] = ($this->backfill)($this->workspace, ['--segments' => '1e3']);

    expect($unknown)->toBe(1)
        ->and($unknownOutput)->toContain('There is no workspace')
        ->and($batch)->toBe(2)
        ->and($tooLarge)->toBe(2)
        ->and($noSegments)->toBe(2)
        ->and($noSegmentsOutput)->toContain('Give --segments as a whole number from 1 to 20000.')
        ->and($tooManySegments)->toBe(2)
        ->and($notANumber)->toBe(2)
        ->and(everywhere('segments')->count())->toBe(0);
    Bus::assertNotDispatched(EmbedWorkspaceJob::class);
});

it('names a failure of the masking stage run from the resume command on the synchronous queue without text, on the terminal and in the log', function () {
    config(['queue.default' => 'sync']);
    $import = ($this->import)("comment,lang\n\"Ada Lovelace saw Quillfeather crates, but late.\",en\n");
    releaseMaskingLock($import);
    withMasking();
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
        $logged[] = $event->message.' '.json_encode($event->context);
    });
    Segment::creating(function (Segment $segment): void {
        $segment->start_offset = $segment->end_offset + 1;
    });

    $code = Artisan::call('imports:resume-masking');
    $output = Artisan::output();
    $reported = $output."\n".implode("\n", $logged)."\n".DB::table('failed_jobs')->get()->toJson();

    expect($code)->toBe(1)
        ->and($output)->toContain('could not be dealt with: 1')
        ->and(everywhere('comments')->count())->toBe(0)
        ->and($logged)->not->toBe([])
        ->and($reported)->not->toContain('Quillfeather')
        ->and($reported)->not->toContain('crates');
});

it('reports a failure of the backfill without any text of a comment, on the terminal or in the log, and exits with 1', function () {
    Bus::fake([EmbedWorkspaceJob::class]);
    // One batch of two comments: the first's two segments go in, then the second's first fails.
    commentIn($this->editor->workspace, $this->source, 'The parcel was late, but intact.');
    commentIn($this->editor->workspace, $this->source, 'The Quillfeather crates came late, but whole.');
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
        $logged[] = $event->message.' '.json_encode($event->context);
    });
    $inserts = 0;
    // A database error whose message carries the failing row, the segment's text with it.
    Segment::creating(function (Segment $segment) use (&$inserts): void {
        if (++$inserts === 3) {
            $segment->start_offset = $segment->end_offset + 1;
        }
    });

    [$code, $output] = ($this->backfill)($this->workspace);

    // The first comment's two rows went in and were rolled back with the second's insert of two, which fails on its first.
    expect($code)->toBe(1)
        ->and(count(($this->expected)('The parcel was late, but intact.', null)))->toBe(2)
        ->and($inserts)->toBe(4)
        ->and($output)->toContain('The backfill stopped on an error after 0 comments')
        ->and(everywhere('segments')->count())->toBe(0)
        ->and(implode("\n", $logged))->toContain('SQLSTATE[23514]', 'insert into \"segments\"');

    foreach (['Quillfeather', 'crates', 'whole'] as $word) {
        expect($output)->not->toContain($word)
            ->and(implode("\n", $logged))->not->toContain($word);
    }

    Bus::assertNotDispatched(EmbedWorkspaceJob::class);
});

it('keeps the segments when queueing the embedding fails after the last batch, says so without any text, and exits with 1', function () {
    commentIn($this->editor->workspace, $this->source, 'The Quillfeather crates came late, but whole.');
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
        $logged[] = $event->message.' '.json_encode($event->context);
    });
    // A queue write that fails with the text in its statement's values, as a database queue's could.
    Bus::swap(new class(Bus::getFacadeRoot()) extends BusFake
    {
        public function dispatch($command)
        {
            throw new QueryException('pgsql', 'insert into "jobs" ("payload") values (?)', ['The Quillfeather crates came late, but whole.'], new PDOException('refused for the test'));
        }
    });

    [$code, $output] = ($this->backfill)($this->workspace);

    expect($code)->toBe(1)
        ->and(everywhere('segments')->count())->toBe(count(($this->expected)('The Quillfeather crates came late, but whole.', null)))
        ->and($output)->toContain('comments segmented: 1', 'The segments above are stored, but an error followed and the embedding may not be queued.', 'php artisan embeddings:resume')
        ->and($output)->not->toContain('embedding: queued')
        ->and(everywhere('workspaces')->where('id', $this->workspace)->value('embed_queued_until'))->toBeNull()
        ->and(implode("\n", $logged))->toContain('insert into \"jobs\"');

    foreach (['Quillfeather', 'crates', 'whole'] as $word) {
        expect($output)->not->toContain($word)
            ->and(implode("\n", $logged))->not->toContain($word);
    }
});

it('keeps the segments when the count after the last batch fails, says so without any text, queues no embedding, and exits with 1', function () {
    Bus::fake([EmbedWorkspaceJob::class]);
    commentIn($this->editor->workspace, $this->source, 'The Quillfeather crates came late, but whole.');
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged): void {
        $logged[] = $event->message.' '.json_encode($event->context);
    });
    // The first count of the comments still without segments fails, with the text in its statement's values.
    $failed = false;
    DB::connection()->beforeExecuting(function (string $query) use (&$failed): void {
        if (! $failed && preg_match('/^select count\(\*\) as "aggregate" from "comments"/', $query) === 1) {
            $failed = true;

            throw new QueryException('pgsql', $query, ['The Quillfeather crates came late, but whole.'], new PDOException('refused for the test'));
        }
    });

    [$code, $output] = ($this->backfill)($this->workspace);

    expect($failed)->toBeTrue()
        ->and($code)->toBe(1)
        ->and(everywhere('segments')->count())->toBe(count(($this->expected)('The Quillfeather crates came late, but whole.', null)))
        ->and($output)->toContain('comments segmented: 1', 'The segments above are stored, but an error followed and the embedding may not be queued.', 'php artisan embeddings:resume')
        ->and($output)->not->toContain('comments still without segments', 'embedding: queued')
        ->and(everywhere('workspaces')->where('id', $this->workspace)->value('embed_queued_until'))->toBeNull()
        ->and(implode("\n", $logged))->toContain('select count(*) as \"aggregate\" from \"comments\"');

    foreach (['Quillfeather', 'crates', 'whole'] as $word) {
        expect($output)->not->toContain($word)
            ->and(implode("\n", $logged))->not->toContain($word);
    }

    Bus::assertNotDispatched(EmbedWorkspaceJob::class);
});

it('takes the comments a batch at a time, in as many transactions as batches', function () {
    Bus::fake([EmbedWorkspaceJob::class]);

    foreach (['One, but two.', 'Three, but four.', 'Five, but six.', 'Seven, but eight.', 'Nine, but ten.'] as $text) {
        commentIn($this->editor->workspace, $this->source, $text);
    }

    // Each batch takes the workspace's row once, in its own transaction.
    $batches = 0;
    DB::listen(function (QueryExecuted $query) use (&$batches): void {
        if (preg_match('/^select \* from "workspaces" where .* for update$/', $query->sql) === 1) {
            $batches++;
        }
    });

    [$code, $output] = ($this->backfill)($this->workspace, ['--batch' => 2]);

    expect($code)->toBe(0)
        ->and($batches)->toBe(3)
        ->and($output)->toContain('comments segmented: 5', 'comments still without segments: 0');
});

it('cuts a comment in its own language: one in a language without clause rules is cut at sentences only', function () {
    Bus::fake([EmbedWorkspaceJob::class]);
    $text = 'Prices went up, however the service stayed good. The parcel was late; support was kind.';
    $comment = commentIn($this->editor->workspace, $this->source, $text, attributes: ['language' => 'xx']);

    [$code] = ($this->backfill)($this->workspace);

    // The default language's rules would cut it at the clauses.
    expect($code)->toBe(0)
        ->and(count(($this->expected)($text, 'en')))->toBe(4)
        ->and(($this->stored)()[$comment->id])->toBe([[0, 0, 49, 'Prices went up, however the service stayed good. '], [1, 49, 87, 'The parcel was late; support was kind.']]);
});

it('stores the segmenter\'s segments of a comment whose masked text is white space only, cut at its line end, and leaves them once stored', function () {
    Bus::fake([EmbedWorkspaceJob::class]);
    $comment = commentIn($this->editor->workspace, $this->source, " \t\n ");

    [$code, $output] = ($this->backfill)($this->workspace);
    [, $again] = ($this->backfill)($this->workspace);

    expect($code)->toBe(0)
        ->and(($this->stored)())->toBe([$comment->id => [[0, 0, 3, " \t\n"], [1, 3, 4, ' ']]])
        ->and($output)->toContain('comments segmented: 1', 'segments stored: 2', 'comments still without segments: 0')
        ->and($again)->toContain('comments segmented: 0', 'comments still without segments: 0');
});

it('stores a comment of thousands of short clauses with all its segments in a few inserts', function () {
    // 5,000 clauses in 19,999 characters, under the import's limit on a text.
    $text = str_repeat('ok; ', 4999).'ok.';
    $import = ($this->import)("comment,lang\n\"{$text}\",en\n");
    $inserts = 0;
    DB::listen(function (QueryExecuted $query) use (&$inserts): void {
        if (str_starts_with($query->sql, 'insert into "segments"')) {
            $inserts++;
        }
    });

    expect(maskImport($this->workspace, $import))->toBe(MaskingProcessor::DONE);

    $comment = everywhere('comments')->get()->sole();
    $stored = ($this->stored)()[$comment->id];

    expect($comment->masked_text)->toBe($text)
        ->and($stored)->toHaveCount(5000)
        ->and($stored)->toBe(($this->expected)($text, 'en'))
        ->and($inserts)->toBe(10)
        ->and(everywhere('segments')->distinct()->pluck('workspace_id')->all())->toBe([$this->workspace]);
});

/*
 * The backfill's batches as the database sees them: the comments whose segments each insert
 * writes, grouped by the lock on the workspace's row that starts each batch.
 */
function backfillBatches(Closure $run): array
{
    $batches = [];
    DB::listen(function (QueryExecuted $query) use (&$batches): void {
        if (preg_match('/^select \* from "workspaces" where .* for update$/', $query->sql) === 1) {
            $batches[] = [];
        } elseif (str_starts_with($query->sql, 'insert into "segments"')) {
            // Each row's values in column order: comment_id first, six to a row.
            foreach (array_chunk($query->bindings, 6) as $row) {
                $batches[count($batches) - 1][] = $row[0];
            }
        }
    });
    $run();

    return array_map(fn (array $ids): array => array_values(array_unique($ids)), $batches);
}

it('ends a backfill batch before the comment that would take its segments past the limit', function () {
    Bus::fake([EmbedWorkspaceJob::class]);
    $ids = array_map(fn (string $text): int => commentIn($this->editor->workspace, $this->source, $text)->id, ['One, but two.', 'Three, but four.', 'Five, but six.', 'Seven, but eight.', 'Nine, but ten.']);

    // Two segments each: a third comment would make six.
    $batches = backfillBatches(function () use (&$code, &$output): void {
        [$code, $output] = ($this->backfill)($this->workspace, ['--segments' => 5]);
    });

    expect($code)->toBe(0)
        ->and($batches)->toBe([[$ids[0], $ids[1]], [$ids[2], $ids[3]], [$ids[4]]])
        ->and(everywhere('segments')->count())->toBe(10)
        ->and($output)->toContain('comments segmented: 5', 'segments stored: 10', 'comments still without segments: 0');
});

it('takes a comment with more segments than the limit alone in its batch', function () {
    Bus::fake([EmbedWorkspaceJob::class]);
    $ids = array_map(fn (string $text): int => commentIn($this->editor->workspace, $this->source, $text)->id, ['One, but two.', 'a; b; c; d; e.', 'Five, but six.']);

    $batches = backfillBatches(function () use (&$code, &$output): void {
        [$code, $output] = ($this->backfill)($this->workspace, ['--segments' => 3]);
    });

    expect($code)->toBe(0)
        ->and($batches)->toBe([[$ids[0]], [$ids[1]], [$ids[2]]])
        ->and(($this->stored)()[$ids[1]])->toBe(($this->expected)('a; b; c; d; e.', null))
        ->and(count(($this->stored)()[$ids[1]]))->toBe(5)
        ->and($output)->toContain('comments segmented: 3', 'segments stored: 9', 'comments still without segments: 0');
});

it('fills a backfill batch up to exactly its segment limit', function () {
    Bus::fake([EmbedWorkspaceJob::class]);
    $ids = array_map(fn (string $text): int => commentIn($this->editor->workspace, $this->source, $text)->id, ['One, but two.', 'Three, but four.', 'Five, but six.']);

    $batches = backfillBatches(function () use (&$code): void {
        [$code] = ($this->backfill)($this->workspace, ['--segments' => 4]);
    });

    expect($code)->toBe(0)
        ->and($batches)->toBe([[$ids[0], $ids[1]], [$ids[2]]]);
});

it('rolls back a comment of 501 segments whose second insert fails, with the rest of its batch', function () {
    Bus::fake([EmbedWorkspaceJob::class]);
    $before = commentIn($this->editor->workspace, $this->source, 'The parcel was late, but intact.')->id;
    $long = commentIn($this->editor->workspace, $this->source, str_repeat('ok; ', 500).'ok.')->id;
    // The 501st segment breaks the offsets check, so the statement that carries it fails.
    Segment::creating(function (Segment $segment): void {
        if ($segment->ordinal === 500) {
            $segment->start_offset = $segment->end_offset + 1;
        }
    });
    $inserts = [];
    DB::listen(function (QueryExecuted $query) use (&$inserts): void {
        if (str_starts_with($query->sql, 'insert into "segments"')) {
            $inserts[] = intdiv(count($query->bindings), 6);
        }
    });

    [$code, $output] = ($this->backfill)($this->workspace);

    // The statement that failed raised no query event; the ones before it went in and were rolled back.
    expect($code)->toBe(1)
        ->and(count(($this->expected)(str_repeat('ok; ', 500).'ok.', null)))->toBe(501)
        ->and($inserts)->toBe([2, 500])
        ->and($output)->toContain('The backfill stopped on an error after 0 comments')
        ->and(everywhere('segments')->count())->toBe(0);
    Bus::assertNotDispatched(EmbedWorkspaceJob::class);

    // Both comments are still without segments, so the next run, with nothing in the way, takes them whole.
    Segment::flushEventListeners();
    [$again, $againOutput] = ($this->backfill)($this->workspace);

    expect($again)->toBe(0)
        ->and($againOutput)->toContain('comments segmented: 2', 'segments stored: 503', 'comments still without segments: 0')
        ->and(array_map('count', ($this->stored)()))->toBe([$before => 2, $long => 501]);
});

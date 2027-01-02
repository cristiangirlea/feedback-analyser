<?php

use App\Enums\AgentRunStatus;
use App\Investigations\Brief;
use App\Jobs\RetainCommentsJob;
use App\Models\AgentRun;
use App\Models\AgentRunSource;
use App\Models\AuditEntry;
use App\Models\Comment;
use App\Models\Draft;
use App\Models\Question;
use App\Models\Segment;
use App\Models\Theme;
use App\Models\ThemeAssignment;
use App\Models\ThemeExemplar;
use App\Models\ThemeSuggestion;
use App\Services\RunTokens;
use App\Support\WorkspaceContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

require_once __DIR__.'/../Support/tools.php';

beforeEach(function () {
    $this->artisan('migrate', ['--database' => 'migration'])->assertSuccessful();
    $this->travelTo(CarbonImmutable::parse('2027-03-31', 'UTC'));
    $this->logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) {
        $this->logged[] = [$event->message, $event->context];
    });
});

afterEach(function () {
    asOwner()->statement('truncate users, workspaces, models, jobs, failed_jobs, retrieval_searches, cache_locks restart identity cascade');
});

it('commits bounded batches oldest first and removes every trace of each quote before continuing', function () {
    $owner = actor();
    $w = $owner->workspace;
    $base = 'api/v1/workspaces/'.$w->id;
    $markers = ['orchidmarker', 'violetmarker', 'iris'];
    $parts = [];
    foreach ($markers as $index => $word) {
        $parts[] = segmentIn($w, $word, axis($index));
    }
    $theme = themeFrom($w, $parts);
    $empty = themeFrom($w, [segmentIn($w, 'daisymarker', axis(0))]);
    [$question, $draft, $ids] = inWorkspace($w, function () use ($w, $owner, $theme, $parts, $markers) {
        $w->update(['retention_months' => 1]);
        $ids = Segment::query()->whereKey($parts)->orderBy('id')->pluck('comment_id')->all();
        Comment::query()->whereKeyNot($ids[2])->update(['commented_at' => '2025-01-01']);
        Comment::query()->whereKey($ids[1])->update(['commented_at' => '2024-01-01']);
        $theme->update(['name' => 'violetmarker', 'model_named' => true, 'description' => 'orchidmarker',
            'keywords' => array_map(fn ($term) => ['term' => $term, 'weight' => 1], $markers)]);
        ThemeSuggestion::query()->create(['kind' => 'split', 'analysis_run_id' => $theme->analysis_run_id, 'theme_id' => $theme->id, 'parts' => [$parts]]);
        $evidence = array_map(fn ($id, $word) => ['comment_id' => $id, 'quote' => $word], $ids, $markers);
        $question = Question::query()->create(['masked_question' => 'What?', 'answer' => 'Flowers.', 'outcome' => 'answered',
            'retrieval_mode' => 'keyword', 'citations' => array_map(fn ($item) => $item + ['claim' => 0], $evidence)]);
        $run = AgentRun::query()->create(['theme_id' => $theme->id, 'started_by' => $owner->user->id, 'status' => AgentRunStatus::Approved]);
        $run->decision = 'approved';
        $run->save();
        $brief = exampleBrief((object) ['tag' => 'test', 'ids' => $ids]);
        $brief['evidence'] = $evidence;
        Draft::query()->create(Brief::fields($brief) + ['agent_run_id' => $run->id, 'status' => 'approved']);
        Draft::query()->where('agent_run_id', $run->id)->update(['reviewer_id' => $owner->user->id, 'reviewed_at' => now()]);

        return [$question->id, $run->id, $ids];
    });
    $other = investigation('Neighbour');
    inWorkspace($other->workspace, fn () => $other->workspace->update(['retention_months' => 120]));
    $snapshot = fn () => inWorkspace($other->workspace, fn () => collect(DB::select("select table_name from information_schema.columns where table_schema = current_schema() and column_name = 'workspace_id' order by 1"))
        ->mapWithKeys(fn ($row) => [$row->table_name => DB::table($row->table_name)->get()->map(fn ($entry) => json_encode($entry))->sort()->values()->all()])
        ->put('workspaces', $other->workspace->refresh()->toJson())->all());
    $before = $snapshot();
    config(['queue.default' => 'database', 'retention.batch_size' => 1]);
    $batches = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$batches, $w) {
        if ($event->message === 'comments.expired') {
            $batches[] = inWorkspace($w, fn () => [DB::transactionLevel(), $event->context, Comment::query()->orderBy('id')->pluck('id')->all(),
                storedEverywhere(), Theme::query()->orderBy('id')->first()->member_count, ThemeSuggestion::query()->count()]);
        }
    });
    $this->artisan('retention:queue')->assertSuccessful();
    $this->artisan('retention:queue')->assertSuccessful();
    expect(DB::table('jobs')->count())->toBe(2);
    expect(workUntilEmpty())->toBe(0);
    expect($batches)->toHaveCount(3);
    foreach ($batches as $index => [$depth, $context, $remaining, $stored, $members, $suggestions]) {
        expect($depth)->toBe(0)->and($context)->toBe(['workspace_id' => $w->id, 'count' => 1])
            ->and($stored.json_encode($this->logged))->not->toContain('violetmarker')
            ->and($remaining)->toBe([[$ids[0], $ids[2], $ids[2] + 1], [$ids[2], $ids[2] + 1], [$ids[2]]][$index])
            ->and($members)->toBe($index === 0 ? 2 : 1)->and($suggestions)->toBe(0);
        if ($index >= 1) {
            expect($stored.json_encode($this->logged))->not->toContain('orchidmarker');
        }
        if ($index === 2) {
            expect($stored.json_encode($this->logged))->not->toContain('daisymarker');
        }
    }
    expect($snapshot())->toBe($before);
    inWorkspace($w, function () use ($theme, $empty) {
        expect(Theme::query()->find($empty->id))->toBeNull()
            ->and($theme->refresh()->name)->toBe('iris')->and($theme->description)->toBeNull()
            ->and($theme->model_named)->toBeFalse()->and(array_column($theme->keywords, 'term'))->toBe(['iris'])
            ->and(DB::scalar('select centre <-> ?::vector from themes', ['['.implode(',', axis(2)).']']))->toEqualWithDelta(0, 0.0001);
        $entries = AuditEntry::query()->where('action', 'comments.expired')->get();
        expect($entries)->toHaveCount(3);
        foreach ($entries as $entry) {
            expect([$entry->user_id, $entry->subject_type, $entry->subject_id])->toBe([null, 'comment_count', 1]);
        }
    });
    call($owner->token, 'GET', "$base/questions/$question")->assertOk()
        ->assertJsonPath('data.citations.0.note', 'comment deleted')->assertJsonPath('data.citations.1.quote', null)
        ->assertJsonPath('data.citations.2.quote', 'iris')->assertJsonPath('data.claims.0.text', 'Flowers.');
    $url = "$base/investigations/$draft";
    call($owner->token, 'GET', $url)->assertOk()->assertJsonPath('data.draft.evidence.0.note', 'comment deleted');
    call($owner->token, 'GET', $url.'/export')->assertOk()->assertJsonPath('draft.evidence.1.note', 'comment deleted');
    $markdown = call($owner->token, 'GET', $url.'/export?format=markdown')->assertOk()->getContent();
    expect(substr_count($markdown, 'comment deleted'))->toBe(2)->and($markdown)->not->toContain('source deleted');
});

it('leaves no word of a deleted comment in any table', function () {
    $word = 'quagga';
    $case = investigation();
    $w = $case->workspace;
    $segment = inWorkspace($w, function () use ($case, $w, $word) {
        $w->update(['retention_months' => 1]);
        Comment::query()->whereKeyNot($case->ids[0])->update(['commented_at' => '2027-03-01']);
        Comment::query()->whereKey($case->ids[0])->update(['masked_text' => $word, 'search_vector' => DB::raw("to_tsvector('simple', '$word')")]);
        Segment::query()->where('comment_id', $case->ids[0])->update(['masked_text' => $word]);
        $segment = Segment::query()->where('comment_id', $case->ids[0])->orderBy('id')->firstOrFail()->id;
        $theme = Theme::query()->findOrFail($case->theme);
        $theme->naming_segment_ids = $theme->keyword_segment_ids = [$segment];
        $theme->update(['named_by' => 'model', 'name' => $word, 'description' => "About a $word", 'model_named' => true, 'keywords' => [['term' => $word, 'weight' => 1]]]);
        ThemeExemplar::query()->create(['theme_id' => $theme->id, 'segment_id' => $segment]);
        Question::query()->create(['masked_question' => 'What?', 'answer' => 'An animal.', 'outcome' => 'answered', 'retrieval_mode' => 'keyword',
            'citations' => [['claim' => 0, 'comment_id' => $case->ids[0], 'quote' => $word]]]);

        return $segment;
    });
    call($case->owner->token, 'GET', "api/v1/workspaces/{$w->id}/comments?q=$word")->assertOk()->assertJsonCount(1, 'data');
    expect(everywhere('retrieval_searches')->count())->toBe(1);
    invokeTool($case, 'theme_stats')->assertOk()->assertJsonPath('data.name', $word);
    invokeTool($case, 'get_comment', ['comment_id' => $case->ids[0]])->assertOk()->assertJsonPath('data.text', $word);
    inWorkspace($w, function () use ($case, $word) {
        $brief = exampleBrief($case);
        $brief['evidence'][0]['quote'] = $word;
        $case->run->refresh();
        $case->run->status = Brief::store($case->run, $brief);
        $case->run->save();
        // A decided draft stays, so only its quote may go.
        $decided = AgentRun::query()->create(['theme_id' => $case->other, 'started_by' => $case->owner->user->id, 'status' => AgentRunStatus::Approved]);
        $decided->decision = 'approved';
        $decided->save();
        Draft::query()->create(Brief::fields($brief) + ['agent_run_id' => $decided->id, 'status' => 'approved']);
    });
    asOwner()->insert("insert into public_checkpoints.checkpoints (thread_id,checkpoint_id,checkpoint) values (?, 'a', ?)", [$case->run->id, json_encode(['keywords' => [$word]])]);
    asOwner()->insert("insert into public_checkpoints.checkpoint_blobs (thread_id,channel,version,type,blob) values (?, 'a','b','json', convert_to(?, 'UTF8'))", [$case->run->id, $word]);
    asOwner()->insert("insert into public_checkpoints.checkpoint_writes (thread_id,checkpoint_id,task_id,idx,channel,blob) values (?, 'a','t',0,'a', convert_to(?, 'UTF8'))", [$case->run->id, $word]);
    $holding = function () use ($word) {
        $rows = collect(preg_split('/\n(?=[a-z_]+: )/', trim(storedEverywhere())))->filter(fn ($table) => str_contains($table, $word))->map(fn ($table) => strstr($table, ':', true));
        foreach (asOwner()->select("select c.relname as name from pg_class c where c.relnamespace = 'public_checkpoints'::regnamespace and c.relkind in ('r', 'p')") as $table) {
            // A blob prints as hex.
            if (asOwner()->scalar("select exists (select 1 from public_checkpoints.{$table->name} t where t::text like any (array[?, ?]))", ["%$word%", '%'.bin2hex($word).'%'])) {
                $rows->push($table->name);
            }
        }

        return $rows->sort()->values()->all();
    };
    expect($holding())->toBe(['checkpoint_blobs', 'checkpoint_writes', 'checkpoints', 'comments', 'drafts', 'questions', 'segments', 'themes']);

    inWorkspace($w, fn () => (new RetainCommentsJob($w->id))->handle());

    expect($holding())->toBe([])->and(json_encode($this->logged))->not->toContain($word)
        ->and(everywhere('agent_runs')->orderBy('id')->pluck('status')->all())->toBe(['cancelled', 'approved'])
        ->and(everywhere('segments')->where('id', $segment)->exists())->toBeFalse()
        ->and(everywhere('themes')->where('id', $case->theme)->value('naming_segment_ids'))->toBeNull()
        ->and(everywhere('themes')->where('id', $case->theme)->value('keyword_segment_ids'))->toBe('[]');
});

it('cancels the reader of an expired comment and keeps another reader of the same source', function () {
    $case = investigation();
    $w = $case->workspace;
    $other = inWorkspace($w, function () use ($case, $w) {
        $w->update(['retention_months' => 1]);
        Comment::query()->whereKeyNot($case->ids[0])->update(['commented_at' => '2027-03-01']);
        $run = AgentRun::query()->create(['theme_id' => $case->other, 'started_by' => $case->owner->user->id, 'status' => AgentRunStatus::Running]);

        return (object) ['run' => $run, 'issued' => app(RunTokens::class)->issue($run)];
    });
    foreach ([$case, $other] as $index => $reader) {
        invokeTool($reader, 'get_comment', ['comment_id' => $case->ids[$index]])->assertOk();
        asOwner()->insert("insert into public_checkpoints.checkpoints (thread_id,checkpoint_id,checkpoint) values (?, 'a','{}')", [$reader->run->id]);
    }
    inWorkspace($w, fn () => (new RetainCommentsJob($w->id))->handle());
    expect(everywhere('agent_runs')->orderBy('id')->pluck('status')->all())->toBe(['cancelled', 'running'])
        ->and(asOwner()->scalar('select run_id from public_checkpoints.checkpoints'))->toBe($other->run->id)
        ->and(everywhere('agent_run_tokens')->whereNull('revoked_at')->pluck('agent_run_id')->all())->toBe([$other->run->id]);
});

it('tracks the model name returned with a surviving comment from another source', function () {
    $case = investigation();
    $w = $case->workspace;
    $extra = sourceIn($w);
    inWorkspace($w, function () use ($w, $case, $extra) {
        $w->update(['retention_months' => 1]);
        Comment::query()->whereKeyNot($case->ids[0])->update(['commented_at' => '2027-03-01']);
        Comment::query()->whereKey($case->ids[0])->update(['source_id' => $extra->id]);
        Theme::query()->whereKey($case->theme)->update(['named_by' => 'model', 'model_named' => true]);
    });
    invokeTool($case, 'get_comment', ['comment_id' => $case->ids[1]])->assertOk()->assertJsonPath('data.themes.0.name', 'Delivery North');
    inWorkspace($w, fn () => (new RetainCommentsJob($w->id))->handle());
    expect(everywhere('comments')->where('id', $case->ids[1])->exists())->toBeTrue()
        ->and(everywhere('agent_runs')->value('status'))->toBe('cancelled');
});

it('forgets a checkpoint that only read the expired keyword and keeps a queued investigation', function (bool $race) {
    $case = investigation();
    $w = $case->workspace;
    inWorkspace($w, function () use ($w, $case) {
        $w->update(['retention_months' => 1]);
        Comment::query()->whereKeyNot($case->ids[0])->update(['commented_at' => '2027-03-01']);
        Segment::query()->where('comment_id', $case->ids[0])->update(['masked_text' => 'orchid']);
        Theme::query()->whereKey($case->theme)->update(['description' => null, 'keywords' => [['term' => 'orchid', 'weight' => 1]]]);
        AgentRun::query()->create(['theme_id' => $case->other, 'started_by' => $case->owner->user->id, 'status' => AgentRunStatus::Queued]);
    });
    $batch = fn () => inWorkspace($w, fn () => (new RetainCommentsJob($w->id))->handle());
    if ($race) {
        $read = false;
        DB::listen(function ($query) use (&$read) {
            $read = $read || str_contains($query->sql, 'set transaction isolation level repeatable read, read only');
        });
        Event::listen(TransactionCommitted::class, function () use (&$read, $batch) {
            if ($read && DB::transactionLevel() === 0) {
                $read = false;
                $batch();
            }
        });
        invokeTool($case, 'theme_stats')->assertNotFound()->assertExactJson(['message' => 'Not found.']);
        expect(everywhere('agent_run_sources')->count())->toBe(0);
    } else {
        invokeTool($case, 'theme_stats')->assertOk()->assertJsonPath('data.keywords.0.term', 'orchid');
        asOwner()->insert("insert into public_checkpoints.checkpoints (thread_id,checkpoint_id,checkpoint) values (?, 'a','{}')", [$case->run->id]);
        $batch();
        expect(asOwner()->scalar('select count(*) from public_checkpoints.checkpoints'))->toBe(0);
    }
    expect(everywhere('themes')->where('id', $case->theme)->value('keywords'))->toBe('[]')
        ->and(everywhere('agent_runs')->orderBy('id')->pluck('status')->all())->toBe(['cancelled', 'queued']);
})->with(['before recording' => true, 'after recording' => false]);

it('still treats a read without comment ids as covering its whole source after a later read', function () {
    $case = investigation();
    inWorkspace($case->workspace, function () use ($case) {
        $case->workspace->update(['retention_months' => 1]);
        Comment::query()->whereKeyNot($case->ids[3])->update(['commented_at' => '2027-03-01']);
        AgentRunSource::query()->create(['agent_run_id' => $case->run->id, 'source_id' => Comment::query()->firstOrFail()->source_id]);
    });
    invokeTool($case, 'get_comment')->assertOk();
    expect(everywhere('agent_run_sources')->value('comment_ids'))->toBeNull();
    inWorkspace($case->workspace, fn () => (new RetainCommentsJob($case->workspace->id))->handle());
    expect(everywhere('agent_runs')->value('status'))->toBe('cancelled');
});

it('clears departed words once and leaves the replacement name and reader alone at the next batch', function () {
    $case = investigation();
    $w = $case->workspace;
    $source = sourceIn($w, 'Moved away');
    foreach (['2024-01-01', '2025-01-01'] as $date) {
        commentIn($w, $source, 'Orchid', attributes: ['commented_at' => $date]);
    }
    config(['retention.batch_size' => 1, 'queue.default' => 'database']);
    $batch = fn () => inWorkspace($w, fn () => (new RetainCommentsJob($w->id))->handle());
    inWorkspace($w, function () use ($w, $source, $case) {
        $w->update(['retention_months' => 1]);
        Comment::query()->whereKey($case->ids)->update(['commented_at' => '2027-03-01']);
        Theme::query()->findOrFail($case->theme)->forceFill(['named_by' => 'model', 'name' => 'Orchid', 'model_named' => true,
            'departed_source_ids' => [$source->id], 'keywords' => [['term' => 'orchid', 'weight' => 1], ['term' => 'parcel', 'weight' => 1]]])->save();
    });
    invokeTool($case, 'get_comment', ['comment_id' => $case->ids[3]])->assertOk();
    $batch();
    inWorkspace($w, function () use ($case) {
        $theme = Theme::query()->findOrFail($case->theme);
        expect($theme->departed_source_ids)->toBe([])->and($theme->name)->toBe('parcel')->and($theme->description)->toBeNull();
        ThemeExemplar::query()->create(['theme_id' => $theme->id, 'segment_id' => ThemeAssignment::query()->where('theme_id', $theme->id)->value('segment_id')]);
        $theme->update(['name' => 'New name', 'description' => 'New description', 'model_named' => true]);
    });
    invokeTool($case, 'theme_stats')->assertOk();
    expect(workUntilEmpty())->toBe(0);
    expect(everywhere('comments')->where('source_id', $source->id)->count())->toBe(0)
        ->and(everywhere('agent_runs')->value('status'))->toBe('running')
        ->and(everywhere('themes')->where('id', $case->theme)->value('name'))->toBe('New name')
        ->and(everywhere('themes')->where('id', $case->theme)->value('description'))->toBe('New description')
        ->and(everywhere('theme_exemplars')->where('theme_id', $case->theme)->count())->toBe(1);
});

it('keeps the original UTC cut-off when a queued continuation crosses midnight', function () {
    $this->travelTo(CarbonImmutable::parse('2027-05-14 01:15', 'UTC'));
    $w = actor()->workspace;
    $source = sourceIn($w);
    inWorkspace($w, fn () => $w->update(['retention_months' => 1]));
    foreach (['2027-04-12', '2027-04-13', '2027-04-14'] as $date) {
        $last = commentIn($w, $source, 'Old', attributes: ['commented_at' => $date]);
    }
    config(['retention.batch_size' => 1, 'queue.default' => 'database']);
    $this->artisan('retention:queue')->assertSuccessful();
    $jobs = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$jobs) {
        if ($event->message === 'comments.expired') {
            $jobs[] = DB::table('jobs')->pluck('reserved_at')->all();
        }
    });
    expect(workUntilEmpty(['--max-jobs' => 1]))->toBe(0);
    expect($jobs)->toBe([[null]]);
    $this->artisan('retention:queue')->assertSuccessful();
    expect(DB::table('jobs')->count())->toBe(1);
    $this->travel(1)->day();
    expect(workUntilEmpty())->toBe(0);
    expect(everywhere('comments')->pluck('id')->all())->toBe([$last->id]);
});

it('rolls a failed batch back without text and lets the other workspace finish', function () {
    $failed = actor()->workspace;
    $ok = actor()->workspace;
    foreach ([$failed, $ok] as $w) {
        inWorkspace($w, fn () => $w->update(['retention_months' => 2]));
        commentIn($w, sourceIn($w), 'sensitiveMarker', attributes: ['commented_at' => '2020-01-01']);
    }
    $off = actor()->workspace;
    commentIn($off, sourceIn($off), 'Untouched', attributes: ['commented_at' => '2020-01-01']);
    config(['queue.default' => 'database']);
    AuditEntry::creating(function ($entry) use ($failed) {
        if ($entry->action === 'comments.expired' && app(WorkspaceContext::class)->id() === $failed->id) {
            throw new RuntimeException('sensitiveMarker');
        }
    });
    $this->artisan('retention:queue')->assertSuccessful();
    expect(DB::table('jobs')->count())->toBe(2);
    expect(workUntilEmpty())->toBe(0);
    inWorkspace($ok, fn () => $ok->update(['retention_months' => null]));
    foreach ([1, 2] as $attempt) {
        $waiting = DB::table('jobs')->sole();
        expect($waiting->attempts)->toBe($attempt)->and($waiting->available_at)->toBe(now()->timestamp + 60);
        $this->artisan('retention:queue')->assertSuccessful();
        expect(DB::table('jobs')->count())->toBe(1);
        $this->travel(60)->seconds();
        expect(workUntilEmpty())->toBe(0);
    }
    expect(everywhere('comments')->orderBy('id')->pluck('workspace_id')->all())->toBe([$failed->id, $off->id])
        ->and(everywhere('audit_log')->pluck('workspace_id')->all())->toBe([$ok->id])
        ->and(DB::table('failed_jobs')->count())->toBe(1)
        ->and(json_encode([$this->logged, DB::table('failed_jobs')->get(), everywhere('audit_log')->get()]))->not->toContain('sensitiveMarker');
});

it('protects an earlier investigation whose own theme used a different source', function (string $read, bool $departed) {
    $case = investigation();
    $w = $case->workspace;
    $extra = sourceIn($w);
    inWorkspace($w, function () use ($w, $case, $extra, $read, $departed) {
        $w->update(['retention_months' => 1]);
        Comment::query()->update(['commented_at' => '2027-03-15']);
        $old = Comment::query()->findOrFail($case->ids[0]);
        if ($read === 'resumed') {
            $case->run->tracks_theme_reads = false;
            $case->run->save();
        }
        if ($read !== 'none') {
            AgentRunSource::query()->create(['agent_run_id' => $case->run->id, 'source_id' => $old->source_id]
                + ($read !== 'source only' ? ['comment_ids' => [$case->ids[1]], 'theme_ids' => []] : []));
        }
        $old->update(['source_id' => $extra->id, 'commented_at' => '2024-01-01']);
        Segment::query()->where('comment_id', $old->id)->update(['masked_text' => 'Orchid']);
        $theme = Theme::query()->findOrFail($case->theme);
        $theme->update(['keywords' => [['term' => 'orchid', 'weight' => 1]], 'description' => null]);
        if ($departed) {
            $segments = Segment::query()->where('comment_id', $old->id)->select('id');
            ThemeAssignment::query()->where('theme_id', $theme->id)->whereIn('segment_id', $segments)->delete();
            $theme->departed_source_ids = [$extra->id];
            $theme->save();
        }
        asOwner()->insert("insert into public_checkpoints.checkpoints (thread_id,checkpoint_id,checkpoint) values (?, 'a','{}')", [$case->run->id]);
        (new RetainCommentsJob($w->id))->handle();
        expect($theme->refresh()->keywords)->toBe([])
            ->and($case->run->refresh()->status)->toBe($read === 'current' ? AgentRunStatus::Running : AgentRunStatus::Cancelled)
            ->and(asOwner()->scalar('select count(*) from public_checkpoints.checkpoints'))->toBe($read === 'current' ? 1 : 0);
    });
})->with(['source only', 'none', 'resumed', 'current'])->with(['departed' => true, 'member' => false]);

it('keeps the name, examples, version and waiting draft when an ordinary member expires', function () {
    $case = investigation();
    $w = $case->workspace;
    [$before, $example] = inWorkspace($w, function () use ($w, $case) {
        $w->update(['retention_months' => 1]);
        Comment::query()->whereKey($case->ids)->update(['commented_at' => '2027-03-01']);
        Comment::query()->whereKey($case->ids[2])->update(['commented_at' => '2025-01-01']);
        $example = Segment::query()->where('comment_id', $case->ids[0])->orderBy('id')->firstOrFail()->id;
        $theme = Theme::query()->findOrFail($case->theme);
        $theme->naming_segment_ids = [$example];
        $theme->update(['named_by' => 'model', 'model_named' => true, 'keywords' => [['term' => 'parcel', 'weight' => 1]]]);
        ThemeExemplar::query()->create(['theme_id' => $theme->id, 'segment_id' => $example]);

        return [$theme->refresh()->only(['name', 'description', 'model_named', 'version', 'keywords', 'naming_segment_ids']), $example];
    });
    invokeTool($case, 'theme_stats')->assertOk();
    inWorkspace($w, function () use ($case, $w, $before, $example) {
        $run = $case->run->refresh();
        $run->status = Brief::store($run, exampleBrief($case));
        $run->save();
        (new RetainCommentsJob($w->id))->handle();
        expect(Comment::query()->find($case->ids[2]))->toBeNull()
            ->and(Theme::query()->findOrFail($case->theme)->only(array_keys($before)))->toBe($before)
            ->and(ThemeExemplar::query()->sole()->segment_id)->toBe($example)
            ->and($run->refresh()->status)->toBe(AgentRunStatus::AwaitingApproval)
            ->and(Draft::query()->sole()->status)->toBe('pending')
            ->and(AgentRunSource::query()->sole()->comment_ids)->toEqualCanonicalizing(array_slice($case->ids, 0, 2))
            ->and(AgentRunSource::query()->sole()->theme_ids)->toBe([]);
    });
});

it('distinguishes the inputs to theme text from the examples the model chose', function (string $why) {
    $case = investigation();
    $w = $case->workspace;
    $unknown = in_array($why, ['old name', 'missing word'], true);
    inWorkspace($w, function () use ($w, $case, $why) {
        $w->update(['retention_months' => 1]);
        Comment::query()->whereKeyNot($case->ids[0])->update(['commented_at' => '2027-03-01']);
        $old = Segment::query()->where('comment_id', $case->ids[0])->orderBy('id')->firstOrFail();
        $old->update(['masked_text' => 'Orchid']);
        $example = Segment::query()->where('comment_id', $case->ids[1])->orderBy('id')->firstOrFail()->id;
        $theme = Theme::query()->findOrFail($case->theme);
        $theme->naming_segment_ids = match ($why) {
            'old name' => null,
            'input', 'description' => [$example, $old->id],
            default => [$example],
        };
        $terms = match ($why) {
            'keyword' => ['orchid', 'parcel'],
            'missing word' => ['absent', 'parcel'],
            default => ['parcel'],
        };
        $theme->update(['named_by' => $why === 'description' ? 'person' : 'model', 'model_named' => true,
            'keywords' => array_map(fn ($term) => ['term' => $term, 'weight' => 1], $terms)]);
        ThemeExemplar::query()->create(['theme_id' => $theme->id, 'segment_id' => $example]);
    });
    invokeTool($case, 'theme_stats')->assertOk();
    inWorkspace($w, function () use ($w, $case, $why, $unknown) {
        $read = AgentRunSource::query()->sole();
        expect($read->theme_ids)->toBe($unknown ? [$case->theme] : [])
            ->and(in_array($case->ids[0], $read->comment_ids, true))->toBe(! $unknown);
        (new RetainCommentsJob($w->id))->handle();
        $theme = Theme::query()->findOrFail($case->theme);
        expect($theme->name)->toBe($why === 'description' ? 'Delivery North' : 'parcel')
            ->and($theme->description)->toBeNull()->and($theme->naming_segment_ids)->toBeNull()
            ->and($theme->model_named)->toBeFalse()->and(ThemeExemplar::query()->count())->toBe(0)
            ->and($case->run->refresh()->status)->toBe(AgentRunStatus::Cancelled);
    });
})->with(['input', 'keyword', 'description', 'old name', 'missing word']);

it('remembers the first name after the model replaces it', function () {
    $case = investigation();
    $w = $case->workspace;
    inWorkspace($w, function () use ($w, $case) {
        $w->update(['retention_months' => 1]);
        Comment::query()->whereKeyNot($case->ids[0])->update(['commented_at' => '2027-03-01']);
        $theme = Theme::query()->findOrFail($case->theme);
        $theme->naming_segment_ids = [Segment::query()->where('comment_id', $case->ids[0])->min('id')];
        $theme->update(['named_by' => 'model', 'model_named' => true]);
    });
    invokeTool($case, 'get_comment', ['comment_id' => $case->ids[1]])->assertOk()->assertJsonPath('data.themes.0.name', 'Delivery North');
    inWorkspace($w, function () use ($case, $w) {
        $theme = Theme::query()->findOrFail($case->theme);
        $theme->naming_segment_ids = [Segment::query()->where('comment_id', $case->ids[2])->min('id')];
        $theme->update(['name' => 'Replacement', 'description' => 'Different words']);
        (new RetainCommentsJob($w->id))->handle();
        expect($theme->refresh()->name)->toBe('Replacement')->and($theme->description)->toBe('Different words')
            ->and($case->run->refresh()->status)->toBe(AgentRunStatus::Cancelled);
    });
});

it('cancels the reader of a keyword name even when a newer member now holds the word', function () {
    $case = investigation();
    $w = $case->workspace;
    inWorkspace($w, function () use ($w, $case) {
        $w->update(['retention_months' => 1]);
        Comment::query()->whereKeyNot($case->ids[0])->update(['commented_at' => '2027-03-01']);
        Segment::query()->where('comment_id', $case->ids[0])->update(['masked_text' => 'Orchid']);
        Theme::query()->whereKey($case->theme)->update(['name' => 'orchid', 'description' => null, 'named_by' => 'model',
            'keywords' => [['term' => 'orchid', 'weight' => 1]]]);
    });
    invokeTool($case, 'get_comment', ['comment_id' => $case->ids[1]])->assertOk()->assertJsonPath('data.themes.0.name', 'orchid');
    $new = segmentIn($w, 'Orchid', axis(0));
    stubAnalyst(fn () => grouped([[(string) $new, (string) $case->theme]]));
    groupIn($w);
    inWorkspace($w, function () use ($w, $case, $new) {
        expect(ThemeAssignment::query()->where('segment_id', $new)->value('theme_id'))->toBe($case->theme);
        (new RetainCommentsJob($w->id))->handle();
        $theme = Theme::query()->findOrFail($case->theme);
        expect($theme->name)->toBe('orchid')->and($theme->keyword_segment_ids)->toBe([$new])
            ->and($case->run->refresh()->status)->toBe(AgentRunStatus::Cancelled);
    });
});

it('follows a naming segment through an edit, an unrelated batch and deletion', function (string $edit, string $deletion) {
    $case = investigation();
    $w = $case->workspace;
    $extra = sourceIn($w);
    $unrelated = commentIn($w, $extra, 'Earlier', attributes: ['commented_at' => '2024-01-01']);
    $segment = inWorkspace($w, function () use ($w, $case, $extra) {
        $w->update(['retention_months' => 1]);
        Comment::query()->whereKey($case->ids)->update(['commented_at' => '2027-03-01']);
        Comment::query()->whereKey($case->ids[2])->update(['source_id' => $extra->id]);
        $segment = Segment::query()->where('comment_id', $case->ids[2])->sole()->id;
        $theme = Theme::query()->findOrFail($case->theme);
        $theme->naming_segment_ids = [$segment];
        $theme->update(['named_by' => 'model', 'model_named' => true]);

        return $segment;
    });
    invokeTool($case, 'theme_stats')->assertOk();
    $url = themeUrl($case->owner, $case->theme);
    $versions = fn () => inWorkspace($w, fn () => Theme::query()->pluck('version', 'id'));
    if ($edit === 'rename') {
        stubBridge();
        call($case->owner->token, 'POST', $url.'/rename', ['version' => $versions()[$case->theme], 'name' => 'Personal label'])->assertOk();
    } else {
        $current = $versions();
        $target = ['into' => $case->other, 'into_version' => $current[$case->other]];
        $body = match ($edit) {
            'merge' => $target,
            'move' => $target + ['segments' => [$segment]],
            'split' => ['groups' => [[$segment]]],
        };
        call($case->owner->token, 'POST', $url.'/'.$edit, ['version' => $current[$case->theme]] + $body)->assertOk();
    }
    inWorkspace($w, function () use ($w, $case, $segment, $edit, $extra, $unrelated) {
        (new RetainCommentsJob($w->id))->handle();
        $theme = Theme::query()->findOrFail($case->theme);
        expect(Comment::query()->find($unrelated->id))->toBeNull()
            ->and($theme->naming_segment_ids)->toBe([$segment])->and($theme->description)->toBe('Delay North')
            ->and($case->run->refresh()->status)->toBe(AgentRunStatus::Running)
            ->and(AgentRunSource::query()->where('source_id', $extra->id)->sole()->comment_ids)->toBe([$case->ids[2]]);
        if ($edit !== 'rename') {
            expect($theme->departed_source_ids)->toContain($extra->id)
                ->and(ThemeAssignment::query()->where('segment_id', $segment)->sole()->theme_id)->not->toBe($theme->id);
        }
    });
    if ($deletion === 'source') {
        call($case->owner->token, 'DELETE', "api/v1/workspaces/{$w->id}/sources/{$extra->id}")->assertNoContent();
    } else {
        inWorkspace($w, function () use ($w, $case) {
            Comment::query()->whereKey($case->ids[2])->update(['commented_at' => '2024-01-01']);
            (new RetainCommentsJob($w->id))->handle();
        });
    }
    inWorkspace($w, function () use ($case, $edit, $extra) {
        $theme = Theme::query()->findOrFail($case->theme);
        expect($theme->name)->toBe($edit === 'rename' ? 'Personal label' : 'Unnamed theme')
            ->and($theme->description)->toBeNull()->and($theme->naming_segment_ids)->toBeNull()
            ->and($theme->departed_source_ids)->not->toContain($extra->id)
            ->and($case->run->refresh()->status)->toBe(AgentRunStatus::Cancelled);
    });
})->with(['move', 'merge', 'split', 'rename'])->with(['batch', 'source']);

it('records the source of every keyword a model saw when naming a related theme', function (string $description, bool $recent) {
    $case = investigation();
    $w = $case->workspace;
    $extra = sourceIn($w);
    $input = commentIn($w, $extra, 'Recent', attributes: ['commented_at' => '2027-03-01']);
    inWorkspace($w, function () use ($w, $case, $input, $description, $recent) {
        $w->update(['retention_months' => 1]);
        Comment::query()->whereKeyNot($case->ids[0])->update(['commented_at' => '2027-03-01']);
        $segment = Segment::query()->create(['comment_id' => $input->id, 'ordinal' => 0, 'start_offset' => 0, 'end_offset' => 6, 'masked_text' => 'Recent']);
        ThemeAssignment::query()->create(['theme_id' => $case->other, 'segment_id' => $segment->id,
            'analysis_run_id' => ThemeAssignment::query()->firstOrFail()->analysis_run_id]);
        $theme = Theme::query()->findOrFail($case->other);
        $theme->naming_segment_ids = [$segment->id];
        $theme->update(['model_named' => true, 'description' => $description,
            'keywords' => [['term' => $recent ? 'recent' : 'parcel', 'weight' => 1]]]);
    });
    invokeTool($case, 'related_themes')->assertOk()->assertJsonCount(1, 'data');
    inWorkspace($w, function () use ($w, $case, $input, $recent) {
        $reads = AgentRunSource::query()->get();
        expect($reads->pluck('comment_ids')->flatten()->all())->toEqualCanonicalizing($recent ? [$input->id] : [$case->ids[0], $input->id])
            ->and($reads->pluck('theme_ids')->flatten()->all())->toBe([]);
        (new RetainCommentsJob($w->id))->handle();
        expect(Theme::query()->findOrFail($case->other)->description === null)->toBe(! $recent)
            ->and($case->run->refresh()->status)->toBe($recent ? AgentRunStatus::Running : AgentRunStatus::Cancelled);
    });
})->with([
    'repeated keyword' => ['Parcel issues', false], 'inflected keyword' => ['Parcels go missing', false],
    'recent keyword' => ['Parcel issues', true],
]);

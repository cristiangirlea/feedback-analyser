<?php

use App\Enums\Role;
use App\Imports\SourceDeletion;
use App\Investigations\InvestigationMarkdown;
use App\Jobs\InvestigationJob;
use App\Models\Alert;
use App\Models\AnalysisRun;
use App\Models\Comment;
use App\Models\Draft;
use App\Models\Segment;
use App\Models\Source;
use App\Models\Theme;
use App\Models\ThemeAssignment;
use App\Support\WorkspaceLocks;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\Autolink\AutolinkExtension;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\Footnote\FootnoteExtension;
use League\CommonMark\Extension\Strikethrough\StrikethroughExtension;
use League\CommonMark\Extension\Table\TableExtension;
use League\CommonMark\MarkdownConverter;

require_once __DIR__.'/../Support/tools.php';

beforeEach(function () {
    $this->artisan('migrate', ['--database' => 'migration'])->assertSuccessful();
    $this->case = investigation();
    $this->editor = actor(Role::Editor, $this->case->workspace);
    $this->base = 'api/v1/workspaces/'.$this->case->workspace->id;
    $this->logs = [];
    Event::listen(MessageLogged::class, function ($event) {
        $this->logs[] = [$event->message, $event->context];
    });
    inWorkspace($this->case->workspace, fn () => $this->case->run->delete());
    $this->travelTo(now()->startOfSecond());
});

afterEach(function () {
    asOwner()->statement('truncate table users, workspaces, models, jobs, failed_jobs restart identity cascade');
});

function processInvestigation(int $id): void
{
    $workspace = test()->case->workspace;
    foreach ([1, 2] as $step) {
        test()->travel(11)->seconds();
        inWorkspace($workspace, fn () => app()->call([new InvestigationJob($workspace->id, $id), 'handle']));
    }
}

function requestReview(bool $extraQuote = false): string
{
    $case = test()->case;
    $brief = exampleBrief($case);
    if ($extraQuote) {
        $brief['evidence'][] = ['comment_id' => $case->ids[0], 'quote' => '[PERSON]'];
    }
    test()->analyst = stubAnalyst(fn ($input) => match ($input['decision'] ?? null) {
        'approved' => ['outcome' => 'approved', 'brief' => ['text' => $input['text']] + $brief],
        'rejected' => ['outcome' => 'rejected'],
        default => ['outcome' => 'awaiting_approval', 'brief' => $brief],
    });
    $alert = inWorkspace($case->workspace, fn () => Alert::query()->sole()->id);
    $response = call(test()->editor->token, 'POST', test()->base."/themes/{$case->theme}/investigations", ['alert_id' => $alert]);
    $id = $response->assertCreated()->assertJsonPath('data.status', 'queued')->assertJsonPath('data.draft', null)
        ->assertJsonPath('data.alert_id', $alert)->assertJsonPath('data.alert_week', '2026-01-05')->json('data.id');
    processInvestigation($id);

    return test()->base.'/investigations/'.$id;
}

it('takes a saved revision through the analyst and gates downloads on its final answer', function (string $action) {
    $case = $this->case;
    $url = requestReview(extraQuote: true);
    $id = (int) basename($url);
    $owner = $case->owner->token;
    $pending = call($owner, 'GET', $url)->assertOk()->assertJsonPath('data.status', 'awaiting_approval')
        ->assertJsonPath('data.draft.revision', 1)->assertJsonPath('data.draft.doubt', false)
        ->assertJsonPath('data.draft.figures.first.from', '2025-12-08')->assertJsonCount(3, 'data.draft.evidence')
        ->assertJsonPath('data.draft.evidence.0.date', '2026-01-04T23:59:59Z')
        ->assertJsonPath('data.draft.evidence.0.rating', 1)->json('data');
    $changes = [
        'revision' => 1, 'type' => 'help_article', 'text' => "Contact Ada Lovelace\n\nTomorrow",
        'changed' => 'Ask Ada Lovelace', 'cause_guess' => 'Maybe Ada Lovelace',
        'evidence' => [['comment_id' => $case->ids[0], 'quote' => 'Parcel'], ['comment_id' => $case->ids[2], 'quote' => 'North 2']],
    ];
    stubBridge($transport);
    $transport->beforeSend(fn () => expect(DB::transactionLevel())->toBe(0));
    $saved = call($this->editor->token, 'PATCH', $url.'/draft', $changes)->assertOk()
        ->assertJsonPath('data.draft.revision', 2)->assertJsonPath('data.draft.type', 'help_article')
        ->assertJsonPath('data.draft.text', "Contact [PER]\n\nTomorrow")->assertJsonPath('data.draft.changed', 'Ask [PER]')
        ->assertJsonPath('data.draft.cause_guess', 'Maybe [PER]')->assertJsonPath('data.draft.evidence.1.quote', 'North 2')
        ->assertJsonCount(2, 'data.draft.evidence')->assertJsonPath('data.draft.evidence.0.quote', 'Parcel')
        ->assertJsonPath('data.draft.evidence.1.date', null)->json('data.draft');
    foreach (['approve', 'reject'] as $path) {
        call($owner, 'POST', $url.'/'.$path, ['revision' => 2, 'text' => 'Unstored'])->assertUnprocessable()->assertExactJson(['code' => 'invalid_fields']);
    }
    call($owner, 'GET', $url.'/export')->assertConflict();
    $decision = $action === 'approve' ? 'approved' : 'rejected';
    call($owner, 'POST', $url.'/'.$action, ['revision' => 2])->assertOk()
        ->assertJsonPath('data.status', 'running')->assertJsonPath('data.decision', $decision)
        ->assertJsonPath('data.draft.status', $decision)->assertJsonPath('data.draft.reviewer.id', $case->owner->user->id);
    call($owner, 'GET', $url.'/export')->assertConflict()->assertExactJson(['code' => 'not_approved']);
    expect($this->analyst->inputs)->toHaveCount(1);
    processInvestigation($id);
    $final = call($owner, 'GET', $url)->assertOk()->assertJsonPath('data.status', $decision)
        ->assertJsonPath('data.started_at', $pending['started_at'])->assertJsonPath('data.decided_by.id', $case->owner->user->id)
        ->assertJsonPath('data.started_by.id', $this->editor->user->id)->json('data');
    expect($this->analyst->inputs[1])->toBe(['run_id' => $id, 'decision' => $decision] + ($action === 'approve' ? ['text' => $saved['text']] : []));
    foreach (['text', 'type', 'changed', 'cause_guess', 'figures', 'evidence', 'revision'] as $key) {
        expect($final['draft'][$key])->toBe($saved[$key]);
    }
    expect($final['draft']['reviewed_at'])->not->toBeNull();
    $audit = everywhere('audit_log')->get();
    expect($audit->pluck('action')->all())->toContain('investigation.edited', 'investigation.'.$action, 'investigation.'.$decision);
    $recorded = json_encode([$audit, $this->logs, DB::table('jobs')->get()], JSON_THROW_ON_ERROR);
    foreach (['Ada Lovelace', 'Contact', 'Parcel', 'Review deliveries', 'More delays', 'Possibly a shortage', 'North 2', 'Ask [PER]', 'Maybe [PER]'] as $private) {
        expect(strtolower($recorded))->not->toContain(strtolower($private));
    }
    foreach (['json' => 'json', 'markdown' => 'md'] as $format => $ext) {
        $download = call($owner, 'GET', $url.'/export?format='.$format);
        if ($action === 'reject') {
            $download->assertConflict()->assertExactJson(['code' => 'not_approved']);

            continue;
        }
        $download->assertOk()->assertDownload("investigation-{$id}.{$ext}")->assertHeader('X-Content-Type-Options', 'nosniff');
        expect($download->headers->get('Cache-Control'))->toContain('no-store', 'no-cache');
        if ($format === 'json') {
            $download->assertJsonPath('draft.text', $saved['text'])->assertJsonPath('started_by', $this->editor->user->id)
                ->assertJsonPath('draft.reviewer', $case->owner->user->id)->assertJsonPath('draft.reviewed_at', $final['draft']['reviewed_at']);
            expect($download->getContent())->not->toContain($case->owner->user->name)
                ->not->toContain($this->editor->user->name);
        }
    }
})->with(['approve', 'reject']);

it('refuses invalid changes without storing any of them', function (string $error) {
    $url = requestReview();
    $case = $this->case;
    $body = ['revision' => 1, 'type' => 'reply_template'];
    $rows = exampleBrief($case)['evidence'];
    $other = investigation('South');
    $bridge = stubBridge();
    $code = 'invalid_fields';
    $status = 422;
    if (in_array($error, ['changed quote', 'foreign', 'other theme', 'whitespace'], true)) {
        $code = 'invalid_quote';
        $rows[1] = match ($error) {
            'foreign' => ['comment_id' => $other->ids[0], 'quote' => 'Parcel South'],
            'other theme' => ['comment_id' => $case->ids[3], 'quote' => 'Parcel North 3'],
            'whitespace' => ['comment_id' => $case->ids[1], 'quote' => ' Parcel North 1 '],
            default => ['comment_id' => $case->ids[1], 'quote' => 'Changed words'],
        };
        $body['evidence'] = $rows;
    } elseif ($error === 'one comment') {
        $code = 'invalid_evidence';
        $body['evidence'] = [$rows[0], $rows[0]];
    } elseif ($error === 'mask') {
        $code = 'masking_failed';
        $status = 503;
        $bridge->otherwise('refuse');
        $body['text'] = 'Private attempt';
    } elseif ($error === 'address') {
        $code = 'invalid_brief';
        $body['cause_guess'] = 'https://example.invalid';
    } else {
        $body[$error] = exampleBrief($case)[$error];
    }
    if ($error === 'other theme') {
        inWorkspace($case->workspace, function () use ($case) {
            $segment = Segment::query()->create(['comment_id' => $case->ids[3], 'ordinal' => 0, 'start_offset' => 0, 'end_offset' => 6, 'masked_text' => 'Parcel']);
            ThemeAssignment::query()->create(['segment_id' => $segment->id, 'theme_id' => $case->other, 'analysis_run_id' => AnalysisRun::query()->sole()->id]);
        });
    }
    $before = everywhere('drafts')->get()->toJson();
    call($case->owner->token, 'PATCH', $url.'/draft', $body)->assertStatus($status)
        ->assertExactJson(['code' => $code] + match ($code) {
            'invalid_quote' => ['index' => 1],
            'invalid_brief' => ['field' => 'cause_guess'],
            default => [],
        });
    expect(everywhere('drafts')->get()->toJson())->toBe($before)
        ->and(everywhere('audit_log')->where('action', 'investigation.edited')->count())->toBe(0);
    $recorded = json_encode([$this->logs, everywhere('audit_log')->get()], JSON_THROW_ON_ERROR);
    foreach (['Changed words', 'Private attempt', 'Parcel South'] as $private) {
        expect(strtolower($recorded))->not->toContain(strtolower($private));
    }
})->with(['changed quote', 'foreign', 'other theme', 'whitespace', 'one comment', 'mask', 'address', 'doubt', 'figures']);

it('allows an earlier citation to stay through edit and approval after reassignment', function () {
    $case = $this->case;
    $url = requestReview();
    inWorkspace($case->workspace, function () use ($case) {
        $segments = Segment::query()->where('comment_id', $case->ids[1])->select('id');
        ThemeAssignment::query()->whereIn('segment_id', $segments)->update(['theme_id' => $case->other]);
    });
    call($this->editor->token, 'PATCH', $url.'/draft', ['revision' => 1, 'evidence' => exampleBrief($case)['evidence']])
        ->assertOk()->assertJsonPath('data.draft.revision', 2);
    call($this->editor->token, 'POST', $url.'/approve', ['revision' => 2])->assertOk();
});

it('describes agreement between comments in Markdown', function () {
    $url = requestReview();
    $data = call($this->editor->token, 'GET', $url)->assertOk()->json('data');
    expect(InvestigationMarkdown::render($data))->toContain('The figures show no clear disagreement.');
    $data['draft']['doubt'] = true;
    expect(InvestigationMarkdown::render($data))->toContain('The comments disagree: some are negative and some are not.');
});

it('rechecks the stored quotes on approval and allows rejection after a comment disappears', function () {
    $url = requestReview();
    $case = $this->case;
    inWorkspace($case->workspace, fn () => Comment::query()->whereKey($case->ids[1])->delete());
    call($case->owner->token, 'POST', $url.'/approve', ['revision' => 1])->assertUnprocessable()->assertExactJson(['code' => 'invalid_quote', 'index' => 1]);
    expect(everywhere('drafts')->value('status'))->toBe('pending');
    call($case->owner->token, 'POST', $url.'/reject', ['revision' => 1])->assertOk();
});

it('lists newest first and counts the whole pending queue independently of the page and filter', function () {
    $case = $this->case;
    $owner = $case->owner->token;
    $pending = requestReview();
    $start = $this->base."/themes/{$case->other}/investigations";
    $alert = inWorkspace($case->workspace, fn () => Alert::query()->sole()->id);
    call($owner, 'POST', $start, ['alert_id' => $alert])->assertNotFound();
    $latest = call($owner, 'POST', $start)->assertCreated()->assertJsonPath('data.alert_id', null)->json('data.id');
    call($owner, 'POST', $start)->assertConflict()->assertExactJson(['code' => 'investigation_in_progress']);
    call($owner, 'POST', $this->base."/themes/{$case->merged}/investigations")->assertConflict()->assertExactJson(['code' => 'theme_closed']);
    $url = $this->base.'/investigations?per_page=1';
    $page = call($owner, 'GET', $url)->assertOk()->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $latest)->assertJsonPath('meta.total', 2)->assertJsonPath('meta.awaiting_approval', 1);
    $last = call($owner, 'GET', $url.'&cursor='.$page->json('meta.next_cursor'))->assertOk()
        ->assertJsonPath('data.0.id', (int) basename($pending))->assertJsonPath('meta.next_cursor', null)->assertJsonMissingPath('data.0.draft');
    expect($last->getContent())->not->toContain('Parcel')->not->toContain('Review deliveries')->not->toContain('quote');
    call($owner, 'GET', $url.'&status=queued')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('meta.awaiting_approval', 1);
    call($owner, 'GET', $url.'&status=awaiting_approval')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data', $last->json('data'));
    call($owner, 'GET', $url.'&status=other')->assertUnprocessable()->assertExactJson(['code' => 'invalid_status']);
    call($owner, 'GET', $url.'&cursor=other')->assertUnprocessable();
    call($owner, 'GET', $pending.'/export?format=html')->assertUnprocessable()->assertExactJson(['code' => 'invalid_format']);
});

it('rejects malformed writes and a decision that would compete with a new run', function () {
    $url = requestReview();
    $token = $this->editor->token;
    $start = $this->base.'/themes/'.$this->case->theme.'/investigations';
    foreach ([
        ['POST', $start, ['alert_id' => '1'], 'invalid_alert'],
        ['POST', $start, ['extra' => 1], 'invalid_fields'],
        ['PATCH', $url.'/draft', ['revision' => 1], 'invalid_fields'],
        ['PATCH', $url.'/draft', ['revision' => 1, 'text' => []], 'invalid_brief', ['field' => 'text']],
        ['PATCH', $url.'/draft', ['revision' => 1, 'type' => 'email'], 'invalid_brief', ['field' => 'type']],
        ['POST', $url.'/approve', ['revision' => '1'], 'invalid_revision'],
        ['POST', $url.'/reject', ['revision' => 0], 'invalid_revision'],
    ] as $attempt) {
        [$method, $path, $body, $code] = $attempt;
        call($token, $method, $path, $body)->assertUnprocessable()->assertExactJson(['code' => $code] + ($attempt[4] ?? []));
    }
    call($token, 'POST', $start)->assertCreated();
    call($token, 'POST', $url.'/approve', ['revision' => 1])->assertConflict()->assertExactJson(['code' => 'investigation_in_progress']);
    call($token, 'GET', $url)->assertOk()->assertJsonPath('data.decision', null)
        ->assertJsonPath('data.draft.status', 'pending')->assertJsonPath('data.draft.revision', 1);
});

it('distinguishes a stale review from a finished review and hides foreign ids', function () {
    $url = requestReview();
    $token = $this->editor->token;
    $outside = investigation('South');
    $changes = ['revision' => 1, 'type' => 'help_article'];
    call($token, 'PATCH', $url.'/draft', $changes)->assertOk();
    $routes = [['PATCH', '/draft', $changes], ['PATCH', '/draft', ['revision' => 1, 'text' => 'Stale text']], ['POST', '/approve', ['revision' => 1]], ['POST', '/reject', ['revision' => 1]]];
    foreach ($routes as [$method, $path, $body]) {
        call($token, $method, $url.$path, $body)->assertConflict()->assertExactJson(['code' => 'stale_revision', 'revision' => 2]);
    }
    call($token, 'POST', $url.'/approve', ['revision' => 2])->assertOk();
    foreach ($routes as [$method, $path, $body]) {
        call($token, $method, $url.$path, $body)->assertConflict()->assertExactJson(['code' => 'not_awaiting_approval']);
    }
    foreach ([...$routes, ['GET', '', []], ['GET', '/export', []]] as [$method, $path, $body]) {
        $base = $this->base.'/investigations/';
        $missing = call($token, $method, $base.'999999'.$path, $body)->assertNotFound();
        $foreign = call($token, $method, $base.$outside->run->id.$path, $body)->assertNotFound();
        expect($foreign->getContent())->toBe($missing->getContent());
    }
});

it('keeps a private analyst failure out of the run, response, audit and logs', function () {
    $case = $this->case;
    $private = 'Private words of the model';
    stubAnalyst(fn () => ['outcome' => 'failed', 'reason' => $private]);
    $id = call($case->owner->token, 'POST', $this->base."/themes/{$case->theme}/investigations")->assertCreated()->json('data.id');
    processInvestigation($id);
    $response = call($case->owner->token, 'GET', $this->base.'/investigations/'.$id)->assertOk()->assertJsonPath('data.reason', 'invalid_answer');
    expect(json_encode([$this->logs, everywhere('audit_log')->get(), $response->json()]))->not->toContain($private);
});

it('renders every free field literally under CommonMark including tables and autolinks', function () {
    $case = $this->case;
    $url = requestReview();
    call($case->owner->token, 'POST', $url.'/approve', ['revision' => 1])->assertOk();
    processInvestigation((int) basename($url));
    $trap = <<<'TEXT'
# Heading
![image](img) [link](url) [ref]
[ref]: /target

| head | cell |
| ---- | ---- |
| row | 123 |

- list
> quote
    code
```html
<b>html</b>
```
https://a.test www.a.test user@a.test
[^1]
[^1]: note
1. first
2) second
+ plus

---
two  spaces and an end 
	tab
===
~~struck~~ $20 or 30$
: term
&amp; **bold** 猫
TEXT;
    $quote = "\n\r\n ".$trap."\n````\n\r".'tail \\';
    inWorkspace($case->workspace, function () use ($case, $trap, $quote) {
        Theme::query()->whereKey($case->theme)->update(['name' => mb_substr($trap, 0, 255)]);
        $draft = Draft::query()->sole();
        $brief = $draft->brief;
        $brief['changed'] = $brief['cause_guess'] = $draft->text = $trap;
        foreach ($brief['evidence'] as $index => $citation) {
            $brief['evidence'][$index]['quote'] = $quote;
            Comment::query()->whereKey($citation['comment_id'])->update(['masked_text' => $quote]);
        }
        $draft->brief = $brief;
        $draft->save();
    });
    $environment = new Environment;
    foreach ([new CommonMarkCoreExtension, new TableExtension, new AutolinkExtension, new FootnoteExtension, new StrikethroughExtension] as $extension) {
        $environment->addExtension($extension);
    }
    $markdown = call($case->owner->token, 'GET', $url.'/export?format=markdown')->assertOk()->getContent();
    $html = (new MarkdownConverter($environment))->convert($markdown)->getContent();
    preg_match_all('~<h[12]>(.*?)</h[12]>~', $html, $headings);
    expect($headings[1])->toBe(['Investigation '.basename($url), 'What changed', 'Possible cause', 'Action', 'Figures', 'Evidence']);
    preg_match_all('~<pre><code>(.*?)\n</code></pre>~s', $html, $blocks);
    $decode = fn ($value) => html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $lines = fn ($value) => str_replace(["\r\n", "\r"], "\n", $value);
    expect(array_map($decode, $blocks[1]))->toBe([mb_substr($trap, 0, 255), $lines($quote), $lines($quote)]);
    expect(preg_replace('~</?(?:h1|h2|p|pre|code)>|<br />~', '', $html))->not->toContain('<');
    preg_match_all('~<p>(.*?)</p>~s', $html, $paragraphs);
    $texts = array_map(fn ($value) => html_entity_decode(str_replace("<br />\n", "\n", $value), ENT_QUOTES | ENT_HTML5, 'UTF-8'), $paragraphs[1]);
    expect(array_keys($texts, $trap, true))->toBe([1, 2, 4]);
});

it('writes ordinary text into the document as a person would read it', function () {
    $case = $this->case;
    $url = requestReview();
    stubBridge();
    $text = "Dear customer,\n\nWe're sorry: the parcel was late (twice). 20% is refunded - about $30.";
    call($case->owner->token, 'PATCH', $url.'/draft', ['revision' => 1, 'type' => 'reply_template', 'text' => $text])->assertOk();
    call($case->owner->token, 'POST', $url.'/approve', ['revision' => 2])->assertOk();
    processInvestigation((int) basename($url));
    $markdown = call($case->owner->token, 'GET', $url.'/export?format=markdown')->assertOk()->getContent();
    expect($markdown)->toContain("\n\nReply template.\n\n".str_replace("\n", "\\\n", $text)."\n\n")
        ->toContain('mentions ', '%.')->not->toContain('&#');
});

it('keeps a masked name with a bracket after it and still refuses a link', function () {
    $url = requestReview();
    stubBridge();
    $edit = fn ($revision, $text) => call($this->editor->token, 'PATCH', $url.'/draft', ['revision' => $revision, 'text' => $text]);
    $edit(1, 'Ask Ada Lovelace (depot manager) to call back')->assertOk()->assertJsonPath('data.draft.text', 'Ask [PER] (depot manager) to call back');
    foreach (['[label](page)', '[Ada Lovelace](https://a.test)', 'Ada Lovelace (www.a.test)'] as $link) {
        $edit(2, $link)->assertUnprocessable()->assertExactJson(['code' => 'invalid_brief', 'field' => 'text']);
    }
});

it('refuses an edit whose source was deleted while its text was being masked', function () {
    $case = $this->case;
    $url = requestReview();
    stubBridge($transport);
    $deleted = false;
    $transport->beforeSend(function () use (&$deleted, $case) {
        if (! $deleted) {
            $deleted = true;
            $source = everywhere('comments')->where('id', $case->ids[0])->value('source_id');
            DB::transaction(function () use ($case, $source) {
                app(WorkspaceLocks::class)->workspace();
                app(SourceDeletion::class)->delete(Source::query()->lockForUpdate()->findOrFail($source), $case->owner->user->id);
            });
        }
    });
    call($this->editor->token, 'PATCH', $url.'/draft', ['revision' => 1, 'text' => 'Late words', 'evidence' => exampleBrief($case)['evidence']])
        ->assertConflict()->assertExactJson(['code' => 'not_awaiting_approval']);
    $draft = everywhere('drafts')->get()->sole();
    expect($deleted)->toBeTrue()->and($draft->status)->toBe('cancelled')->and($draft->text)->toBe('Review deliveries')
        ->and($draft->revision)->toBe(1)->and(array_column(json_decode($draft->brief, true)['evidence'], 'quote'))->toBe([null, null])
        ->and(everywhere('agent_runs')->value('status'))->toBe('cancelled');
});

it('still offers the approved draft when the run fails after the decision', function (string $action) {
    $url = requestReview();
    $token = $this->editor->token;
    call($token, 'POST', $url.'/'.$action, ['revision' => 1])->assertOk();
    call($token, 'GET', $url.'/export')->assertConflict();
    $this->travel(2)->days();
    $id = (int) basename($url);
    inWorkspace($this->case->workspace, fn () => app()->call([new InvestigationJob($this->case->workspace->id, $id), 'handle']));
    call($token, 'GET', $url)->assertOk()->assertJsonPath('data.status', 'failed');
    $download = call($token, 'GET', $url.'/export');
    $action === 'approve' ? $download->assertOk()->assertJsonPath('draft.text', 'Review deliveries')
        : $download->assertConflict()->assertExactJson(['code' => 'not_approved']);
})->with(['approve', 'reject']);

it('saves other fields while the masking is out, also when a client sends the unchanged texts along', function () {
    $url = requestReview();
    stubBridge()->otherwise('refuse');
    $draft = call($this->editor->token, 'GET', $url)->assertOk()->json('data.draft');
    $body = ['revision' => 1, 'type' => 'internal_ticket'] + array_intersect_key($draft, array_flip(['text', 'changed', 'cause_guess']));
    call($this->editor->token, 'PATCH', $url.'/draft', $body)->assertOk()->assertJsonPath('data.draft.type', 'internal_ticket')->assertJsonPath('data.draft.revision', 2);
    call($this->editor->token, 'PATCH', $url.'/draft', ['revision' => 2, 'changed' => 'New words'] + $body)->assertStatus(503)->assertExactJson(['code' => 'masking_failed']);
});

it('logs the class alone when a draft write fails with private text', function () {
    $url = requestReview();
    Draft::saving(fn (Draft $draft) => throw new RuntimeException($draft->text.' '.$draft->brief['evidence'][0]['quote']));
    call($this->editor->token, 'PATCH', $url.'/draft', ['revision' => 1, 'type' => 'help_article'])->assertStatus(500);
    expect($this->logs)->toBe([['An investigation request failed.', ['exception' => RuntimeException::class]]])
        ->and(everywhere('drafts')->value('revision'))->toBe(1);
});

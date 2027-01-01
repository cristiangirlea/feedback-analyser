<?php

use App\Bridge\BridgeCalls;
use App\Embedding\EmbeddingProcessor;
use App\Enums\Role;
use App\Masking\MaskingClock;
use App\Models\RegisteredModel;
use App\Search\AskCorpus;
use App\Search\AskSearch;
use App\Search\BridgeReranker;
use App\Search\CommentCorpus;
use App\Support\WorkspaceContext;
use Citable\Retrieval\Exceptions\LimitOutOfBounds;
use Citable\Retrieval\Exceptions\RerankFailed;
use Citable\Retrieval\Mode;
use Citable\Retrieval\Operator;
use Citable\Retrieval\QueryVector;
use Citable\Retrieval\Ranking\FusionVersion;
use Citable\Retrieval\Ranking\RankingRegistry;
use Citable\Retrieval\Rerank\Candidate;
use Citable\Retrieval\Rerank\Reranker;
use Citable\Retrieval\Retriever;
use Citable\Retrieval\Scope;
use Citable\Retrieval\SearchRequest;
use Citable\Retrieval\SearchResult;
use Citable\Retrieval\Settings;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PhpAiBridge\Client;
use Tests\Support\StillClock;
use Tests\Support\StubBridge;

/*
 * Ask's retrieval step against the real database and the stub bridge: the fused search with and
 * without reranking, the record of each, a bridge that fails while reranking, and what the bridge
 * is sent. The embedding stage stores the vectors the search reads.
 */

const ASK_QUESTION = 'Was the parcel late?';

// Words found only in the comments' text, so a copy of a text anywhere would show.
const ASK_MARKERS = ['quokka', 'pangolin', 'axolotl', 'wombat', 'numbat'];

beforeEach(function () {
    $this->editor = actor(Role::Editor);
    $this->workspace = $this->editor->workspace->id;
    $source = $this->source = sourceIn($this->editor->workspace);
    $this->bridge = stubBridge($transport);
    $this->transport = $transport;
    config(['embedding.model_manifest_dir' => embeddingManifest()]);

    $this->texts = [
        'The parcel came late and the quokka box was crushed.',
        'Support found the parcel after a week, pangolin.',
        'The refund for the late parcel took a month, axolotl.',
        'Write to [EMAIL] about the parcel, wombat.',
        'Nothing about deliveries here, numbat.',
    ];
    foreach ($this->texts as $text) {
        commentIn($this->editor->workspace, $source, $text);
    }
    $other = actor(Role::Editor);
    commentIn($other->workspace, sourceIn($other->workspace), 'Another workspace wrote about the parcel too.');

    $embedded = app(WorkspaceContext::class)->run($this->workspace, fn (): array => app(EmbeddingProcessor::class)->run($this->workspace, microtime(true) + 30, microtime(true) + 50));
    expect($embedded[0])->toBe(EmbeddingProcessor::DONE);

    // A rerank budget of the tests' own, so a RETRIEVAL_RERANK_TIMEOUT_MS in the environment changes no outcome.
    config(['retrieval.rerank_timeout_ms' => 5000]);
    app()->forgetInstance(Settings::class);
    app()->forgetInstance(Retriever::class);
    app()->forgetInstance(AskSearch::class);

    $model = RegisteredModel::query()->where('task', EmbeddingProcessor::TASK)->sole();
    $this->vector = new QueryVector(StubBridge::vectorOf(ASK_QUESTION), AskCorpus::model($model));
    $this->fusion = fn (): FusionVersion => AskCorpus::fusion($model, app(RankingRegistry::class));

    $this->ask = fn (bool $rerank, int $limit = AskSearch::KEPT, ?Scope $scope = null): SearchResult => app(WorkspaceContext::class)->run($this->workspace, function () use ($rerank, $limit, $scope): SearchResult {
        config(['ask.search' => 'fused', 'ask.rerank' => $rerank]);

        return app(AskSearch::class)->search(
            ASK_QUESTION,
            $scope ?? Scope::where(CommentCorpus::SCOPE_COLUMN, $this->workspace),
            $this->vector,
            $limit,
        );
    });
    // The whole fused list, past Ask's ten, straight from the package.
    $this->fused = fn (): SearchResult => app(WorkspaceContext::class)->run($this->workspace, fn (): SearchResult => app(Retriever::class)->search(new AskCorpus($model), new SearchRequest(
        ASK_QUESTION,
        Scope::where(CommentCorpus::SCOPE_COLUMN, $this->workspace),
        100,
        Mode::Fused,
        ($this->fusion)()->name,
        $this->vector,
    )));
    $this->record = fn (string $id): array => (array) app(WorkspaceContext::class)->run($this->workspace, fn (): ?object => DB::table('retrieval_searches')->where('id', $id)->first());
    $this->records = fn (): int => app(WorkspaceContext::class)->run($this->workspace, fn (): int => DB::table('retrieval_searches')->count());
    $this->rerankBodies = fn (): array => array_values(array_filter(
        array_map(fn (string $body): array => json_decode($body, true, 16, JSON_THROW_ON_ERROR), $this->transport->bodies),
        fn (array $body): bool => ($body['task'] ?? null) === 'rerank',
    ));
    $this->logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event): void {
        $this->logged[] = $event->message.' '.json_encode($event->context);
    });
});

function expectNoCommentText(string $text): void
{
    foreach (ASK_MARKERS as $marker) {
        expect($text)->not->toContain($marker);
    }
}

it('registers the bridge reranker with the retrieval package', function () {
    expect(app(Reranker::class))->toBeInstanceOf(BridgeReranker::class);
});

it('by default takes the nearest comments, without the words, and sends the bridge nothing to rerank', function () {
    $search = fn (string $words, int $limit): SearchResult => app(WorkspaceContext::class)->run($this->workspace, fn (): SearchResult => app(AskSearch::class)->search(
        $words, Scope::where(CommentCorpus::SCOPE_COLUMN, $this->workspace), $this->vector, $limit,
    ));
    $result = $search(ASK_QUESTION, 2);
    $similarity = fn (string $text): float => array_sum(array_map(fn (float $a, float $b): float => $a * $b, StubBridge::vectorOf(ASK_QUESTION), StubBridge::vectorOf($text)));
    $stored = app(WorkspaceContext::class)->run($this->workspace, fn (): array => DB::table('comments')->pluck('masked_text', 'id')->all());
    $nearest = collect($stored)->map($similarity)->sortDesc()->keys()->take(2)->all();

    expect($result->mode)->toBe(Mode::Vector)
        ->and($result->rankingVersion)->toBe(($this->fusion)()->vectorVersion)
        ->and($result->keys())->toBe($nearest)
        ->and($search('wombat numbat', 2)->keys())->toBe($nearest)
        ->and($result->reranker)->toBeNull()
        ->and($this->bridge->rerankSubmissions())->toBe(0)
        ->and(($this->record)($result->recordId))->toMatchArray(['mode' => 'vector', 'reranker' => null]);
});

it('with reranking off runs the fused mode, records it without a reranker and sends the bridge nothing to rerank', function () {
    $all = ($this->fused)();
    $result = ($this->ask)(false, 2);

    expect($all->keys())->toHaveCount(5)
        ->and($result->mode)->toBe(Mode::Fused)
        ->and($result->reranker)->toBeNull()
        ->and($result->keys())->toBe(array_slice($all->keys(), 0, 2))
        ->and($this->bridge->rerankSubmissions())->toBe(0);

    $record = ($this->record)($result->recordId);
    expect($record['mode'])->toBe('fused')
        ->and($record['reranker'])->toBeNull()
        ->and(array_column(json_decode($record['results'], true), 'key'))->toBe($result->keys());
});

it('with reranking on runs the fused mode with rerank and keeps the hits in the bridge\'s order, with its scores in the record', function () {
    $fused = ($this->fused)()->keys();
    $result = ($this->ask)(true, 2);

    // The stub ranks the documents it was sent last first, with the score (index + 1) / count.
    expect($result->mode)->toBe(Mode::FusedRerank)
        ->and($result->rankingVersion)->toBe(($this->fusion)()->name)
        ->and($result->reranker)->toBe(StubBridge::RERANK_MODEL)
        ->and($result->keys())->toBe([$fused[4], $fused[3]])
        ->and(array_map(fn ($hit): float => $hit->score, $result->hits))->toBe([1.0, 0.8])
        ->and($result->hits[0]->lists['fused']->rank)->toBe(5)
        ->and($result->hits[1]->lists['fused']->rank)->toBe(4)
        ->and($this->bridge->rerankSubmissions())->toBe(1);

    $record = ($this->record)($result->recordId);
    $results = json_decode($record['results'], true);
    expect($record['mode'])->toBe('fused_rerank')
        ->and($record['ranking_version'])->toBe(($this->fusion)()->name)
        ->and($record['reranker'])->toBe(StubBridge::RERANK_MODEL)
        ->and(array_column($results, 'key'))->toBe($result->keys())
        // jsonb writes 1.0 as 1.
        ->and(array_map(floatval(...), array_column($results, 'score')))->toBe([1.0, 0.8])
        ->and(array_column(array_column($results, 'lists'), 'fused'))->toBe([
            ['rank' => 5, 'score' => $result->hits[0]->lists['fused']->score],
            ['rank' => 4, 'score' => $result->hits[1]->lists['fused']->score],
        ]);
    expectNoCommentText(json_encode($record, JSON_THROW_ON_ERROR));
    expect($this->logged)->toBe([]);
});

it('keeps ten by default and stays inside the workspace and the filters', function () {
    $result = ($this->ask)(true, scope: Scope::where(CommentCorpus::SCOPE_COLUMN, $this->workspace)->filter('rating', Operator::AtLeast, 1));

    // No comment has a rating, so the filter leaves nothing: nothing to rerank, nothing sent.
    expect($result->keys())->toBe([])
        ->and($result->reranker)->toBeNull()
        ->and($this->bridge->rerankSubmissions())->toBe(0);

    $result = ($this->ask)(true);
    expect($result->limit)->toBe(10)
        ->and($result->keys())->toHaveCount(5)
        ->and(($this->rerankBodies)()[0]['input']['documents'])->toHaveCount(5);
});

it('sends the bridge the masked question and the masked text the comments hold, and nothing else', function () {
    // A clock that does not move, so the job's deadline is the budget this test sets less the submit's timeout.
    app()->instance(MaskingClock::class, new StillClock);
    config(['retrieval.rerank_timeout_ms' => 3210, 'ai_bridge.request_timeout_ms' => 1000]);
    app()->forgetInstance(Settings::class);
    app()->forgetInstance(Retriever::class);
    app()->forgetInstance(AskSearch::class);

    $result = ($this->ask)(true);

    $bodies = ($this->rerankBodies)();
    expect($bodies)->toHaveCount(1);
    $sent = $bodies[0];
    $stored = app(WorkspaceContext::class)->run($this->workspace, fn (): array => DB::table('comments')->pluck('masked_text', 'id')->all());

    expect(array_keys($sent['input']))->toBe(['query', 'documents'])
        ->and($sent['input']['query'])->toBe(ASK_QUESTION)
        ->and($sent['timeout_ms'])->toBe(2210);
    // The candidates in fused order, each as the comment's masked text.
    $fused = ($this->fused)()->keys();
    expect($sent['input']['documents'])->toBe(array_map(fn (int $id): string => $stored[$id], $fused))
        ->and($sent['input']['documents'])->toContain('Write to [EMAIL] about the parcel, wombat.')
        ->and(implode(' ', $sent['input']['documents']))->not->toContain('Another workspace')
        ->and($result->keys())->toHaveCount(5);
});

it('passes the rerank budget less the submit\'s own timeout to the bridge as the job\'s deadline, never under the bridge\'s minimum', function () {
    app()->instance(MaskingClock::class, new StillClock);
    config(['retrieval.rerank_timeout_ms' => 1500, 'ai_bridge.request_timeout_ms' => 400]);
    app()->forgetInstance(Settings::class);
    app()->forgetInstance(Retriever::class);
    app()->forgetInstance(AskSearch::class);

    ($this->ask)(true);

    expect(($this->rerankBodies)()[0]['timeout_ms'])->toBe(1100);

    // A submit that may take the whole budget still gives the job the bridge's shortest deadline.
    config(['ai_bridge.request_timeout_ms' => 2000]);
    ($this->ask)(true);

    expect(($this->rerankBodies)()[1]['timeout_ms'])->toBe(BridgeReranker::MIN_TASK_TIMEOUT_MS);
});

it('turns a bridge that fails while reranking into the package\'s typed failure, with no text anywhere and no record', function (string $step, string $reason) {
    config(['retrieval.rerank_timeout_ms' => 400]);
    app()->forgetInstance(Settings::class);
    app()->forgetInstance(Retriever::class);
    app()->forgetInstance(AskSearch::class);
    $this->bridge->rerankScript([$step]);
    $started = microtime(true);

    try {
        ($this->ask)(true);
        $this->fail('A failing bridge did not fail the search.');
    } catch (RerankFailed $e) {
        expect($e->reason)->toBe($reason)
            ->and($e->getPrevious())->toBeNull();
        expectNoCommentText($e->getMessage());
        expectNoCommentText($e->getTraceAsString());
    }

    // Within the budget and a little more for the statements.
    expect(microtime(true) - $started)->toBeLessThan(2.0)
        ->and(($this->records)())->toBe(0);
    expectNoCommentText(implode("\n", $this->logged));
    // A job that ended, failed or with a wrong answer, is finished: nothing to cancel.
    if (in_array($step, ['failed', 'timed_out', 'fewer_rankings', 'bad_model', 'address_model'], true)) {
        expect($this->bridge->cancels())->toBe([]);
    }
})->with([
    'busy' => ['busy', RerankFailed::BUSY],
    'draining' => ['draining', RerankFailed::BUSY],
    'unreachable' => ['unreachable', RerankFailed::UNREACHABLE],
    'an error of its own' => ['error', RerankFailed::FAILED],
    'a refusal' => ['refuse', RerankFailed::FAILED],
    'a failed task' => ['failed', RerankFailed::FAILED],
    'a task over its deadline' => ['timed_out', RerankFailed::TIMED_OUT],
    'a job slower than the budget' => ['slow', RerankFailed::TIMED_OUT],
    'a ranking left out' => ['fewer_rankings', RerankFailed::MALFORMED],
    'a model name with a line break' => ['bad_model', RerankFailed::INVALID_NAME],
    'a model named like an address' => ['address_model', RerankFailed::INVALID_NAME],
]);

it('turns a bridge that is not configured into the typed failure', function () {
    app()->forgetInstance(Client::class);
    config(['ai_bridge.url' => null, 'ai_bridge.token' => null]);

    expect(fn () => ($this->ask)(true))->toThrow(fn (RerankFailed $e) => expect($e->reason)->toBe(RerankFailed::UNREACHABLE));
    expect(($this->records)())->toBe(0);
});

it('builds the request with the mode the settings name, and refuses any other value', function () {
    $scope = Scope::where(CommentCorpus::SCOPE_COLUMN, $this->workspace);
    $vector = $this->vector;

    config(['ask.search' => 'fused', 'ask.rerank' => true]);
    $on = app(AskSearch::class)->request(ASK_QUESTION, $scope, $vector, ($this->fusion)());
    config(['ask.rerank' => false]);
    $off = app(AskSearch::class)->request(ASK_QUESTION, $scope, $vector, ($this->fusion)());

    // The rerank setting changes nothing in a vector search.
    foreach ([true, false] as $rerank) {
        config(['ask.search' => 'vector', 'ask.rerank' => $rerank]);
        $nearest = app(AskSearch::class)->request(ASK_QUESTION, $scope, $vector, ($this->fusion)());
        expect([$nearest->mode, $nearest->query, $nearest->ranking])->toBe([Mode::Vector, '', ($this->fusion)()->vectorVersion])
            ->and($nearest->vector)->toBe($vector);
    }

    expect($on->mode)->toBe(Mode::FusedRerank)
        ->and($off->mode)->toBe(Mode::Fused)
        ->and($on->limit)->toBe(10)
        ->and($on->ranking)->toBe(($this->fusion)()->name)
        ->and($on->query)->toBe(ASK_QUESTION);

    config(['ask.search' => 'fused', 'ask.rerank' => null]);
    expect(fn () => AskSearch::mode())->toThrow(InvalidArgumentException::class);
    foreach (['keyword', 'Vector', '', null, true] as $other) {
        config(['ask.search' => $other, 'ask.rerank' => true]);
        expect(fn () => AskSearch::mode())->toThrow(InvalidArgumentException::class, 'ASK_SEARCH takes vector or fused.');
    }
});

it('reads the settings from the environment: a vector search, and reranking on, unless set', function () {
    $read = function (string $name, string $key, ?string $value): mixed {
        $value === null ? putenv($name) : putenv("{$name}={$value}");
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
        if ($value === null) {
            unset($_ENV[$name], $_SERVER[$name]);
        }

        return (require base_path('config/ask.php'))[$key];
    };

    try {
        expect($read('ASK_RERANK', 'rerank', null))->toBeTrue()
            ->and($read('ASK_RERANK', 'rerank', 'false'))->toBeFalse()
            ->and($read('ASK_RERANK', 'rerank', 'true'))->toBeTrue()
            ->and($read('ASK_RERANK', 'rerank', 'maybe'))->toBeNull()
            ->and($read('ASK_SEARCH', 'search', null))->toBe('vector')
            ->and($read('ASK_SEARCH', 'search', 'fused'))->toBe('fused');
    } finally {
        $read('ASK_RERANK', 'rerank', null);
        $read('ASK_SEARCH', 'search', null);
    }
});

/**
 * Candidates for the reranker as the package hands them over.
 *
 * @param  list<string>  $texts
 * @return list<Candidate>
 */
function askCandidates(array $texts): array
{
    return array_map(fn (int $key, string $text): Candidate => new Candidate($key + 1, $text), array_keys($texts), $texts);
}

it('keeps ten of more than ten candidates, and the fused mode its best ten', function () {
    foreach (range(1, 7) as $n) {
        commentIn($this->editor->workspace, $this->source, "Parcel {$n}.");
    }
    $embedded = app(WorkspaceContext::class)->run($this->workspace, fn (): array => app(EmbeddingProcessor::class)->run($this->workspace, microtime(true) + 30, microtime(true) + 50));
    expect($embedded[0])->toBe(EmbeddingProcessor::DONE);
    $fused = ($this->fused)()->keys();
    expect($fused)->toHaveCount(12);

    $reranked = ($this->ask)(true);
    $plain = ($this->ask)(false);

    // The stub ranks the documents last first: the kept ten are the fused list's last ten, reversed.
    expect(($this->rerankBodies)()[0]['input']['documents'])->toHaveCount(12)
        ->and($reranked->keys())->toBe(array_reverse(array_slice($fused, 2)))
        ->and($plain->keys())->toBe(array_slice($fused, 0, 10));
});

it('refuses a limit above ten or below one before anything runs', function (int $limit) {
    $queries = 0;
    DB::listen(function ($query) use (&$queries) {
        // Entering and leaving the workspace sets its id.
        $queries += str_contains($query->sql, 'set_config') ? 0 : 1;
    });
    expect(fn () => ($this->ask)(true, $limit))->toThrow(LimitOutOfBounds::class)
        ->and($queries)->toBe(0);
    expect(($this->records)())->toBe(0)
        ->and($this->bridge->rerankSubmissions())->toBe(0);
})->with([11, 0]);

it('cuts a text over the bridge\'s field limit at a character boundary, and the reranked search passes', function () {
    $long = str_repeat('é', 9000);

    expect($this->transport->send('POST', 'http://bridge.invalid:8090/v1/jobs', ['Authorization' => 'Bearer '.StubBridge::TOKEN], json_encode(['task' => 'rerank', 'input' => ['query' => 'q', 'documents' => [$long]], 'timeout_ms' => 1000]), 1000)->status)
        ->toBe(400);
    $this->transport->bodies = [];

    $answer = app(BridgeReranker::class)->rerank('parcel', askCandidates([$long, 'short and whole']), 5000);

    $sent = ($this->rerankBodies)()[0]['input']['documents'];
    expect($sent)->toBe([str_repeat('é', 8192), 'short and whole'])
        ->and(array_map(fn ($score) => $score->key, $answer->scores))->toBe([2, 1]);
});

it('shares the request\'s bytes among the candidates so the whole request fits, and the reranked search passes', function () {
    $texts = [...array_map(fn (int $n): string => str_pad("comment {$n} ", 2100, 'x'), range(1, 99)), 'a short one'];
    $whole = json_encode(['task' => 'rerank', 'input' => ['query' => 'parcel', 'documents' => $texts], 'timeout_ms' => 1000]);

    expect($this->transport->send('POST', 'http://bridge.invalid:8090/v1/jobs', ['Authorization' => 'Bearer '.StubBridge::TOKEN], $whole, 1000)->status)
        ->toBe(400);
    $this->transport->bodies = [];

    $answer = app(BridgeReranker::class)->rerank('parcel', askCandidates($texts), 5000);

    $sent = ($this->rerankBodies)()[0]['input']['documents'];
    expect($sent)->toHaveCount(100)
        ->and(strlen('parcel') + array_sum(array_map(strlen(...), $sent)))->toBeLessThanOrEqual(StubBridge::MAX_TOTAL_BYTES)
        ->and($sent[99])->toBe('a short one')
        ->and($answer->scores)->toHaveCount(100);
    foreach ($sent as $index => $document) {
        expect($texts[$index])->toStartWith($document);
    }
    // The short text leaves its unused share to the others.
    expect(strlen($sent[0]))->toBeGreaterThan(intdiv(StubBridge::MAX_TOTAL_BYTES, 100));
});

it('bounds every request of the rerank step by what is left of the budget, and cancels a job it stops waiting for', function () {
    $this->bridge->rerankScript(['slow']);
    $this->transport->timeouts = [];
    $this->transport->refuseAfter(5.0);
    $started = microtime(true);

    try {
        app(BridgeReranker::class)->rerank('parcel', askCandidates(['one text', 'another text']), 400);
        $this->fail('A slow job was waited for past the budget.');
    } catch (RerankFailed $e) {
        expect($e->reason)->toBe(RerankFailed::TIMED_OUT);
    }

    $cancels = $this->bridge->cancels();
    expect(microtime(true) - $started)->toBeLessThan(1.0)
        ->and($cancels)->toHaveCount(1)
        ->and($this->bridge->statusOf($cancels[0]))->toBe('cancelled')
        ->and($this->transport->timeouts)->not->toBe([])
        ->and(max($this->transport->timeouts))->toBeLessThanOrEqual(400);
});

it('cancels the job when a poll fails after it was accepted', function (string $failure, string $reason) {
    $failure === 'busy' ? $this->transport->busyReads(1) : $this->transport->unreachableReads(1);
    $this->transport->refuseAfter(5.0);

    expect(fn () => app(BridgeReranker::class)->rerank('parcel', askCandidates(['one text', 'another text']), 2000))
        ->toThrow(fn (RerankFailed $e) => expect($e->reason)->toBe($reason));

    $cancels = $this->bridge->cancels();
    expect($cancels)->toHaveCount(1)
        ->and($this->bridge->statusOf($cancels[0]))->toBe('cancelled');
})->with([
    'a 503, which is not busy once the job exists' => ['busy', RerankFailed::FAILED],
    'a lost connection' => ['unreachable', RerankFailed::UNREACHABLE],
]);

it('drops the white space around a candidate before its cut, sends a blank one as one neutral character, and the reranked search passes', function () {
    // Each share of the request's bytes would hold white space alone if the cut kept it.
    $texts = [...array_fill(0, 100, str_repeat("\u{00A0}", 1100)."parcel \u{3000}"), " \u{00A0}\t"];

    $answer = app(BridgeReranker::class)->rerank('parcel', askCandidates($texts), 5000);

    expect(($this->rerankBodies)()[0]['input']['documents'])->toBe([...array_fill(0, 100, 'parcel'), BridgeReranker::NEUTRAL])
        ->and($answer->scores)->toHaveCount(101);
});

it('drops a candidate\'s trailing white space before the texts are sized, so it takes no bytes from the others', function () {
    // Sized with its white space, the last text would sort after the others and cut each to 1,999 bytes.
    $texts = [...array_map(fn (int $n): string => str_pad("comment {$n} ", 2020, 'x'), range(1, 99)), 'a'.str_repeat("\u{00A0}", 8191)];

    $answer = app(BridgeReranker::class)->rerank('parcel', askCandidates($texts), 5000);

    expect(($this->rerankBodies)()[0]['input']['documents'])->toBe([...array_slice($texts, 0, 99), 'a'])
        ->and($answer->scores)->toHaveCount(100);
});

it('sizes a candidate by what it adds to the encoded request, so escaped text still fits, and the reranked search passes', function () {
    // Each quote, backslash and control character takes two to six bytes once encoded.
    $texts = array_map(fn (int $n): string => "parcel {$n} ".str_repeat("\"\\\x01", 700), range(1, 100));

    $answer = app(BridgeReranker::class)->rerank('parcel', askCandidates($texts), 5000);

    $sent = ($this->rerankBodies)()[0]['input']['documents'];
    $encoded = fn (string $text): int => strlen(json_encode($text, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) - 2;
    expect($answer->scores)->toHaveCount(100)
        ->and($encoded('parcel') + array_sum(array_map($encoded, $sent)))->toBeLessThanOrEqual(StubBridge::MAX_TOTAL_BYTES);
    foreach ($sent as $index => $document) {
        expect($texts[$index])->toStartWith($document);
    }
});

it('gives the submit, the wait and the cancel each the time left just before it', function () {
    $clock = new StillClock;
    app()->instance(MaskingClock::class, $clock);
    config(['ai_bridge.request_timeout_ms' => 5000]);
    // The submit takes 300 ms of the budget, and the poll, answered 503, another 550.
    $this->transport->beforeSend(function (string $method, string $path) use ($clock): void {
        $clock->advance(match (true) {
            $method === 'POST' && $path === '/v1/jobs' => 0.3,
            $method === 'GET' => 0.55,
            default => 0.0,
        });
    });
    $this->transport->busyReads(1);
    $this->transport->requests = [];

    expect(fn () => app(BridgeReranker::class)->rerank('parcel', askCandidates(['one text', 'another text']), 1000))
        ->toThrow(fn (RerankFailed $e) => expect($e->reason)->toBe(RerankFailed::FAILED));

    [$submit, $poll, $cancel] = $this->transport->requests;
    // The wait leaves a tenth of the budget for the cancel.
    expect($this->transport->requests)->toHaveCount(3)
        ->and($submit)->toBe(['POST', '/v1/jobs', 1000])
        ->and($poll[0])->toBe('GET')
        ->and($poll[2])->toBeGreaterThan(500)->toBeLessThanOrEqual(600)
        ->and($cancel[0])->toBe('POST')
        ->and($cancel[1])->toEndWith('/cancel')
        ->and($cancel[2])->toBeGreaterThanOrEqual(149)->toBeLessThanOrEqual(150)
        ->and($this->bridge->cancels())->toHaveCount(1);
});

it('makes no call at all when the budget is under the bridge\'s shortest deadline and its margin', function () {
    app()->instance(MaskingClock::class, new StillClock);
    $this->transport->requests = [];

    expect(fn () => app(BridgeReranker::class)->rerank('parcel', askCandidates(['one text']), BridgeReranker::MIN_TASK_TIMEOUT_MS + BridgeReranker::SUBMIT_MARGIN_MS - 1))
        ->toThrow(fn (RerankFailed $e) => expect($e->reason)->toBe(RerankFailed::TIMED_OUT));

    expect($this->transport->requests)->toBe([])
        ->and($this->bridge->rerankSubmissions())->toBe(0);
});

it('sends no cancel when no time is left for it', function () {
    $clock = new StillClock;
    app()->instance(MaskingClock::class, $clock);
    // The poll, answered 503, takes the rest of the budget and more.
    $this->transport->beforeSend(function (string $method) use ($clock): void {
        if ($method === 'GET') {
            $clock->advance(2.0);
        }
    });
    $this->transport->busyReads(1);
    $this->transport->requests = [];

    expect(fn () => app(BridgeReranker::class)->rerank('parcel', askCandidates(['one text', 'another text']), 1000))
        ->toThrow(fn (RerankFailed $e) => expect($e->reason)->toBe(RerankFailed::TIMED_OUT));

    expect(array_column($this->transport->requests, 0))->toBe(['POST', 'GET'])
        ->and($this->bridge->cancels())->toBe([]);
});

it('gives each request of a client for a budget the configured request timeout or what is left, whichever is less, through the bound transport', function () {
    config(['ai_bridge.request_timeout_ms' => 200]);
    $this->transport->requests = [];

    $built = app(BridgeCalls::class)->clientWithin(fn (): int => 5000);
    expect($built)->not->toBeNull();
    [$client, $left, $timeout] = $built;
    $job = $client->submitRerank('parcel', ['one text'], 1000);

    expect([$left, $timeout])->toBe([5000, 200])
        ->and($this->transport->requests)->toBe([['POST', '/v1/jobs', 200]]);

    $built = app(BridgeCalls::class)->clientWithin(fn (): int => 50);
    expect($built)->not->toBeNull();
    $built[0]->get($job->id);

    expect($this->transport->requests[1])->toBe(['GET', "/v1/jobs/{$job->id}", 50])
        ->and(app(BridgeCalls::class)->clientWithin(fn (): int => 0))->toBeNull();
});

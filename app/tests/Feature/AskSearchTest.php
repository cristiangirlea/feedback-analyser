<?php

use App\Embedding\EmbeddingProcessor;
use App\Enums\Role;
use App\Search\AskSearch;
use App\Search\BridgeReranker;
use App\Search\CommentCorpus;
use App\Support\WorkspaceContext;
use Citable\Retrieval\Exceptions\RerankFailed;
use Citable\Retrieval\Mode;
use Citable\Retrieval\Operator;
use Citable\Retrieval\QueryVector;
use Citable\Retrieval\Ranking\FusionVersion;
use Citable\Retrieval\Ranking\RankingRegistry;
use Citable\Retrieval\Ranking\ShippedRankings;
use Citable\Retrieval\Ranking\VectorRankingVersion;
use Citable\Retrieval\Rerank\Reranker;
use Citable\Retrieval\Retriever;
use Citable\Retrieval\Scope;
use Citable\Retrieval\SearchResult;
use Citable\Retrieval\Settings;
use Citable\Retrieval\VectorCorpus;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PhpAiBridge\Client;
use Tests\Support\StubBridge;

/*
 * Ask's retrieval step against the real database and the stub bridge: the fused search with and
 * without reranking, the record of each, a bridge that fails while reranking, and what the bridge
 * is sent. The comments' vectors come from the embedding stage; a temporary view gives each
 * comment its first window's vector, as a corpus the package can search.
 */

const ASK_VIEW = 'ask_comment_vectors';
const ASK_FUSED = 'ask-test-fused';
const ASK_QUESTION = 'Was the parcel late?';

// Words found only in the comments' text, so a copy of a text anywhere would show.
const ASK_MARKERS = ['quokka', 'pangolin', 'axolotl', 'wombat', 'numbat'];

function askCorpus(): VectorCorpus
{
    return new class implements VectorCorpus
    {
        public function name(): string
        {
            return CommentCorpus::NAME;
        }

        public function table(): string
        {
            return ASK_VIEW;
        }

        public function keyColumn(): string
        {
            return 'id';
        }

        public function textColumn(): string
        {
            return 'masked_text';
        }

        public function searchVectorColumn(): string
        {
            return 'search_vector';
        }

        public function weightedFields(): array
        {
            return [];
        }

        public function requiredScopeColumns(): array
        {
            return [CommentCorpus::SCOPE_COLUMN];
        }

        public function optionalScopeColumns(): array
        {
            return [];
        }

        public function filterColumns(): array
        {
            return ['rating'];
        }

        public function floatFilterColumns(): array
        {
            return [];
        }

        public function vectorColumn(): string
        {
            return 'embedding';
        }

        public function vectorDimensions(): int
        {
            return 384;
        }
    };
}

beforeEach(function () {
    $this->editor = actor(Role::Editor);
    $this->workspace = $this->editor->workspace->id;
    $source = sourceIn($this->editor->workspace);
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

    // The tests run as the application's role, so the policies of both tables apply under the view.
    DB::statement('create temporary view '.ASK_VIEW.' as select c.id, c.workspace_id, c.masked_text, c.search_vector, c.rating, e.embedding'
        .' from comments c join embeddings e on e.workspace_id = c.workspace_id and e.comment_id = c.id and e.window_ordinal = 0');

    $rankings = app(RankingRegistry::class);
    $rankings->register(new VectorRankingVersion('ask-test-vector', StubBridge::EMBED_MODEL, 384, -1.0));
    $rankings->register(new FusionVersion(ASK_FUSED, ShippedRankings::KEYWORD_ENGLISH_V1, 'ask-test-vector'));

    $this->ask = fn (bool $rerank, int $limit = AskSearch::KEPT, ?Scope $scope = null): SearchResult => app(WorkspaceContext::class)->run($this->workspace, function () use ($rerank, $limit, $scope): SearchResult {
        config(['ask.rerank' => $rerank]);

        return app(AskSearch::class)->search(
            askCorpus(),
            ASK_QUESTION,
            $scope ?? Scope::where(CommentCorpus::SCOPE_COLUMN, $this->workspace),
            new QueryVector(StubBridge::vectorOf(ASK_QUESTION), StubBridge::EMBED_MODEL),
            ASK_FUSED,
            $limit,
        );
    });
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

it('with reranking off runs the fused mode, records it without a reranker and sends the bridge nothing to rerank', function () {
    $all = ($this->ask)(false, 100);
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
    $fused = ($this->ask)(false, 100)->keys();
    $result = ($this->ask)(true, 2);

    // The stub ranks the documents it was sent last first, with the score (index + 1) / count.
    expect($result->mode)->toBe(Mode::FusedRerank)
        ->and($result->rankingVersion)->toBe(ASK_FUSED)
        ->and($result->reranker)->toBe(StubBridge::RERANK_MODEL)
        ->and($result->keys())->toBe([$fused[4], $fused[3]])
        ->and(array_map(fn ($hit): float => $hit->score, $result->hits))->toBe([1.0, 0.8])
        ->and($result->hits[0]->lists['fused']->rank)->toBe(5)
        ->and($result->hits[1]->lists['fused']->rank)->toBe(4)
        ->and($this->bridge->rerankSubmissions())->toBe(1);

    $record = ($this->record)($result->recordId);
    $results = json_decode($record['results'], true);
    expect($record['mode'])->toBe('fused_rerank')
        ->and($record['ranking_version'])->toBe(ASK_FUSED)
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
    $result = ($this->ask)(true);

    $bodies = ($this->rerankBodies)();
    expect($bodies)->toHaveCount(1);
    $sent = $bodies[0];
    $stored = app(WorkspaceContext::class)->run($this->workspace, fn (): array => DB::table('comments')->pluck('masked_text', 'id')->all());

    expect(array_keys($sent['input']))->toBe(['query', 'documents'])
        ->and($sent['input']['query'])->toBe(ASK_QUESTION)
        ->and($sent['timeout_ms'])->toBe(5000);
    // The candidates in fused order, each as the comment's masked text.
    $fused = ($this->ask)(false, 100)->keys();
    expect($sent['input']['documents'])->toBe(array_map(fn (int $id): string => $stored[$id], $fused))
        ->and($sent['input']['documents'])->toContain('Write to [EMAIL] about the parcel, wombat.')
        ->and(implode(' ', $sent['input']['documents']))->not->toContain('Another workspace')
        ->and($result->keys())->toHaveCount(5);
});

it('passes the rerank budget to the bridge as the job\'s deadline', function () {
    config(['retrieval.rerank_timeout_ms' => 1500]);
    app()->forgetInstance(Settings::class);
    app()->forgetInstance(Retriever::class);
    app()->forgetInstance(AskSearch::class);

    ($this->ask)(true);

    expect(($this->rerankBodies)()[0]['timeout_ms'])->toBe(1500);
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

it('builds the request with the mode the setting names, and refuses a setting that is not a boolean', function () {
    $scope = Scope::where(CommentCorpus::SCOPE_COLUMN, $this->workspace);
    $vector = new QueryVector(StubBridge::vectorOf(ASK_QUESTION), StubBridge::EMBED_MODEL);

    config(['ask.rerank' => true]);
    $on = app(AskSearch::class)->request(ASK_QUESTION, $scope, $vector, ASK_FUSED);
    config(['ask.rerank' => false]);
    $off = app(AskSearch::class)->request(ASK_QUESTION, $scope, $vector, ASK_FUSED);

    expect($on->mode)->toBe(Mode::FusedRerank)
        ->and($off->mode)->toBe(Mode::Fused)
        ->and($on->limit)->toBe(10)
        ->and($on->ranking)->toBe(ASK_FUSED)
        ->and($on->query)->toBe(ASK_QUESTION);

    config(['ask.rerank' => null]);
    expect(fn () => AskSearch::mode())->toThrow(InvalidArgumentException::class);
});

it('reads the setting from ASK_RERANK, on unless set', function () {
    $read = function (?string $value): mixed {
        $value === null ? putenv('ASK_RERANK') : putenv("ASK_RERANK={$value}");
        $_ENV['ASK_RERANK'] = $value;
        $_SERVER['ASK_RERANK'] = $value;
        if ($value === null) {
            unset($_ENV['ASK_RERANK'], $_SERVER['ASK_RERANK']);
        }

        return (require base_path('config/ask.php'))['rerank'];
    };

    try {
        expect($read(null))->toBeTrue()
            ->and($read('false'))->toBeFalse()
            ->and($read('true'))->toBeTrue()
            ->and($read('maybe'))->toBeNull();
    } finally {
        $read(null);
    }
});

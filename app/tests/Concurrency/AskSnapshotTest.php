<?php

use App\Embedding\TextBatchClient;
use App\Enums\Role;
use App\Models\Embedding;
use App\Models\RegisteredModel;
use App\Search\AskCorpus;
use App\Search\AskSearch;
use App\Search\CommentCorpus;
use App\Support\WorkspaceContext;
use Citable\Retrieval\Mode;
use Citable\Retrieval\QueryVector;
use Citable\Retrieval\Rerank\RerankAnswer;
use Citable\Retrieval\Rerank\Reranker;
use Citable\Retrieval\Retriever;
use Citable\Retrieval\Scope;
use Citable\Retrieval\SearchResult;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/*
 * Ask with no transaction around it, as a request or a job calls it: nothing stays open while the
 * bridge reranks, and a second connection may switch the workspace's embedding model in between.
 */

beforeEach(function () {
    $this->artisan('migrate', ['--database' => 'migration'])->assertSuccessful();
    config(['database.connections.second' => config('database.connections.pgsql')]);
    TestCase::assertTestDatabase(TestCase::connectedDatabase($this->app, 'second'));
    $this->other = DB::connection('second');

    $this->owner = actor(Role::Owner);
    $workspace = $this->owner->workspace;
    [$this->old, $this->new] = array_map(fn (string $hash) => RegisteredModel::query()->create(['task' => 'embed', 'name' => 'fixture', 'revision' => 'one', 'file_hash' => $hash]), ['first', 'second']);
    $this->vector = fn (float $x): array => array_pad([$x, 1.0], TextBatchClient::DIMENSIONS, 0);
    app(WorkspaceContext::class)->set($workspace->id);
    $workspace->forceFill(['embedding_model_id' => $this->old->id])->save();
    $source = sourceIn($workspace);
    [$this->parcel, $this->far] = [commentIn($workspace, $source, 'Parcel.')->id, commentIn($workspace, $source, 'Other.')->id];
    foreach ([[$this->parcel, $this->old, 1], [$this->far, $this->new, 1]] as [$comment, $model, $x]) {
        Embedding::query()->create(['comment_id' => $comment, 'window_ordinal' => 0, 'window_chars' => 512, 'model_id' => $model->id, 'embedding' => json_encode(($this->vector)($x))]);
    }
    enterWorkspace($this->other, $workspace->id);

    $this->ask = fn (bool $rerank): SearchResult => app(WorkspaceContext::class)->run($workspace->id, function () use ($rerank, $workspace): SearchResult {
        config(['ask.search' => 'fused', 'ask.rerank' => $rerank]);

        return app(AskSearch::class)->search('parcel', Scope::where(CommentCorpus::SCOPE_COLUMN, $workspace->id), new QueryVector(($this->vector)(1), AskCorpus::model($this->old)));
    });
});

afterEach(function () {
    asOwner()->statement('truncate table retrieval_searches, users, workspaces, models restart identity cascade');
    DB::disconnect('second');
});

it('keeps no transaction open while the candidates are reranked', function () {
    $levels = [];
    $this->app->instance(Reranker::class, new class($levels) implements Reranker
    {
        public function __construct(private array &$levels) {}

        public function rerank(string $query, array $candidates, int $budgetMilliseconds): RerankAnswer
        {
            $this->levels[] = DB::transactionLevel();
            throw new RuntimeException('enough');
        }
    });
    app()->forgetInstance(Retriever::class);
    app()->forgetInstance(AskSearch::class);

    expect(DB::transactionLevel())->toBe(0)
        ->and(fn () => ($this->ask)(true))->toThrow(Exception::class)
        ->and($levels)->toBe([0]);
});

it('never compares the question with the vectors of a model that became current meanwhile', function () {
    expect(($this->ask)(false)->hits[0]->lists)->toHaveKeys(['keyword', 'vector']);

    $switched = false;
    DB::listen(function (QueryExecuted $query) use (&$switched) {
        if (! $switched && str_contains($query->sql, '"workspaces"."embedding_model_id" = "models"."id"')) {
            $switched = $this->other->update('update workspaces set embedding_model_id = ?', [$this->new->id]) === 1;
        }
    });
    $result = ($this->ask)(false);

    // The other comment has the new model's vector only; the words still find theirs.
    expect($switched)->toBeTrue()
        ->and($result->mode)->toBe(Mode::Fused)
        ->and($result->keys())->toBe([$this->parcel])
        ->and(array_keys($result->hits[0]->lists))->toBe(['keyword']);
});

<?php

use App\Embedding\TextBatchClient;
use App\Models\Comment;
use App\Models\Embedding;
use App\Models\RegisteredModel;
use App\Models\Segment;
use App\Models\Workspace;
use App\Search\AskSearch;
use App\Search\CommentCorpus;
use App\Support\WorkspaceContext;
use Citable\Retrieval\Exceptions\InvalidScope;
use Citable\Retrieval\Exceptions\InvalidVector;
use Citable\Retrieval\Exceptions\RankingAlreadyDefined;
use Citable\Retrieval\Mode;
use Citable\Retrieval\QueryVector;
use Citable\Retrieval\Ranking\FusionVersion;
use Citable\Retrieval\Ranking\RankingRegistry;
use Citable\Retrieval\Ranking\VectorRankingVersion;
use Citable\Retrieval\Retriever;
use Citable\Retrieval\Scope;
use Citable\Retrieval\SearchRequest;
use Illuminate\Support\Facades\DB;

function askModel(string $name = 'fixture', string $revision = 'one', string $hash = 'first'): RegisteredModel
{
    return RegisteredModel::query()->create(['task' => 'embed', 'name' => $name, 'revision' => $revision, 'file_hash' => $hash]);
}

function askWorkspace(?RegisteredModel $model): Workspace
{
    $workspace = Workspace::factory()->create();
    app(WorkspaceContext::class)->set($workspace->id);
    $workspace->forceFill(['embedding_model_id' => $model?->id])->save();

    return $workspace;
}

function askVector(RegisteredModel $model, float $x = 1.0, float $y = 0.0): QueryVector
{
    return new QueryVector(array_pad([$x, $y], TextBatchClient::DIMENSIONS, 0), CommentCorpus::model($model));
}

function askWindow(Comment $comment, RegisteredModel $model, float $x, float $y = 0.0, int $ordinal = 0): void
{
    Embedding::query()->create([
        'comment_id' => $comment->id, 'window_ordinal' => $ordinal, 'window_chars' => 512,
        'model_id' => $model->id, 'embedding' => json_encode(askVector($model, $x, $y)->values, JSON_THROW_ON_ERROR),
    ]);
}

beforeEach(function () {
    config(['ask.rerank' => false]);
});

it('ranks the later window and the single window once each in both Ask modes', function (bool $rerank) {
    stubBridge($transport);
    config(['ask.rerank' => $rerank]);
    $model = askModel();
    $workspace = askWorkspace($model);
    $scope = Scope::where('workspace_id', $workspace->id);
    $source = sourceIn($workspace);
    $short = commentIn($workspace, $source, 'Short.');
    $long = commentIn($workspace, $source, 'First part. Later part.');
    askWindow($short, $model, 0.00001, 1);
    askWindow($long, $model, -1);
    askWindow($long, $model, 1, ordinal: 1);
    askWindow($long, $model, 0.8, 0.6, 2);

    $result = app(AskSearch::class)->search('absent', $scope, askVector($model));
    $keys = [$long->id, $short->id];
    $rankings = app(RankingRegistry::class);
    $fusion = $rankings->fusion($result->rankingVersion);
    $vector = $rankings->vector($fusion->vectorVersion);
    $record = DB::table('retrieval_searches')->where('id', $result->recordId)->sole();
    $hits = collect($result->hits)->keyBy('key');
    expect($result->keys())->toBe($rerank ? array_reverse($keys) : $keys)
        ->and($result->mode)->toBe($rerank ? Mode::FusedRerank : Mode::Fused)
        ->and($hits[$long->id]->lists['vector']->score)->toBe(1.0)
        ->and($hits[$long->id]->lists['vector']->rank)->toBe(1)
        ->and($hits[$short->id]->lists['vector']->rank)->toBe(2)
        ->and($record->ranking_version)->toBe('fuse-v1-'.CommentCorpus::model($model))
        ->and($record->result_count)->toBe(2)
        ->and(array_column(json_decode($record->results, true), 'key'))->toBe($result->keys())
        ->and($vector->name)->toBe('vec-v1-'.CommentCorpus::model($model))
        ->and($vector->model)->toBe(CommentCorpus::model($model));

    $nearest = app(Retriever::class)->search(new CommentCorpus, new SearchRequest('', $scope, 10, Mode::Vector, $vector->name, askVector($model)));
    $row = DB::table('retrieval_searches')->where('id', $nearest->recordId)->sole();
    expect($row->ranking_version)->toBe($vector->name)
        ->and(array_column(json_decode($row->results, true), 'key'))->toBe($keys);
})->with([false, true]);

it('uses only the current model on each side of the switch and refuses the other query vector', function () {
    $old = askModel();
    $new = askModel(hash: 'second');
    $workspace = askWorkspace($old);
    $source = sourceIn($workspace);
    $one = commentIn($workspace, $source, 'First.');
    $two = commentIn($workspace, $source, 'Second.');
    askWindow($one, $old, 1);
    askWindow($two, $old, -1);
    askWindow($one, $new, -1);
    askWindow($two, $new, 1);
    $ask = app(AskSearch::class);
    $scope = Scope::where('workspace_id', $workspace->id);
    $search = fn (RegisteredModel $model) => $ask->search('absent', $scope, askVector($model));

    expect($search($old)->keys())->toBe([$one->id])
        ->and(fn () => $search($new))->toThrow(InvalidVector::class);

    $workspace->forceFill(['embedding_model_id' => $new->id])->save();
    expect($search($new)->keys())->toBe([$two->id])
        ->and(fn () => $search($old))->toThrow(InvalidVector::class)
        ->and(DB::table('retrieval_searches')->count())->toBe(2);
});

it('keeps stable rankings for each name revision and file hash in one worker', function () {
    $ask = app(AskSearch::class);
    $models = [askModel(), askModel(name: 'other'), askModel(revision: 'two'), askModel(hash: 'second')];
    $names = [];
    foreach ($models as $model) {
        $workspace = askWorkspace($model);
        $scope = Scope::where('workspace_id', $workspace->id);
        $names[] = $ask->search('absent', $scope, askVector($model))->rankingVersion;
        expect($ask->search('absent', $scope, askVector($model))->rankingVersion)->toBe(end($names));
    }

    expect(array_unique($names))->toHaveCount(4)
        ->and(app(RankingRegistry::class)->names())->toHaveCount(9);
});

it('rejects a conflicting definition in a worker', function (bool $vector) {
    $model = askModel();
    $other = RankingRegistry::withShippedVersions();
    $fusion = CommentCorpus::fusion($model, $other);
    $rankings = app(RankingRegistry::class);
    if ($vector) {
        $rankings->register(new VectorRankingVersion($fusion->vectorVersion, 'different', TextBatchClient::DIMENSIONS, 0.0));
    } else {
        $rankings->register($other->vector($fusion->vectorVersion));
        $rankings->register(new FusionVersion($fusion->name, $fusion->keywordVersion, $fusion->vectorVersion, k: 7));
    }

    expect(fn () => CommentCorpus::fusion($model, $rankings))->toThrow(RankingAlreadyDefined::class);
})->with([true, false]);

it('refuses Ask without a current model even with staged vectors', function () {
    $model = askModel();
    $workspace = askWorkspace(null);
    askWindow(commentIn($workspace, sourceIn($workspace), 'Parcel.'), $model, 1);

    expect(DB::table(CommentCorpus::VECTOR_VIEW)->count())->toBe(0)
        ->and(fn () => app(AskSearch::class)->search('parcel', Scope::where('workspace_id', $workspace->id), askVector($model)))->toThrow(InvalidVector::class)
        ->and(DB::table('retrieval_searches')->count())->toBe(0);
});

it('finds an unembedded comment by words and never takes its segment vector', function () {
    $model = askModel();
    $workspace = askWorkspace($model);
    $comment = commentIn($workspace, sourceIn($workspace), 'Parcel.');
    $segment = Segment::query()->create(['comment_id' => $comment->id, 'ordinal' => 0, 'start_offset' => 0, 'end_offset' => 7, 'masked_text' => 'Parcel.']);
    Embedding::query()->create(['segment_id' => $segment->id, 'model_id' => $model->id, 'embedding' => json_encode(askVector($model)->values)]);

    $result = app(AskSearch::class)->search('parcel', Scope::where('workspace_id', $workspace->id), askVector($model));
    expect($result->keys())->toBe([$comment->id])
        ->and(array_keys($result->hits[0]->lists))->toBe(['keyword'])
        ->and(DB::table(CommentCorpus::VECTOR_VIEW)->count())->toBe(0);
});

it('excludes a closer foreign comment with each isolation layer alone', function (bool $scopeOnly) {
    if ($scopeOnly) {
        withoutDatabasePolicies(['workspaces', 'comments', 'embeddings', 'import_rows', 'retrieval_searches']);
    }
    $model = askModel();
    $other = askWorkspace($model);
    $theirs = commentIn($other, sourceIn($other), 'Theirs.');
    askWindow($theirs, $model, 1);
    $workspace = askWorkspace($model);
    $mine = commentIn($workspace, sourceIn($workspace), 'Mine.');
    askWindow($mine, $model, 0.6, 0.8);
    $vector = askVector($model);

    // With no scope in the statement, only the database can hide the closer vector.
    $visible = DB::table(CommentCorpus::VECTOR_VIEW)->orderByRaw('embedding <=> ?::vector', [json_encode($vector->values)])->pluck('comment_id')->all();
    expect($visible)->toBe($scopeOnly ? [$theirs->id, $mine->id] : [$mine->id]);

    $ask = app(AskSearch::class);
    $result = $ask->search('absent', Scope::where('workspace_id', $workspace->id), $vector, 1);
    expect($result->keys())->toBe([$mine->id])
        ->and(array_column(json_decode(DB::table('retrieval_searches')->sole()->results, true), 'key'))->toBe([$mine->id])
        ->and(fn () => $ask->search('absent', Scope::where('workspace_id', $other->id), $vector))->toThrow(InvalidScope::class);
})->with(['application scope' => true, 'database policies' => false]);

it('drops vectors with the comment source or workspace', function (string $target) {
    $model = askModel();
    $workspace = askWorkspace($model);
    $source = sourceIn($workspace);
    $comment = commentIn($workspace, $source, 'Parcel.');
    askWindow($comment, $model, 1);
    expect(DB::table(CommentCorpus::VECTOR_VIEW)->count())->toBe(1);

    $row = match ($target) {
        'comment' => $comment,
        'source' => $source,
        'workspace' => $workspace,
    };
    $row->delete();

    expect(DB::table(CommentCorpus::VECTOR_VIEW)->count())->toBe(0);
})->with(['comment', 'source', 'workspace']);

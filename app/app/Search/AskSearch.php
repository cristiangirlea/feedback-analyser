<?php

namespace App\Search;

use App\Embedding\EmbeddingProcessor;
use App\Models\RegisteredModel;
use App\Support\WorkspaceContext;
use Citable\Retrieval\Exceptions\InvalidScope;
use Citable\Retrieval\Exceptions\InvalidVector;
use Citable\Retrieval\Exceptions\LimitOutOfBounds;
use Citable\Retrieval\Exceptions\RetrievalException;
use Citable\Retrieval\Mode;
use Citable\Retrieval\QueryVector;
use Citable\Retrieval\Ranking\FusionVersion;
use Citable\Retrieval\Ranking\RankingRegistry;
use Citable\Retrieval\Retriever;
use Citable\Retrieval\Scope;
use Citable\Retrieval\SearchRequest;
use Citable\Retrieval\SearchResult;
use Illuminate\Support\Facades\Config;
use InvalidArgumentException;

/**
 * The retrieval step of Ask: a search for the question inside the workspace's scope. ASK_SEARCH
 * names it, vector or fused, and ASK_RERANK adds the bridge's rerank to a fused one. The question
 * is masked before it gets here, so neither the bridge nor the search record sees it unmasked.
 */
final readonly class AskSearch
{
    // The comments that reach the writer.
    public const int KEPT = 10;

    public const int NO_MODEL = 1;

    public function __construct(private Retriever $retriever, private RankingRegistry $rankings) {}

    public static function mode(): Mode
    {
        return match (Config::get('ask.search')) {
            'vector' => Mode::Vector,
            'fused' => Config::boolean('ask.rerank') ? Mode::FusedRerank : Mode::Fused,
            default => throw new InvalidArgumentException('ASK_SEARCH takes vector or fused.'),
        };
    }

    /**
     * @param  string  $maskedQuestion  the question after masking
     * @param  FusionVersion  $fusion  the version of the workspace's embedding model; it names the vector version too
     */
    public function request(#[\SensitiveParameter] string $maskedQuestion, Scope $scope, #[\SensitiveParameter] QueryVector $vector, FusionVersion $fusion, int $limit = self::KEPT): SearchRequest
    {
        self::checkLimit($limit);

        $mode = self::mode();

        // A vector search takes no words.
        return $mode === Mode::Vector
            ? new SearchRequest('', $scope, $limit, $mode, $fusion->vectorVersion, $vector)
            : new SearchRequest($maskedQuestion, $scope, $limit, $mode, $fusion->name, $vector);
    }

    /**
     * @throws RetrievalException a RerankFailed when the bridge could not rerank
     */
    public function search(#[\SensitiveParameter] string $maskedQuestion, Scope $scope, #[\SensitiveParameter] QueryVector $vector, int $limit = self::KEPT): SearchResult
    {
        self::checkLimit($limit);
        $workspace = app(WorkspaceContext::class)->id();
        if ($workspace === null || ($scope->constraints[CommentCorpus::SCOPE_COLUMN] ?? null) !== $workspace) {
            throw new InvalidScope('Ask needs the current workspace in its scope.');
        }

        // No transaction: the search itself binds the model, and one would stay open while the bridge reranks.
        $model = self::model($workspace);
        $fusion = AskCorpus::fusion($model, $this->rankings);

        return $this->retriever->search(new AskCorpus($model), $this->request($maskedQuestion, $scope, $vector, $fusion, $limit));
    }

    public static function model(int $workspace): RegisteredModel
    {
        return RegisteredModel::query()->join('workspaces', 'workspaces.embedding_model_id', '=', 'models.id')
            ->where('workspaces.id', $workspace)->where('models.task', EmbeddingProcessor::TASK)
            ->first(['models.*']) ?? throw new InvalidVector('Ask needs a current embedding model.', self::NO_MODEL);
    }

    private static function checkLimit(int $limit): void
    {
        // Refused rather than capped: a caller that asks for more than the writer reads has a bug.
        if ($limit < 1 || $limit > self::KEPT) {
            throw new LimitOutOfBounds('Ask keeps between 1 and '.self::KEPT.' comments.');
        }
    }
}

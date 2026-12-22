<?php

namespace App\Search;

use Citable\Retrieval\Exceptions\LimitOutOfBounds;
use Citable\Retrieval\Exceptions\RetrievalException;
use Citable\Retrieval\Mode;
use Citable\Retrieval\QueryVector;
use Citable\Retrieval\Retriever;
use Citable\Retrieval\Scope;
use Citable\Retrieval\SearchRequest;
use Citable\Retrieval\SearchResult;
use Citable\Retrieval\VectorCorpus;
use Illuminate\Support\Facades\Config;

/**
 * The retrieval step of Ask: a fused search of the question inside the workspace's scope, reranked
 * through the bridge when ASK_RERANK is on, and the fused list's best otherwise. The question is
 * masked before it gets here, so neither the bridge nor the search record sees it unmasked.
 */
final readonly class AskSearch
{
    // The comments that reach the writer.
    public const int KEPT = 10;

    public function __construct(private Retriever $retriever) {}

    public static function mode(): Mode
    {
        return Config::boolean('ask.rerank') ? Mode::FusedRerank : Mode::Fused;
    }

    /**
     * @param  string  $maskedQuestion  the question after masking
     * @param  string  $fusion  the fusion version of the workspace's embedding model
     */
    public function request(#[\SensitiveParameter] string $maskedQuestion, Scope $scope, #[\SensitiveParameter] QueryVector $vector, string $fusion, int $limit = self::KEPT): SearchRequest
    {
        // Refused rather than capped: a caller that asks for more than the writer reads has a bug.
        if ($limit < 1 || $limit > self::KEPT) {
            throw new LimitOutOfBounds('Ask keeps between 1 and '.self::KEPT.' comments.');
        }

        return new SearchRequest($maskedQuestion, $scope, $limit, self::mode(), $fusion, $vector);
    }

    /**
     * @throws RetrievalException a RerankFailed when the bridge could not rerank
     */
    public function search(VectorCorpus $corpus, #[\SensitiveParameter] string $maskedQuestion, Scope $scope, #[\SensitiveParameter] QueryVector $vector, string $fusion, int $limit = self::KEPT): SearchResult
    {
        return $this->retriever->search($corpus, $this->request($maskedQuestion, $scope, $vector, $fusion, $limit));
    }
}

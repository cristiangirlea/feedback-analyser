<?php

namespace App\Search;

use App\Embedding\TextBatchClient;
use App\Models\RegisteredModel;
use Citable\Retrieval\Exceptions\RankingAlreadyDefined;
use Citable\Retrieval\MultiVectorCorpus;
use Citable\Retrieval\Ranking\FusionVersion;
use Citable\Retrieval\Ranking\RankingRegistry;
use Citable\Retrieval\Ranking\VectorRankingVersion;

/**
 * The comments with the vectors one model made of their windows. The view holds the workspace's
 * current model only, so a corpus of any other model has no vectors.
 */
final class AskCorpus extends CommentCorpus implements MultiVectorCorpus
{
    public const string VECTOR_VIEW = 'comment_vectors';

    // Until the floor is measured, keep every positive cosine.
    private const float SIMILARITY_FLOOR = 0.0;

    public function __construct(private readonly RegisteredModel $model) {}

    public static function model(RegisteredModel $model): string
    {
        // The whole digest and the ranking prefix fit the record's 64 characters.
        return hash('sha224', json_encode([$model->name, $model->revision, $model->file_hash], JSON_THROW_ON_ERROR));
    }

    public static function fusion(RegisteredModel $model, RankingRegistry $rankings): FusionVersion
    {
        $identity = self::model($model);
        $vector = new VectorRankingVersion('vec-v1-'.$identity, $identity, TextBatchClient::DIMENSIONS, self::SIMILARITY_FLOOR);
        $fusion = new FusionVersion('fuse-v1-'.$identity, self::ranking()->name, $vector->name);

        if (! $rankings->has($vector->name)) {
            $rankings->register($vector);
        } elseif ($rankings->vector($vector->name) != $vector) {
            throw new RankingAlreadyDefined('The comment vector ranking has a different definition.');
        }

        if (! $rankings->has($fusion->name)) {
            $rankings->register($fusion);
        } elseif ($rankings->fusion($fusion->name) != $fusion) {
            throw new RankingAlreadyDefined('The comment fusion ranking has a different definition.');
        }

        return $fusion;
    }

    public function vectorTable(): string
    {
        return self::VECTOR_VIEW;
    }

    public function vectorKeyColumn(): string
    {
        return 'comment_id';
    }

    public function vectorColumn(): string
    {
        return 'embedding';
    }

    public function vectorDimensions(): int
    {
        return TextBatchClient::DIMENSIONS;
    }

    public function vectorConstraints(): array
    {
        return ['model_id' => $this->model->id];
    }
}

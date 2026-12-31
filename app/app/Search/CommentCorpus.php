<?php

namespace App\Search;

use App\Embedding\TextBatchClient;
use App\Models\RegisteredModel;
use Citable\Retrieval\Exceptions\RankingAlreadyDefined;
use Citable\Retrieval\MultiVectorCorpus;
use Citable\Retrieval\Ranking\FusionVersion;
use Citable\Retrieval\Ranking\RankingRegistry;
use Citable\Retrieval\Ranking\RankingVersion;
use Citable\Retrieval\Ranking\ShippedRankings;
use Citable\Retrieval\Ranking\VectorRankingVersion;

/**
 * The comments as the retrieval package searches them: masked text only, inside one workspace,
 * through a view that adds the import each comment came from, so a search can be filtered by it.
 */
final class CommentCorpus implements MultiVectorCorpus
{
    public const string NAME = 'comments';

    public const string SCOPE_COLUMN = 'workspace_id';

    // Made by the search-vector migration; it runs with the caller's rights, so every policy of comments applies.
    public const string VIEW = 'comment_search';

    public const string VECTOR_VIEW = 'comment_vectors';

    // Until the floor is measured, keep every positive cosine.
    private const float SIMILARITY_FLOOR = 0.0;

    public const string IMPORT_COLUMN = 'import_id';

    // The trigger that fills the search vector uses this keyword version.
    public static function ranking(): RankingVersion
    {
        return ShippedRankings::keywordEnglishV1();
    }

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

    public function name(): string
    {
        return self::NAME;
    }

    public function table(): string
    {
        return self::VIEW;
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
        return [self::SCOPE_COLUMN];
    }

    public function optionalScopeColumns(): array
    {
        return ['source_id'];
    }

    public function filterColumns(): array
    {
        // The key too: label filters reach a search as the ids of the comments that carry the labels.
        return ['commented_at', 'rating', 'language', self::IMPORT_COLUMN, 'id'];
    }

    public function floatFilterColumns(): array
    {
        return [];
    }
}

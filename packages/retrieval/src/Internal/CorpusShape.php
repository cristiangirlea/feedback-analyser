<?php

declare(strict_types=1);

namespace Citable\Retrieval\Internal;

use Citable\Retrieval\Corpus;
use Citable\Retrieval\Exceptions\InvalidCorpus;
use Citable\Retrieval\Exceptions\InvalidIdentifier;
use Citable\Retrieval\MultiVectorCorpus;
use Citable\Retrieval\Ranking\VectorRankingVersion;
use Citable\Retrieval\Ranking\Weights;
use Citable\Retrieval\VectorCorpus;

/**
 * A corpus after its names were checked: every name here is quoted and safe to place in SQL.
 *
 * @internal
 */
final readonly class CorpusShape
{
    /**
     * @param  non-empty-array<string, string>  $requiredScope  declared name to quoted name, in declared order
     * @param  array<string, string>  $optionalScope  declared name to quoted name
     * @param  array<string, string>  $filterColumns  declared name to quoted name
     * @param  array<string, true>  $floatFilterColumns  declared names that take a float
     * @param  array<string, string>  $weightedFields  quoted column name to weight label
     * @param  string|null  $vector  the quoted vector column, for a vector corpus only
     * @param  int|null  $vectorDimensions  its dimension count, for a vector corpus only
     * @param  string|null  $vectorTable  the quoted table of the vectors, when it is not the corpus table
     * @param  string|null  $vectorKey  its quoted column with the corpus key
     * @param  array<string, int|string>  $vectorConstraints  its quoted column to the value it must equal
     */
    private function __construct(
        public string $name,
        public string $table,
        public string $key,
        public string $text,
        public string $searchVector,
        public array $requiredScope,
        public array $optionalScope,
        public array $filterColumns,
        public array $floatFilterColumns,
        public array $weightedFields,
        public ?string $vector = null,
        public ?int $vectorDimensions = null,
        public ?string $vectorTable = null,
        public ?string $vectorKey = null,
        public array $vectorConstraints = [],
    ) {}

    public static function of(Corpus $corpus): self
    {
        $name = $corpus->name();
        if ($name === '' || ! Text::storable($name) || mb_strlen($name, 'UTF-8') > 100) {
            throw new InvalidCorpus('A corpus name is 1 to 100 characters of text.');
        }

        $requiredScope = self::quoteAll($corpus->requiredScopeColumns());
        if ($requiredScope === []) {
            throw new InvalidCorpus("Corpus {$name} declares no required scope column, so no search of it can be scoped.");
        }
        $optionalScope = self::quoteAll($corpus->optionalScopeColumns());
        if (array_intersect_key($requiredScope, $optionalScope) !== []) {
            throw new InvalidCorpus("Corpus {$name} declares a scope column as both required and optional.");
        }

        $filterColumns = self::quoteAll($corpus->filterColumns());
        $floatFilterColumns = [];
        foreach (self::quoteAll($corpus->floatFilterColumns()) as $column => $quoted) {
            if (! isset($filterColumns[$column])) {
                throw new InvalidCorpus("Corpus {$name} declares a float filter column that is not a filter column.");
            }
            $floatFilterColumns[$column] = true;
        }

        $weightedFields = [];
        foreach ($corpus->weightedFields() as $column => $label) {
            if (! is_string($column) || ! in_array($label, Weights::LABELS, true)) {
                throw new InvalidCorpus("Corpus {$name}: weighted fields map a column name to one of A, B, C or D.");
            }
            $weightedFields[Identifier::quote($column)] = $label;
        }

        return new self(
            $name,
            Identifier::quoteTable($corpus->table()),
            Identifier::quote($corpus->keyColumn()),
            Identifier::quote($corpus->textColumn()),
            Identifier::quote($corpus->searchVectorColumn()),
            $requiredScope,
            $optionalScope,
            $filterColumns,
            $floatFilterColumns,
            $weightedFields,
            ...self::vector($corpus, $name),
        );
    }

    /**
     * @return array{?string, ?int, 2?: string, 3?: string, 4?: array<string, int|string>}
     */
    private static function vector(Corpus $corpus, string $name): array
    {
        if (! $corpus instanceof VectorCorpus) {
            return [null, null];
        }
        $dimensions = $corpus->vectorDimensions();
        if ($dimensions < 1 || $dimensions > VectorRankingVersion::MAX_DIMENSIONS) {
            throw new InvalidCorpus("Corpus {$name} declares a vector dimension count outside 1 to ".VectorRankingVersion::MAX_DIMENSIONS.'.');
        }

        if (! $corpus instanceof MultiVectorCorpus) {
            return [Identifier::quote($corpus->vectorColumn()), $dimensions];
        }

        try {
            $table = Identifier::quoteTable($corpus->vectorTable());
            $key = Identifier::quote($corpus->vectorKeyColumn());
            $column = Identifier::quote($corpus->vectorColumn());
            $constraints = [];
            foreach ($corpus->vectorConstraints() as $constrained => $value) {
                if (! is_int($value) && (! is_string($value) || ! Text::storable($value))) {
                    throw new InvalidCorpus("Corpus {$name} constrains its vectors with a value that is no integer or text.");
                }
                $constraints[Identifier::quote((string) $constrained)] = $value;
            }
        } catch (InvalidIdentifier) {
            throw new InvalidCorpus("Corpus {$name} declares an invalid vector table or column name.");
        }
        if ($key === $column) {
            throw new InvalidCorpus("Corpus {$name} uses the vector column as its own key.");
        }

        return [$column, $dimensions, $table, $key, $constraints];
    }

    /**
     * @param  array<array-key, mixed>  $columns
     * @return array<string, string>
     */
    private static function quoteAll(array $columns): array
    {
        $quoted = [];
        foreach ($columns as $column) {
            if (! is_string($column)) {
                throw new InvalidCorpus('A corpus declares its columns as strings.');
            }
            $quoted[$column] = Identifier::quote($column);
        }

        return $quoted;
    }
}

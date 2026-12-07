<?php

declare(strict_types=1);

namespace Citable\Retrieval\Tests\Fixtures;

use Citable\Retrieval\Corpus;

/** The test corpus: a table of short notes the tests create themselves. */
final readonly class NotesCorpus implements Corpus
{
    /**
     * @param  array<string, string>  $weightedFields
     * @param  list<string>  $requiredScopeColumns
     * @param  list<string>  $optionalScopeColumns
     * @param  list<string>  $filterColumns
     * @param  list<string>  $floatFilterColumns
     */
    public function __construct(
        private string $table = 'notes',
        private string $keyColumn = 'id',
        private string $textColumn = 'body',
        private string $searchVectorColumn = 'search_vector',
        private array $weightedFields = ['title' => 'A', 'body' => 'D'],
        private array $requiredScopeColumns = ['tenant_id'],
        private array $optionalScopeColumns = ['team'],
        private array $filterColumns = ['rating', 'team', 'noted_at', 'weight'],
        private array $floatFilterColumns = ['weight'],
        private string $name = 'notes',
    ) {}

    public function name(): string
    {
        return $this->name;
    }

    public function table(): string
    {
        return $this->table;
    }

    public function keyColumn(): string
    {
        return $this->keyColumn;
    }

    public function textColumn(): string
    {
        return $this->textColumn;
    }

    public function searchVectorColumn(): string
    {
        return $this->searchVectorColumn;
    }

    public function weightedFields(): array
    {
        return $this->weightedFields;
    }

    public function requiredScopeColumns(): array
    {
        return $this->requiredScopeColumns;
    }

    public function optionalScopeColumns(): array
    {
        return $this->optionalScopeColumns;
    }

    public function filterColumns(): array
    {
        return $this->filterColumns;
    }

    public function floatFilterColumns(): array
    {
        return $this->floatFilterColumns;
    }
}

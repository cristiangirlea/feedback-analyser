<?php

declare(strict_types=1);

namespace Citable\Retrieval\Tests\Fixtures;

use Citable\Retrieval\VectorCorpus;

/** The test notes with a vector column the tests fill with hand-made vectors. */
final readonly class VectorNotesCorpus implements VectorCorpus
{
    public function __construct(
        private int $dimensions = 3,
        private string $vectorColumn = 'embedding',
        private NotesCorpus $notes = new NotesCorpus,
    ) {}

    public function vectorColumn(): string
    {
        return $this->vectorColumn;
    }

    public function vectorDimensions(): int
    {
        return $this->dimensions;
    }

    public function name(): string
    {
        return $this->notes->name();
    }

    public function table(): string
    {
        return $this->notes->table();
    }

    public function keyColumn(): string
    {
        return $this->notes->keyColumn();
    }

    public function textColumn(): string
    {
        return $this->notes->textColumn();
    }

    public function searchVectorColumn(): string
    {
        return $this->notes->searchVectorColumn();
    }

    public function weightedFields(): array
    {
        return $this->notes->weightedFields();
    }

    public function requiredScopeColumns(): array
    {
        return $this->notes->requiredScopeColumns();
    }

    public function optionalScopeColumns(): array
    {
        return $this->notes->optionalScopeColumns();
    }

    public function filterColumns(): array
    {
        return $this->notes->filterColumns();
    }

    public function floatFilterColumns(): array
    {
        return $this->notes->floatFilterColumns();
    }
}

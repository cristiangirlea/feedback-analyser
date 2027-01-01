<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Citable\Retrieval\Answer\AnswerOutcome;
use Citable\Retrieval\Mode;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property list<array{claim: int, comment_id: int, quote: string|null}> $citations
 */
class Question extends Model
{
    use BelongsToWorkspace;

    protected $fillable = [
        'masked_question', 'filters', 'retrieval_mode', 'ranking_version', 'scores', 'retrieved_ids',
        'answer', 'citations', 'check_results', 'outcome', 'writer',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'retrieval_mode' => Mode::class, 'outcome' => AnswerOutcome::class,
            'filters' => 'array', 'scores' => 'array', 'retrieved_ids' => 'array',
            'citations' => 'array', 'check_results' => 'array',
        ];
    }

    public function citationDeleted(int $index): bool
    {
        return $this->citations[$index]['quote'] === null;
    }

    public function lostEvidence(): bool
    {
        return $this->citations !== [] && ! array_any($this->citations, fn (array $citation): bool => $citation['quote'] !== null);
    }
}

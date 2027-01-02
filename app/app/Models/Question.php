<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use Citable\Retrieval\Answer\AnswerOutcome;
use Citable\Retrieval\Mode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;

/**
 * @property int $id
 * @property string $masked_question
 * @property string|null $answer
 * @property string|null $writer
 * @property string|null $feedback
 * @property Carbon|null $created_at
 * @property Mode $retrieval_mode
 * @property AnswerOutcome $outcome
 * @property array<string, mixed> $filters
 * @property array<string, mixed> $check_results
 * @property list<int> $retrieved_ids
 * @property list<array{claim: int, comment_id: int, quote: string|null, comment_deleted?: bool}> $citations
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

    /** @return list<int> */
    public function commentIds(bool $read): array
    {
        if ($read) {
            return $this->writer === null ? [] : ($this->check_results['read_ids'] ?? $this->retrieved_ids);
        }

        return array_column(array_filter($this->citations, fn (array $item): bool => $item['quote'] !== null), 'comment_id');
    }

    /** @return list<string> */
    public function claimTexts(): array
    {
        if ($this->answer === null) {
            return [];
        }
        // Earlier answers came only from the writer that flattened line breaks.
        if (! isset($this->check_results['claim_bytes'])) {
            return explode("\n", $this->answer);
        }

        $offset = 0;
        $texts = [];
        foreach ($this->check_results['claim_bytes'] as $bytes) {
            $texts[] = substr($this->answer, $offset, $bytes);
            $offset += $bytes + 1;
        }

        return $texts;
    }

    /**
     * @param  list<array{comment_id: int|string, quote: string|null}>  $citations
     * @return list<int>
     */
    public static function citationNumbers(#[\SensitiveParameter] array $citations): array
    {
        $seen = [];
        $numbers = [];
        foreach ($citations as $item) {
            $key = $item['comment_id'].':'.$item['quote'];
            $numbers[] = $seen[$key] ??= count($seen) + 1;
        }

        return $numbers;
    }

    public function confidence(): ?string
    {
        $edges = Config::get('ask.bands.'.$this->retrieval_mode->value);
        $score = $this->check_results['deciding_score'] ?? null;
        $threshold = $this->check_results['threshold'] ?? null;
        if ($this->outcome !== AnswerOutcome::Answered || $score === null || $threshold === null
            || $score < $threshold || ! isset($edges[0], $edges[1])) {
            return null;
        }

        return match (true) {
            $score >= $edges[1] => 'high',
            $score >= $edges[0] => 'medium',
            default => 'low',
        };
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

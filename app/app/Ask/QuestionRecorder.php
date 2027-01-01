<?php

namespace App\Ask;

use App\Comments\CommentSearch;
use App\Models\Comment;
use App\Models\Question;
use App\Support\WorkspaceContext;
use App\Support\WorkspaceLocks;
use Citable\Retrieval\Record\AnswerRecord;
use Citable\Retrieval\Record\AnswerRecorder;
use Illuminate\Support\Facades\DB;
use LogicException;
use PDOException;

final class QuestionRecorder implements AnswerRecorder
{
    private const int STORE_TIMEOUT_SECONDS = 30;

    public private(set) int $id;

    /** @param array<string, mixed> $filters */
    public function __construct(
        #[\SensitiveParameter] private readonly string $question,
        #[\SensitiveParameter] private readonly array $filters,
    ) {}

    public function record(#[\SensitiveParameter] AnswerRecord $record): void
    {
        $workspace = app(WorkspaceContext::class)->id();
        if (DB::transactionLevel() === 0 || $workspace === null || (string) $workspace !== $record->scopeValue) {
            throw new LogicException('A question needs its workspace and recording transaction.');
        }

        try {
            DB::select("select set_config('statement_timeout', ?, true)", [self::STORE_TIMEOUT_SECONDS.'s'], false);
            app(WorkspaceLocks::class)->workspace();
            $this->store($record, $workspace);
        } catch (PDOException) {
            throw new AnswerNotStored('The answer could not be stored.');
        }
    }

    private function store(#[\SensitiveParameter] AnswerRecord $record, int $workspace): void
    {
        $search = CommentSearch::record($record->searchId, $workspace) ?? throw new LogicException('Missing search record.');
        $hits = json_decode($search->results, true, flags: JSON_THROW_ON_ERROR);
        $ids = array_column($hits, 'key');
        $live = Comment::query()->whereKey($ids)->pluck('id');

        $citations = [];
        foreach ($record->claims as $index => $claim) {
            foreach ($claim['citations'] as $citation) {
                $citations[] = [
                    'claim' => $index,
                    'comment_id' => $citation['key'],
                    'quote' => $live->containsStrict($citation['key']) ? $citation['quote'] : null,
                ];
            }
        }

        $row = new Question([
            'masked_question' => $this->question,
            'filters' => $this->filters,
            'retrieval_mode' => $record->mode,
            'ranking_version' => $search->ranking_version,
            'scores' => array_column($hits, 'score'),
            'retrieved_ids' => $ids,
            'outcome' => $record->outcome,
            'writer' => $record->writer,
            'answer' => $record->claims === [] ? null : implode("\n", array_column($record->claims, 'text')),
            'citations' => $citations,
            'check_results' => [
                'dropped' => $record->droppedCounts,
                'threshold' => $record->threshold,
                'deciding_score' => $record->decidingScore,
            ],
        ]);
        if (! $row->save()) {
            throw new AnswerNotStored('The answer could not be stored.');
        }
        $this->id = $row->id;
    }
}

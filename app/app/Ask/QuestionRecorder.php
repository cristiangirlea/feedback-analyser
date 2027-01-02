<?php

namespace App\Ask;

use App\Comments\CommentSearch;
use App\Models\Comment;
use App\Models\Question;
use App\Support\Audit;
use App\Support\WorkspaceContext;
use App\Support\WorkspaceLocks;
use Citable\Retrieval\Answer\Writer;
use Citable\Retrieval\Record\AnswerRecord;
use Citable\Retrieval\Record\AnswerRecorder;
use Closure;
use Illuminate\Support\Facades\DB;
use LogicException;
use PDOException;

final class QuestionRecorder implements AnswerRecorder
{
    private const int STORE_TIMEOUT_SECONDS = 30;

    public private(set) int $id;

    /**
     * @param  array<string, mixed>  $filters
     * @param  (Closure(): int)|null  $lockForWrite
     */
    public function __construct(
        #[\SensitiveParameter] private readonly string $question,
        #[\SensitiveParameter] private readonly array $filters,
        private readonly Writer $writer,
        private readonly ?Closure $lockForWrite,
    ) {}

    public function record(#[\SensitiveParameter] AnswerRecord $record): void
    {
        $workspace = app(WorkspaceContext::class)->id();
        if (DB::transactionLevel() === 0 || $workspace === null || (string) $workspace !== $record->scopeValue) {
            throw new LogicException('A question needs its workspace and recording transaction.');
        }

        try {
            DB::select("select set_config('statement_timeout', ?, true)", [self::STORE_TIMEOUT_SECONDS.'s'], false);
            $user = null;
            if ($this->lockForWrite === null) {
                app(WorkspaceLocks::class)->workspace();
            } else {
                $user = ($this->lockForWrite)();
            }
            $this->store($record, $workspace);
            if ($user !== null) {
                Audit::record('question.asked', 'question', $this->id, $user);
            }
        } catch (PDOException $failure) {
            throw new AnswerNotStored((string) $failure->getCode());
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
                    'quote' => $citation['quote'],
                ];
            }
        }

        // Number before losing quotes so distinct quotes still have distinct numbers after deletion.
        $numbers = Question::citationNumbers($citations);
        foreach ($citations as $index => $citation) {
            if (! $live->containsStrict($citation['comment_id'])) {
                $citations[$index]['quote'] = null;
                // The comment vanished during writing. We cannot infer that the whole source went.
                $citations[$index]['comment_deleted'] = true;
            }
        }
        $texts = array_column($record->claims, 'text');
        $read = $this->writer instanceof ModelWriter ? $this->writer->readIds : $ids;
        $row = new Question([
            'masked_question' => $this->question,
            'filters' => $this->filters,
            'retrieval_mode' => $record->mode,
            'ranking_version' => $search->ranking_version,
            'scores' => array_column($hits, 'score'),
            'retrieved_ids' => $ids,
            'outcome' => $record->outcome,
            'writer' => $record->writer,
            'answer' => $record->claims === [] ? null : implode("\n", $texts),
            'citations' => $citations,
            'check_results' => [
                'claim_bytes' => array_map(strlen(...), $texts),
                'citation_numbers' => $numbers,
                'read_ids' => $record->writer === null ? [] : $read,
                'dropped' => $record->droppedCounts,
                'threshold' => $record->threshold,
                'deciding_score' => $record->decidingScore,
            ],
        ]);
        if (! $row->save()) {
            throw new AnswerNotStored;
        }
        $this->id = $row->id;
    }
}

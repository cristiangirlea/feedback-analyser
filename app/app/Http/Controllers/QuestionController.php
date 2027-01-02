<?php

namespace App\Http\Controllers;

use App\Ask\AnswerNotStored;
use App\Ask\Ask;
use App\Ask\AskPlaces;
use App\Ask\MaskingFailed;
use App\Ask\ModelFailure;
use App\Bridge\BridgeCalls;
use App\Comments\CommentFilter;
use App\Comments\ListQuery;
use App\Imports\Reading\Text;
use App\Models\Question;
use App\Models\Source;
use App\Search\AskSearch;
use App\Support\Audit;
use Citable\Retrieval\Exceptions\InvalidConfiguration;
use Citable\Retrieval\Exceptions\InvalidQuery;
use Citable\Retrieval\Exceptions\InvalidScope;
use Citable\Retrieval\Exceptions\InvalidVector;
use Citable\Retrieval\Exceptions\RerankFailed;
use Citable\Retrieval\Exceptions\SearchFailed;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\Cursor;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use PhpAiBridge\Client;

final class QuestionController extends Controller
{
    /** @param array<string, string|null> $cause */
    private static function refuse(string $code, int $status = 422, array $cause = []): never
    {
        // A refusal is not reported by itself; the log gets fixed codes and setting names, never a message with values.
        if ($status >= 500 && $code !== 'ask_busy') {
            Log::error('A question was not answered.', ['code' => $code] + $cause);
        }
        throw new HttpResponseException(response()->json(['code' => $code], $status, $code === 'ask_busy' ? ['Retry-After' => '5'] : []));
    }

    /** @return array<string, mixed> */
    private static function body(Request $request): array
    {
        // Read the original JSON so whitespace in a label and an explicit null survive.
        $body = json_decode($request->getContent());
        if (! $request->isJson() || ! is_object($body)) {
            self::refuse('invalid_fields');
        }

        return (array) $body;
    }

    /** @param array<string, mixed> $fields */
    private static function filter(#[\SensitiveParameter] array $fields): CommentFilter
    {
        $labels = $fields['label'] ?? $fields['labels'] ?? [];
        if (array_key_exists('label', $fields) && array_key_exists('labels', $fields)) {
            self::refuse('invalid_fields');
        }
        unset($fields['label'], $fields['labels']);
        foreach ($fields as $key => $value) {
            if (! in_array($key, ['source', 'import', 'from', 'to', 'rating', 'language', 'theme', 'theme_sentiment'], true)
                || ($value !== null && ! is_string($value) && ! is_int($value))) {
                self::refuse('invalid_fields');
            }
        }
        if (! is_array($labels) || count($labels) > CommentFilter::MAX_LABELS) {
            self::refuse('invalid_fields');
        }
        foreach ($labels as $pair) {
            if (! is_object($pair) || count((array) $pair) !== 2 || ! is_string($pair->name ?? null) || ! is_string($pair->value ?? null)) {
                self::refuse('invalid_fields');
            }
        }

        try {
            return CommentFilter::fromQuery(ListQuery::parse(http_build_query($fields + ['label' => $labels])));
        } catch (ValidationException) {
            self::refuse('invalid_fields');
        }
    }

    public function store(Request $request, AskPlaces $places): JsonResponse
    {
        Gate::authorize('ask', $this->currentWorkspace());
        $body = self::body($request);
        $text = $body['question'] ?? null;
        unset($body['question']);
        if (! is_string($text) || ! Text::isValid($text) || BridgeCalls::blank($text)) {
            self::refuse('invalid_question');
        }
        $limit = min(Client::MAX_TEXT_CHARACTERS, Config::integer('masking.max_text_chars'),
            Config::integer('embedding.window_chars'), Config::integer('retrieval.max_query_length'));
        if (mb_strlen($text) > $limit) {
            self::refuse('question_too_long');
        }
        $filter = self::filter($body);
        $lock = function () use ($request): int {
            $this->lockForWrite($request);
            Gate::authorize('ask', $this->currentWorkspace());

            return $this->user($request)->id;
        };
        try {
            $question = $places->run($this->user($request)->id, fn () => app(Ask::class)->answer($text, $filter, $lock));
        } catch (InvalidQuery) {
            self::refuse('question_unmaskable');
        } catch (InvalidScope $failure) {
            if ($failure->getCode() !== Ask::TOO_BROAD) {
                throw $failure;
            }
            self::refuse('filter_too_broad');
        } catch (InvalidVector $failure) {
            if ($failure->getCode() === AskSearch::NO_MODEL) {
                self::refuse('no_embedding_model', 409);
            }
            self::refuse('embedding_failed', 503);
        } catch (MaskingFailed) {
            self::refuse('masking_failed', 503);
        } catch (InvalidConfiguration $failure) {
            self::refuse('search_not_configured', 503, ['setting' => $failure->getMessage()]);
        } catch (SearchFailed $failure) {
            self::refuse('search_failed', 503, ['sqlstate' => $failure->sqlState]);
        } catch (RerankFailed) {
            self::refuse('rerank_failed', 503);
        } catch (ModelFailure $failure) {
            self::refuse($failure->reason, 503);
        } catch (AnswerNotStored $failure) {
            self::refuse('answer_not_stored', 503, ['sqlstate' => $failure->sqlState]);
        }
        if ($question === null) {
            self::refuse('ask_busy', 503);
        }

        return response()->json(['data' => $this->snapshot(fn () => self::detail($question->id))], 201);
    }

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('view', $this->currentWorkspace());
        [$size, $after] = $this->pageRequest($request->query(), 'id');

        return $this->snapshot(function () use ($size, $after) {
            $query = Question::query();
            $total = (clone $query)->count();
            if ($after !== null) {
                $query->where('id', '<', $after);
            }
            $rows = $query->orderByDesc('id')->limit($size + 1)->get(['id', 'masked_question', 'outcome', 'feedback', 'created_at']);
            $page = $rows->take($size);
            $last = $page->last();
            $next = $last !== null && $rows->count() > $size ? (new Cursor(['id' => $last->id], true))->encode() : null;

            return response()->json(['data' => $page->map(self::row(...)), 'meta' => [
                'per_page' => $size, 'next_cursor' => $next, 'total' => $total,
            ]]);
        });
    }

    public function show(string $workspace, string $question): JsonResponse
    {
        Gate::authorize('view', $this->currentWorkspace());

        return response()->json(['data' => $this->snapshot(fn () => self::detail((int) $question))]);
    }

    public function feedback(Request $request, string $workspace, string $question): JsonResponse
    {
        Gate::authorize('ask', $this->currentWorkspace());

        return DB::transaction(function () use ($request, $question) {
            $this->lockForWrite($request);
            Gate::authorize('ask', $this->currentWorkspace());
            $row = Question::query()->findOrFail((int) $question);
            $body = self::body($request);
            if (array_keys($body) !== ['feedback'] || ! in_array($body['feedback'], ['up', 'down', null], true)) {
                self::refuse('invalid_feedback');
            }
            $row->feedback = $body['feedback'];
            $row->saveOrFail();
            Audit::record('question.feedback', 'question', $row->id, $this->user($request)->id);

            return response()->json(['data' => self::detail($row->id)]);
        });
    }

    /** @return array<string, mixed> */
    private static function row(Question $question): array
    {
        return [
            'id' => $question->id, 'masked_question' => $question->masked_question,
            'outcome' => $question->outcome->value, 'feedback' => $question->feedback,
            'created_at' => $question->created_at?->toIso8601ZuluString(),
        ];
    }

    /** @return array{count: int, query: string|null} */
    private static function figure(?string $query): array
    {
        $count = $query === null ? 0 : CommentFilter::fromQuery(ListQuery::parse($query))->comments()->count();

        return ['count' => $count, 'query' => $query];
    }

    /** @return array<string, mixed> */
    private static function detail(int $id): array
    {
        $question = Question::query()->findOrFail($id);
        $filters = $question->filters;
        $unmatched = ($filters['unmatched_language'] ?? false) || (array_key_exists('label', $filters) && $filters['label'] === null);
        unset($filters['q'], $filters['unmatched_language']);
        $citedQuery = "question={$id}&part=cited";
        $cited = CommentFilter::fromQuery(ListQuery::parse($citedQuery))->comments()
            ->get(['id', 'source_id', 'commented_at', 'rating'])->keyBy('id');
        $sources = Source::query()->whereKey($cited->pluck('source_id')->all())->pluck('name', 'id');
        $claims = array_map(fn (string $text): array => ['text' => $text, 'citations' => []], $question->claimTexts());
        $numbers = $question->check_results['citation_numbers'] ?? Question::citationNumbers($question->citations);
        $citations = [];
        foreach ($question->citations as $index => $item) {
            $number = $numbers[$index];
            if (! in_array($number, $claims[$item['claim']]['citations'], true)) {
                $claims[$item['claim']]['citations'][] = $number;
            }
            $comment = $cited->get($item['comment_id']);
            $deleted = $comment === null || $item['quote'] === null;
            $citations[$number] = [
                'number' => $number, 'comment_id' => $item['comment_id'], 'quote' => $deleted ? null : $item['quote'],
                'date' => $comment?->commented_at?->toIso8601ZuluString(), 'rating' => $comment?->rating,
                'source_name' => $comment === null ? null : $sources->get($comment->source_id), 'deleted' => $deleted,
            ] + ($deleted ? ['note' => ($item['comment_deleted'] ?? false) ? 'comment deleted' : 'source deleted'] : []);
        }

        return self::row($question) + [
            'filters' => (object) $filters, 'retrieval_mode' => $question->retrieval_mode->value,
            'claims' => $claims, 'citations' => array_values($citations),
            'lost_evidence' => $question->citations !== [] && $cited->isEmpty(),
            'figures' => [
                'cited' => ['count' => $cited->count(), 'query' => $citedQuery],
                'read' => self::figure("question={$id}&part=read"),
                'in_filters' => self::figure($unmatched ? null : http_build_query($filters)),
            ],
            'confidence' => $question->confidence(),
        ];
    }
}

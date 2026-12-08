<?php

namespace App\Comments;

use App\Enums\RowStatus;
use App\Models\Comment;
use App\Models\ImportRow;
use App\Search\CommentCorpus;
use Carbon\CarbonImmutable;
use Citable\Retrieval\Operator;
use Citable\Retrieval\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * The filter of the comment list, read from the query string: source, import, period, rating,
 * language, label values and the search words. A list and its count are both built by
 * comments(), so a number and its rows can never come from two filters.
 */
final readonly class CommentFilter
{
    public const int MAX_LABELS = 5;

    public const int MAX_QUERY_CHARACTERS = 1000;

    // Ids are bounded as in the routes, so an oversized number is refused, not a database error.
    private const string ID = 'regex:/^[1-9][0-9]{0,17}$/';

    // A label column is a column name of a mapping: at most 64 characters without control characters.
    private const string LABEL_COLUMN = '/^[^\p{Cc}]{1,64}$/u';

    /**
     * @param  array<string, string>  $labels  label column to the value it must have
     */
    private function __construct(
        public ?int $source,
        public ?int $import,
        public ?CarbonImmutable $from,
        public ?CarbonImmutable $until,
        public ?int $rating,
        public ?string $language,
        public array $labels,
        public ?string $query,
    ) {}

    public static function fromRequest(Request $request): self
    {
        $given = Validator::make($request->query(), [
            'source' => ['sometimes', 'nullable', 'string', self::ID],
            'import' => ['sometimes', 'nullable', 'string', self::ID],
            'from' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'rating' => ['sometimes', 'nullable', 'integer', 'between:-32768,32767'],
            'language' => ['sometimes', 'nullable', 'string', 'max:35', 'regex:/^[A-Za-z0-9_-]+$/'],
            'q' => ['sometimes', 'nullable', 'string', 'max:'.self::MAX_QUERY_CHARACTERS],
        ])->validate();

        if (isset($given['from'], $given['to']) && $given['to'] < $given['from']) {
            throw ValidationException::withMessages(['to' => ['The end of the period is before its start.']]);
        }

        $query = isset($given['q']) ? trim((string) $given['q']) : null;

        return new self(
            isset($given['source']) ? (int) $given['source'] : null,
            isset($given['import']) ? (int) $given['import'] : null,
            isset($given['from']) ? CarbonImmutable::createFromFormat('!Y-m-d', $given['from'], 'UTC') ?: null : null,
            // The whole of the last day is in the period.
            isset($given['to']) ? (CarbonImmutable::createFromFormat('!Y-m-d', $given['to'], 'UTC') ?: null)?->addDay() : null,
            isset($given['rating']) ? (int) $given['rating'] : null,
            $given['language'] ?? null,
            self::labels($request->query('label')),
            $query === '' ? null : $query,
        );
    }

    /**
     * Every comment of the workspace that passes the filter, the search words aside: the query
     * for a list, and the same query for its count.
     *
     * @return Builder<Comment>
     */
    public function comments(): Builder
    {
        $comments = Comment::query()
            ->when($this->source !== null, fn (Builder $query) => $query->where('source_id', $this->source))
            ->when($this->from !== null, fn (Builder $query) => $query->where('commented_at', '>=', $this->from?->format('Y-m-d H:i:s')))
            ->when($this->until !== null, fn (Builder $query) => $query->where('commented_at', '<', $this->until?->format('Y-m-d H:i:s')))
            ->when($this->rating !== null, fn (Builder $query) => $query->where('rating', $this->rating))
            ->when($this->language !== null, fn (Builder $query) => $query->where('language', $this->language))
            // The comments an import added: their rows were stored by it, and a comment's dedup key is its row's.
            ->when($this->import !== null, fn (Builder $query) => $query->whereIn('dedup_key', ImportRow::query()
                ->select('dedup_key')
                ->where('import_id', $this->import)
                ->where('status', RowStatus::Stored)));

        foreach ($this->labels as $column => $value) {
            // A containment test on a bound object, also for a column named like a number; nothing sent enters the statement.
            $comments->whereRaw('labels @> ?::jsonb', [json_encode([$column => $value], JSON_FORCE_OBJECT | JSON_THROW_ON_ERROR)]);
        }

        return $comments;
    }

    /**
     * The part of the filter the retrieval package can apply inside its search: the workspace,
     * the source, the period, the rating and the language. The import and the labels are applied
     * to its results by comments().
     */
    public function scope(int $workspaceId): Scope
    {
        $scope = Scope::where(CommentCorpus::SCOPE_COLUMN, $workspaceId);

        if ($this->source !== null) {
            $scope = $scope->andWhere('source_id', $this->source);
        }
        if ($this->from !== null) {
            $scope = $scope->filter('commented_at', Operator::AtLeast, $this->from->format('Y-m-d H:i:s'));
        }
        if ($this->until !== null) {
            $scope = $scope->filter('commented_at', Operator::LessThan, $this->until->format('Y-m-d H:i:s'));
        }
        if ($this->rating !== null) {
            $scope = $scope->filter('rating', Operator::Equals, $this->rating);
        }
        if ($this->language !== null) {
            $scope = $scope->filter('language', Operator::Equals, $this->language);
        }

        return $scope;
    }

    /**
     * `label[<column>]=<value>`, at most five. A refusal names the field, never a column or a value that was sent.
     *
     * @return array<string, string>
     */
    private static function labels(mixed $given): array
    {
        if ($given === null) {
            return [];
        }

        // label[]=x names no column, so a list is refused rather than read as column "0".
        if (! is_array($given) || $given === [] || array_is_list($given) || count($given) > self::MAX_LABELS) {
            self::refuseLabels();
        }

        $labels = [];
        foreach ($given as $column => $value) {
            $column = (string) $column;
            if (preg_match(self::LABEL_COLUMN, $column) !== 1 || ! is_string($value) || $value === ''
                || preg_match('//u', $value) !== 1 || mb_strlen($value) > 255) {
                self::refuseLabels();
            }
            $labels[$column] = $value;
        }

        return $labels;
    }

    private static function refuseLabels(): never
    {
        throw ValidationException::withMessages([
            'label' => ['Each label filter is label[column]=value: at most '.self::MAX_LABELS.', a column of at most 64 characters and a value of at most 255.'],
        ]);
    }
}

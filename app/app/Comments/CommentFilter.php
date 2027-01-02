<?php

namespace App\Comments;

use App\Enums\RowStatus;
use App\Imports\Reading\Text;
use App\Models\Comment;
use App\Models\Question;
use App\Search\CommentCorpus;
use App\Themes\Mentions;
use Carbon\CarbonImmutable;
use Citable\Retrieval\Operator;
use Citable\Retrieval\Scope;
use Citable\Retrieval\Settings;
use Illuminate\Database\Eloquent\Builder;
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

    public const int MAX_LABEL_VALUE_CHARACTERS = 255;

    // A comment's import is the first import that stored its row: the same rule as the search view and the answer.
    private const string FIRST_IMPORT = '(select r.import_id from import_rows r where r.workspace_id = comments.workspace_id'
        .' and r.dedup_key = comments.dedup_key and r.status = ? order by r.id limit 1)';

    // Ids are bounded as in the routes, so an oversized number is refused, not a database error.
    private const string ID = 'regex:/^[1-9][0-9]{0,17}$/';

    /**
     * @param  list<array{string, string}>  $labels  label column and the value it must have, at most one per column
     */
    private function __construct(
        public ?int $source,
        public ?int $import,
        public ?CarbonImmutable $from,
        public ?CarbonImmutable $until,
        public ?int $rating,
        public ?string $language,
        public array $labels,
        public ?string $words,
        public int|string|null $theme,
        public ?string $themeSentiment,
        public ?int $question,
        public ?string $part,
    ) {}

    public static function fromQuery(ListQuery $query, bool $board = false): self
    {
        return self::fromValues($query->values(), $query->labels, $board);
    }

    /**
     * @param  array<string, string>  $values
     * @param  list<array{name?: string, value?: string}>  $pairs
     */
    public static function fromValues(array $values, array $pairs = [], bool $board = false, bool $searchTheme = false): self
    {
        $given = Validator::make($values, [
            'question' => ['required_with:part', self::ID],
            'part' => ['required_with:question', 'in:cited,read'],
            'theme' => ['sometimes', 'regex:/^(none|[1-9][0-9]{0,17})$/D'],
            'theme_sentiment' => ['sometimes', 'in:negative,mixed'],
            'source' => ['sometimes', 'string', self::ID],
            'import' => ['sometimes', 'string', self::ID],
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d'],
            'rating' => ['sometimes', 'integer', 'between:-32768,32767'],
            'language' => ['sometimes', 'string', 'max:35', 'regex:/^[A-Za-z0-9_-]+$/D'],
        ])->validate();

        if (isset($given['from'], $given['to']) && $given['to'] < $given['from']) {
            throw ValidationException::withMessages(['to' => ['The end of the period is before its start.']]);
        }

        if ($board) {
            foreach (['q', 'theme', 'theme_sentiment', 'question', 'part'] as $field) {
                if (isset($values[$field]) && $values[$field] !== '') {
                    throw ValidationException::withMessages([$field => ['This filter is only available in the comment list.']]);
                }
            }
        }
        if (isset($given['question']) && trim($values['q'] ?? '') !== '') {
            throw ValidationException::withMessages(['question' => ['Choose a question or search words, one at a time.']]);
        }
        $theme = $given['theme'] ?? null;
        if (! $searchTheme && $theme !== null && trim($values['q'] ?? '') !== '') {
            throw ValidationException::withMessages(['theme' => ['Choose a theme or search words, one at a time.']]);
        }
        if (isset($given['theme_sentiment']) && $theme === null) {
            throw ValidationException::withMessages(['theme_sentiment' => ['Choose a theme to filter its sentiment.']]);
        }

        // Every filter field is refused before the words, whose check reads the search settings.
        $labels = self::labels($pairs);
        $words = isset($values['q']) ? trim(self::words($values['q'])) : null;

        return new self(
            isset($given['source']) ? (int) $given['source'] : null,
            isset($given['import']) ? (int) $given['import'] : null,
            isset($given['from']) ? CarbonImmutable::createFromFormat('!Y-m-d', $given['from'], 'UTC') ?: null : null,
            // The whole of the last day is in the period.
            isset($given['to']) ? (CarbonImmutable::createFromFormat('!Y-m-d', $given['to'], 'UTC') ?: null)?->addDay() : null,
            isset($given['rating']) ? (int) $given['rating'] : null,
            $given['language'] ?? null,
            $labels,
            $words === '' ? null : $words,
            $theme === 'none' || $theme === null ? $theme : (int) $theme,
            $given['theme_sentiment'] ?? null,
            isset($given['question']) ? (int) $given['question'] : null,
            $given['part'] ?? null,
        );
    }

    /**
     * The filter as it was applied, for the answer: the page renders its form and links from it.
     *
     * @return array{question?: int, part?: string|null, theme: int|string|null, theme_sentiment: string|null, q: string|null, source: int|null, import: int|null, from: string|null, to: string|null, rating: int|null, language: string|null, label: list<array{name: string, value: string}>}
     */
    public function applied(): array
    {
        return [
            ...($this->question === null ? [] : ['question' => $this->question, 'part' => $this->part]),
            'q' => $this->words,
            'theme' => $this->theme,
            'theme_sentiment' => $this->themeSentiment,
            'source' => $this->source,
            'import' => $this->import,
            'from' => $this->from?->format('Y-m-d'),
            'to' => $this->until?->subDay()->format('Y-m-d'),
            'rating' => $this->rating,
            'language' => $this->language,
            'label' => array_map(fn (array $label): array => ['name' => $label[0], 'value' => $label[1]], $this->labels),
        ];
    }

    /**
     * Every comment of the workspace that passes the filter, the search words aside: the query
     * for a list, and the same query for its count.
     *
     * @return Builder<Comment>
     */
    public function comments(bool $withPeriod = true): Builder
    {
        $comments = Comment::query()
            ->when($this->source !== null, fn (Builder $query) => $query->where('source_id', $this->source))
            ->when($withPeriod && $this->from !== null, fn (Builder $query) => $query->where('commented_at', '>=', $this->from?->format('Y-m-d H:i:s')))
            ->when($withPeriod && $this->until !== null, fn (Builder $query) => $query->where('commented_at', '<', $this->until?->format('Y-m-d H:i:s')))
            ->when($this->rating !== null, fn (Builder $query) => $query->where('rating', $this->rating))
            ->when($this->language !== null, fn (Builder $query) => $query->where('language', $this->language))
            // The comments an import added: their rows were stored by it, and a comment's dedup key is its row's.
            ->when($this->import !== null, fn (Builder $query) => $query->whereRaw(self::FIRST_IMPORT.' = ?', [RowStatus::Stored->value, $this->import]));

        foreach ($this->labels as [$column, $value]) {
            // A containment test on a bound object, also for a column named like a number; nothing sent enters the statement.
            $comments->whereRaw('labels @> ?::jsonb', [json_encode([$column => $value], JSON_FORCE_OBJECT | JSON_THROW_ON_ERROR)]);
        }

        if ($this->theme !== null) {
            $comments->whereIn('comments.id', Mentions::matching($this->theme, $this->themeSentiment));
        }

        if ($this->question !== null) {
            $question = Question::query()->find($this->question, ['writer', 'check_results', 'retrieved_ids', 'citations']);
            $comments->whereKey($question?->commentIds($this->part === 'read') ?? []);
        }

        return $comments;
    }

    /**
     * The filter as the retrieval package applies it inside its search, so its term statistics,
     * its ranking and its limit are all of the filtered comments: the workspace, the source, the
     * period, the rating, the language and the import as columns of the corpus, and for label
     * filters the ids of the comments that carry those labels.
     *
     * @param  list<int>|null  $labelled  the ids of the comments that pass the label filters, when there are any
     */
    public function scope(int $workspaceId, ?array $labelled = null): Scope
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
        if ($this->import !== null) {
            $scope = $scope->filter(CommentCorpus::IMPORT_COLUMN, Operator::Equals, $this->import);
        }
        if ($labelled !== null) {
            $scope = $scope->filter('id', Operator::In, $labelled);
        }

        return $scope;
    }

    /**
     * What the filter is, as text that is the same for the same filter: what a search cursor is bound to.
     */
    public function fingerprint(): string
    {
        $labels = $this->labels;
        // Compared as text, so names that read like equal numbers still sort one way.
        usort($labels, fn (array $a, array $b): int => strcmp($a[0], $b[0]) ?: strcmp($a[1], $b[1]));

        return hash('sha256', json_encode([
            $this->source,
            $this->import,
            $this->from?->format('Y-m-d'),
            $this->until?->format('Y-m-d'),
            $this->rating,
            $this->language,
            $labels,
            $this->words,
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * `label[<n>][name]=<column>&label[<n>][value]=<value>`, at most five, one per column. The
     * column travels as a value, so any column name reads back as itself. A refusal names the
     * field, never a column or a value that was sent.
     *
     * @param  list<array{name?: string, value?: string}>  $given
     * @return list<array{string, string}>
     */
    private static function labels(array $given): array
    {
        if (count($given) > self::MAX_LABELS) {
            self::refuseLabels();
        }

        $labels = [];
        $seen = [];
        foreach ($given as $pair) {
            if (! isset($pair['name'], $pair['value'])) {
                self::refuseLabels();
            }
            [$column, $value] = [$pair['name'], $pair['value']];
            // The import's own tests: a name as a column name is read, a value as text the database can hold.
            if (! Text::isName($column) || isset($seen[$column])
                || $value === '' || ! Text::isValid($value) || mb_strlen($value) > self::MAX_LABEL_VALUE_CHARACTERS) {
                self::refuseLabels();
            }
            $seen[$column] = true;
            $labels[] = [$column, $value];
        }

        return $labels;
    }

    /**
     * The search words as sent, if the retrieval package would take them: refused here, before a
     * cursor, a shortcut or the search can read them. The refusal names the field only.
     */
    private static function words(string $sent): string
    {
        $settings = app(Settings::class);
        $limit = $settings->maxQueryLength;

        if (! Text::isValid($sent) || mb_strlen($sent) > $limit) {
            throw ValidationException::withMessages(['q' => ["The search words must be UTF-8 text without NUL characters, of at most {$limit} characters."]]);
        }
        if (trim($sent) !== '') {
            // A search will run, so a digest setting it cannot run with stops it here, before any shortcut or cursor.
            $settings->digestKey();
        }

        return $sent;
    }

    public static function refuseLabels(): never
    {
        throw ValidationException::withMessages([
            'label' => ['Each label filter is label[n][name]=column and label[n][value]=value: at most '.self::MAX_LABELS
                .', one per column, a column name as an import reads one and a value of at most '.self::MAX_LABEL_VALUE_CHARACTERS.' characters of text.'],
        ]);
    }
}

<?php

declare(strict_types=1);

namespace Citable\Retrieval;

use Citable\Retrieval\Exceptions\InvalidBudget;
use Citable\Retrieval\Exceptions\InvalidConfiguration;
use Citable\Retrieval\Exceptions\InvalidCorpus;
use Citable\Retrieval\Exceptions\InvalidQuery;
use Citable\Retrieval\Exceptions\InvalidVector;
use Citable\Retrieval\Exceptions\LimitOutOfBounds;
use Citable\Retrieval\Exceptions\SearchFailed;
use Citable\Retrieval\Exceptions\UnknownRanking;
use Citable\Retrieval\Internal\CorpusShape;
use Citable\Retrieval\Internal\FusedSearch;
use Citable\Retrieval\Internal\KeywordSearch;
use Citable\Retrieval\Internal\RerankedSearch;
use Citable\Retrieval\Internal\RerankRead;
use Citable\Retrieval\Internal\ScopeClause;
use Citable\Retrieval\Internal\Text;
use Citable\Retrieval\Internal\VectorQuery;
use Citable\Retrieval\Internal\VectorSearch;
use Citable\Retrieval\Ranking\FusionVersion;
use Citable\Retrieval\Ranking\RankingRegistry;
use Citable\Retrieval\Ranking\RankingVersion;
use Citable\Retrieval\Ranking\VectorRankingVersion;
use Citable\Retrieval\Record\SearchRecord;
use Citable\Retrieval\Record\SearchRecorder;
use Citable\Retrieval\Rerank\Reranker;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\QueryException;
use PDOException;
use Throwable;
use UnexpectedValueException;

/** Runs a scoped search of a corpus and records it in the same call. */
final readonly class Retriever
{
    /** No search returns more rows than this, whatever the request or the settings say. */
    public const int MAX_LIMIT = 100;

    public function __construct(
        private ConnectionResolverInterface $connections,
        private RankingRegistry $rankings,
        private SearchRecorder $recorder,
        private Settings $settings = new Settings,
        private ?Reranker $reranker = null,
    ) {}

    /**
     * Every search that returns has its record, and a search that throws before its transaction
     * commits writes none.
     *
     * Outside a caller's transaction the search statement and the record insert run in one
     * transaction the package begins and ends itself; whatever is thrown, the connection is left
     * with no open transaction. A host listener that throws after the commit is beyond the
     * package: the record then exists although the call threw. Inside a caller's transaction
     * the package works under a savepoint of its own that it always releases; the record then
     * lives and dies with the caller's transaction, while the returned id stays in the caller's
     * hands. A recorder that writes elsewhere is outside both.
     *
     * The call has one time budget (the timeout_ms setting): the record insert gets what the
     * search statement left of it. The budget starts when the package's first statement is sent,
     * so establishing the connection is outside it, and it bounds the search and record
     * statements, not the commit. A refusal is thrown before any query runs. A database error,
     * also running out of the budget, is rethrown as SearchFailed, which is built from the
     * SQLSTATE code alone.
     *
     * In the fused mode with rerank the candidates are read in one transaction, the reranker runs
     * with none open, and the record is written in a second one; inside a caller's transaction all
     * three run under the package's savepoint, so the reranker runs inside the caller's
     * transaction. The reranker has a budget of its own (rerank_timeout_ms, or the request's): its
     * time is not taken from timeout_ms, and a search whose statements left nothing of timeout_ms
     * fails before the reranker is called. A reranker that fails, answers late or answers wrongly
     * ends the search with RerankFailed, and no record is written; the package never falls back to
     * the fused list by itself.
     *
     * @throws Exceptions\RetrievalException
     */
    public function search(Corpus $corpus, #[\SensitiveParameter] SearchRequest $request): SearchResult
    {
        $started = hrtime(true);

        $shape = CorpusShape::of($corpus);
        if ($request->mode !== Mode::Keyword && $shape->vector === null) {
            throw new InvalidCorpus("Corpus {$shape->name} is not a vector corpus, so it cannot be searched in the {$request->mode->value} mode.");
        }
        $scope = ScopeClause::of($shape, $request->scope);
        $limit = $this->limit($request->limit);
        $query = $this->query($request->query);
        [$versionName, $keyword, $vector, $fusion] = $this->versions($request);
        if ($fusion !== null && $limit > $fusion->maxLimit) {
            throw new LimitOutOfBounds("Fusion {$fusion->name} returns at most {$fusion->maxLimit} rows.");
        }
        [$reranker, $rerankBudget] = $this->rerankStep($request, $query);
        $queryVector = $vector === null ? null : VectorQuery::of($request->vector, $vector, $shape);
        if ($request->mode === Mode::Vector && $query !== '') {
            throw new InvalidQuery('A vector search takes no words: the query vector is the query.');
        }
        if ($request->mode === Mode::Keyword && $request->vector !== null) {
            throw new InvalidVector('A keyword search takes no query vector.');
        }
        // A vector search has no words, so nothing of a query is kept for it.
        $words = $request->mode === Mode::Vector ? null : $query;
        $digestKey = $this->settings->digestKey();
        $connection = $this->connections->connection($this->settings->connection);
        // Laravel's vector query runs on PostgreSQL only, and would fail outside the package's own exceptions.
        if ($queryVector !== null && (! $connection instanceof Connection || $connection->getDriverName() !== 'pgsql')) {
            throw new InvalidConfiguration('The vector and fused modes need a PostgreSQL connection with pgvector.');
        }
        // The driver knows of a transaction the caller opened on it directly; the framework's level does not.
        $nested = $connection instanceof Connection
            ? $connection->getPdo()->inTransaction()
            : $connection->transactionLevel() > 0;

        // Writes the record with what the statements ($spent nanoseconds so far) left of the budget; the reranker's time is not counted.
        $write = function (Outcome $outcome, ?string $rerankerName, int $spent, ?string $outerTimeout, Hit ...$hits) use ($connection, $shape, $scope, $limit, $words, $versionName, $digestKey, $request, $started): SearchResult {
            $writeStarted = hrtime(true);
            $hits = array_values($hits);
            $record = new SearchRecord(
                id: self::uuid(),
                searchedAt: new DateTimeImmutable('now', new DateTimeZone('UTC')),
                corpus: $shape->name,
                mode: $request->mode,
                rankingVersion: $versionName,
                scopeColumn: $scope->firstColumn,
                scopeValue: $scope->firstValue,
                scope: $scope->data,
                queryDigest: $digestKey === null || $words === null ? null : hash_hmac('sha256', $words, $digestKey),
                queryText: $this->settings->storeQueryText ? $words : null,
                limit: $limit,
                hits: $hits,
                floorRefused: $outcome === Outcome::BelowFloor,
                durationMicroseconds: intdiv(hrtime(true) - $started, 1000),
                reranker: $rerankerName,
            );

            $remaining = $this->remaining($spent + hrtime(true) - $writeStarted);
            $this->timeout($connection, $remaining, false);
            $this->recorder->record($record);

            // A local setting outlives a savepoint, so a caller's transaction gets its own value back.
            if ($outerTimeout !== null) {
                $connection->select("SELECT set_config('statement_timeout', CAST(? AS text), true)", [$outerTimeout], false);
            }

            return new SearchResult($record->id, $hits, $outcome, $request->mode, $versionName, $limit, $rerankerName);
        };

        $sqlState = null;
        try {
            if ($reranker !== null && $fusion !== null && $keyword !== null && $vector !== null && $queryVector !== null) {
                $read = function () use ($connection, $nested, $shape, $scope, $fusion, $keyword, $vector, $query, $queryVector): RerankRead {
                    $readStarted = hrtime(true);
                    $outerTimeout = $this->timeout($connection, $this->settings->timeoutMilliseconds, $nested);
                    [$outcome, $ranked, $candidates] = (new RerankedSearch)->candidates($connection, $shape, $scope, $fusion, $keyword, $vector, $query, $queryVector);

                    return new RerankRead($outcome, $ranked, $candidates, $outerTimeout, hrtime(true) - $readStarted);
                };

                if ($nested) {
                    // The caller's transaction stays open around the reranker; the package cannot end it.
                    return $this->underSavepoint($connection, function () use ($read, $write, $query, $limit, $reranker, $rerankBudget): SearchResult {
                        $done = $read();
                        [$hits, $rerankerName] = $this->rerank($done, $query, $limit, $reranker, $rerankBudget);

                        return $write($done->outcome, $rerankerName, $done->spentNanoseconds, $done->outerTimeout, ...$hits);
                    });
                }

                // The reranker runs between two transactions, so no transaction is open while it waits.
                $done = $this->inTransaction($connection, $read);
                [$hits, $rerankerName] = $this->rerank($done, $query, $limit, $reranker, $rerankBudget);

                return $this->inTransaction($connection, static fn (): SearchResult => $write($done->outcome, $rerankerName, $done->spentNanoseconds, null, ...$hits));
            }

            $work = function () use ($connection, $nested, $shape, $scope, $limit, $query, $keyword, $vector, $fusion, $queryVector, $write): SearchResult {
                $budgetStarted = hrtime(true);
                $outerTimeout = $this->timeout($connection, $this->settings->timeoutMilliseconds, $nested);
                [$hits, $outcome] = match (true) {
                    $fusion !== null && $keyword !== null && $vector !== null && $queryVector !== null => (new FusedSearch)->run($connection, $shape, $scope, $fusion, $keyword, $vector, $query, $queryVector, $limit),
                    $vector !== null && $queryVector !== null => (new VectorSearch)->run($connection, $shape, $scope, $vector, $queryVector, $limit),
                    $keyword !== null => (new KeywordSearch)->run($connection, $shape, $scope, $keyword, $query, $limit),
                    default => throw new UnexpectedValueException('A search resolved no ranking version.'),
                };

                return $write($outcome, null, hrtime(true) - $budgetStarted, $outerTimeout, ...$hits);
            };

            return $nested ? $this->underSavepoint($connection, $work) : $this->inTransaction($connection, $work);
        } catch (QueryException|PDOException $e) {
            // Only the code leaves this block: the driver's message and trace can hold the bound words.
            $sqlState = $e->getCode();
            unset($e);
        }

        throw new SearchFailed($sqlState);
    }

    /**
     * The reranked hits of what the read found; a search with no budget left for its record fails
     * before the reranker is called.
     *
     * @return array{list<Hit>, string|null} the hits and the reranker's name when it ran
     */
    private function rerank(RerankRead $read, #[\SensitiveParameter] string $query, int $limit, Reranker $reranker, int $budget): array
    {
        if ($read->candidates !== []) {
            $this->remaining($read->spentNanoseconds);
        }

        return (new RerankedSearch)->rank($query, $read->ranked, $read->candidates, $limit, $reranker, $budget);
    }

    // What the statements left of the budget, in milliseconds; none left fails the search.
    private function remaining(int $spentNanoseconds): int
    {
        $remaining = $this->settings->timeoutMilliseconds - intdiv($spentNanoseconds, 1_000_000);
        if ($remaining < 1) {
            throw new SearchFailed(SearchFailed::TIMED_OUT);
        }

        return $remaining;
    }

    /**
     * Inside a caller's transaction: a savepoint of the package's own, gone again on every path,
     * and the framework's transaction level left as it was.
     *
     * @param  Closure(): SearchResult  $work
     */
    private function underSavepoint(ConnectionInterface $connection, #[\SensitiveParameter] Closure $work): SearchResult
    {
        // Random, so it can never be a savepoint of the caller or of the framework.
        $savepoint = 'retrieval_'.bin2hex(random_bytes(8));
        $connection->statement("SAVEPOINT {$savepoint}");

        try {
            $result = $work();
            $connection->statement("RELEASE SAVEPOINT {$savepoint}");

            return $result;
        } catch (Throwable $e) {
            try {
                $connection->statement("ROLLBACK TO SAVEPOINT {$savepoint}");
                $connection->statement("RELEASE SAVEPOINT {$savepoint}");
            } catch (QueryException|PDOException) {
                // The first failure is the one to report; the caller's rollback clears the rest.
            }

            throw $e;
        }
    }

    /**
     * Outside a caller's transaction: one transaction, and no open one left behind whatever is
     * thrown, also by a host's listener on the begin or the commit.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    private function inTransaction(ConnectionInterface $connection, #[\SensitiveParameter] Closure $work): mixed
    {
        $committed = false;
        try {
            $connection->beginTransaction();
            $result = $work();
            $connection->commit();
            $committed = true;

            return $result;
        } finally {
            if (! $committed) {
                $this->abandon($connection);
            }
        }
    }

    // Only reached on the path where no transaction was open at entry, so all it undoes is this
    // call's own; a listener that throws here must not hide the failure that brought us here.
    private function abandon(ConnectionInterface $connection): void
    {
        try {
            if ($connection->transactionLevel() > 0) {
                $connection->rollBack();
            }
        } catch (Throwable) {
            // Checked again below through the driver.
        }

        if ($connection instanceof Connection) {
            try {
                $pdo = $connection->getPdo();
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
            } catch (Throwable) {
                // Nothing more can be done on a connection that refuses its own rollback.
            }
        }
    }

    /**
     * Sets the local statement timeout. Every statement of a search goes to the write connection,
     * where its transaction and its time limit are; a read connection would see neither.
     *
     * @return string|null the timeout that was in force, when asked for it
     */
    private function timeout(ConnectionInterface $connection, int $milliseconds, bool $returnPrevious): ?string
    {
        $previous = null;
        if ($returnPrevious) {
            // A single value, read the same way under any fetch mode; no guess stands in for it.
            $previous = $connection->scalar("SELECT current_setting('statement_timeout')", [], false);
            if (! is_string($previous) || $previous === '') {
                throw new SearchFailed(null);
            }
        }
        $connection->select("SELECT set_config('statement_timeout', CAST(? AS text), true)", [$milliseconds.'ms'], false);

        return $previous;
    }

    /**
     * The version name the record keeps, and the versions the mode runs with.
     *
     * @return array{string, ?RankingVersion, ?VectorRankingVersion, ?FusionVersion}
     */
    private function versions(SearchRequest $request): array
    {
        if ($request->mode === Mode::Keyword) {
            $keyword = $this->rankings->get($request->ranking ?? $this->settings->ranking);

            return [$keyword->name, $keyword, null, null];
        }
        if ($request->ranking === null) {
            throw new UnknownRanking("A search in the {$request->mode->value} mode names its version.");
        }
        if ($request->mode === Mode::Vector) {
            $vector = $this->rankings->vector($request->ranking);

            return [$vector->name, null, $vector, null];
        }
        $fusion = $this->rankings->fusion($request->ranking);

        return [$fusion->name, $this->rankings->get($fusion->keywordVersion), $this->rankings->vector($fusion->vectorVersion), $fusion];
    }

    /**
     * The reranker and its budget for the fused mode with rerank, refused before any query when
     * either is missing or the query has no words to rerank by; nothing for the other modes.
     *
     * @return array{?Reranker, int}
     */
    private function rerankStep(SearchRequest $request, #[\SensitiveParameter] string $query): array
    {
        if ($request->mode !== Mode::FusedRerank) {
            if ($request->rerankBudgetMilliseconds !== null) {
                throw new InvalidBudget('Only a search in the fused mode with rerank takes a rerank budget.');
            }

            return [null, 0];
        }
        $reranker = $this->reranker ?? throw new InvalidConfiguration('The fused mode with rerank needs a reranker bound as '.Reranker::class.'.');
        $budget = $request->rerankBudgetMilliseconds ?? $this->settings->rerankTimeoutMilliseconds;
        if ($budget < 1 || $budget > Settings::MAX_RERANK_TIMEOUT_MILLISECONDS) {
            throw new InvalidBudget('A rerank budget is between 1 and '.Settings::MAX_RERANK_TIMEOUT_MILLISECONDS.' milliseconds.');
        }
        if (preg_match('/\A[\s\p{Z}\p{Cc}]*\z/u', $query) === 1) {
            throw new InvalidQuery('A search in the fused mode with rerank needs words to rerank by.');
        }

        return [$reranker, $budget];
    }

    private function limit(?int $limit): int
    {
        $limit ??= $this->settings->defaultLimit;
        if ($limit < 1 || $limit > self::MAX_LIMIT) {
            throw new LimitOutOfBounds('A search returns between 1 and '.self::MAX_LIMIT.' rows.');
        }

        return $limit;
    }

    private function query(string $query): string
    {
        if (! Text::storable($query)) {
            throw new InvalidQuery('A query is UTF-8 text without NUL characters.');
        }
        if (mb_strlen($query, 'UTF-8') > $this->settings->maxQueryLength) {
            throw new InvalidQuery("A query has at most {$this->settings->maxQueryLength} characters.");
        }

        return $query;
    }

    // Random, version 4: an id tells a caller nothing about searches in other scopes.
    private static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}

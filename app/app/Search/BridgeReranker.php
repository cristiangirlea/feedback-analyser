<?php

namespace App\Search;

use App\Bridge\BridgeCalls;
use App\Masking\MaskingClock;
use Citable\Retrieval\Exceptions\RerankFailed;
use Citable\Retrieval\Rerank\Candidate;
use Citable\Retrieval\Rerank\RerankAnswer;
use Citable\Retrieval\Rerank\Reranker;
use Citable\Retrieval\Rerank\RerankScore;
use InvalidArgumentException;
use JsonException;
use PhpAiBridge\BridgeException;
use PhpAiBridge\Client;
use PhpAiBridge\Job;
use PhpAiBridge\RerankResult;
use Throwable;

/**
 * The retrieval package's reranker, through the bridge's `rerank` task. It sends the question as
 * the caller gave it (masked before it reaches the package) and the candidates' text as the corpus
 * holds it (masked), nothing else. One job, no retries: a busy, unreachable, slow or failing bridge
 * is the package's typed failure, and the caller decides what follows. Nothing of the texts reaches
 * a log, an exception or the record; the record names the model the bridge reported.
 */
final readonly class BridgeReranker implements Reranker
{
    // The shortest task deadline the bridge takes; the package's budget still decides lateness.
    public const int MIN_TASK_TIMEOUT_MS = 100;

    public function __construct(private BridgeCalls $calls, private MaskingClock $clock) {}

    public function rerank(#[\SensitiveParameter] string $query, #[\SensitiveParameter] array $candidates, int $budgetMilliseconds): RerankAnswer
    {
        $deadline = $this->clock->now() + $budgetMilliseconds / 1000;
        $client = $this->calls->client() ?? throw new RerankFailed(RerankFailed::UNREACHABLE);
        $documents = array_map(fn (Candidate $candidate): string => $candidate->text, $candidates);

        if ($documents === [] || count($documents) > Client::MAX_DOCUMENTS) {
            throw new RerankFailed(RerankFailed::FAILED);
        }

        $job = null;

        try {
            $job = $client->submitRerank($query, $documents, max(self::MIN_TASK_TIMEOUT_MS, $budgetMilliseconds));
            $remaining = (int) floor(($deadline - $this->clock->now()) * 1000);

            if ($remaining < 1) {
                $this->cancel($client, $job);

                throw new RerankFailed(RerankFailed::TIMED_OUT);
            }

            $job = $client->wait($job->id, $remaining);
        } catch (BridgeException $e) {
            $kind = BridgeCalls::kindOf($e, submitting: $job === null);

            if ($kind === 'slow' && $job !== null) {
                $this->cancel($client, $job);
            }

            throw new RerankFailed(match ($kind) {
                'busy' => RerankFailed::BUSY,
                'transient' => RerankFailed::UNREACHABLE,
                'slow' => RerankFailed::TIMED_OUT,
                default => RerankFailed::FAILED,
            });
        } catch (InvalidArgumentException|JsonException) {
            // The client refused the request itself, as for a blank text; its message is not kept.
            throw new RerankFailed(RerankFailed::FAILED);
        }

        if ($job->status !== 'succeeded') {
            throw new RerankFailed($job->status === 'timed_out' ? RerankFailed::TIMED_OUT : RerankFailed::FAILED);
        }

        return self::answer($job, $candidates);
    }

    /**
     * The bridge's ranking as the package's answer: each index back to its candidate's key.
     *
     * @param  list<Candidate>  $candidates
     */
    private static function answer(#[\SensitiveParameter] Job $job, #[\SensitiveParameter] array $candidates): RerankAnswer
    {
        try {
            $result = RerankResult::fromJob($job, count($candidates));
        } catch (BridgeException) {
            throw new RerankFailed(RerankFailed::MALFORMED);
        }

        // As the embedding stage reads a model's name: no line break, no address.
        if (preg_match('/\A[A-Za-z0-9._:\/+-]{1,255}\z/', $result->model) !== 1) {
            throw new RerankFailed(RerankFailed::INVALID_NAME);
        }

        $scores = array_map(
            fn (array $ranking): RerankScore => new RerankScore($candidates[$ranking['index']]->key, (float) $ranking['score']),
            $result->rankings,
        );

        return new RerankAnswer($result->model, $scores);
    }

    // A job nobody waits for any more only takes the bridge's time; a failed cancel changes nothing here.
    private function cancel(Client $client, Job $job): void
    {
        try {
            $client->cancel($job->id);
        } catch (Throwable) {
        }
    }
}

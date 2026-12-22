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
 * holds it (masked), each cut to fit the bridge's limits, nothing else. One job, no retries: a busy,
 * unreachable, slow or failing bridge is the package's typed failure, and the caller decides what
 * follows. Every request ends inside the budget, and a job that is no longer waited for is
 * cancelled while time is left. Nothing of the texts reaches a log, an exception or the record;
 * the record names the model the bridge reported.
 */
final readonly class BridgeReranker implements Reranker
{
    // The shortest task deadline the bridge takes; the package's budget still decides lateness.
    public const int MIN_TASK_TIMEOUT_MS = 100;

    // The longest task deadline the bridge takes.
    public const int MAX_TASK_TIMEOUT_MS = 300_000;

    // The wait leaves a tenth of the budget, at most this much, for the cancel request.
    public const int MAX_CANCEL_RESERVE_MS = 250;

    // A submission needs at least the shortest task deadline plus this much of the budget.
    public const int SUBMIT_MARGIN_MS = 50;

    // What a candidate with no text but white space is sent as, since the bridge refuses a blank document.
    public const string NEUTRAL = '.';

    // Encoded as the client encodes a request body, so a text's size is what it adds to the request.
    private const int JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    public function __construct(private BridgeCalls $calls, private MaskingClock $clock) {}

    public function rerank(#[\SensitiveParameter] string $query, #[\SensitiveParameter] array $candidates, int $budgetMilliseconds): RerankAnswer
    {
        $deadline = $this->clock->now() + $budgetMilliseconds / 1000;
        $reserve = min(self::MAX_CANCEL_RESERVE_MS, intdiv($budgetMilliseconds, 10));

        if ($this->calls->client() === null) {
            throw new RerankFailed(RerankFailed::UNREACHABLE);
        }

        if ($candidates === [] || count($candidates) > Client::MAX_DOCUMENTS) {
            throw new RerankFailed(RerankFailed::FAILED);
        }

        try {
            $documents = self::documents($query, $candidates);
        } catch (JsonException) {
            throw new RerankFailed(RerankFailed::FAILED);
        }

        try {
            [$client, $left, $submitTimeout] = $this->calls->clientWithin(fn (): int => $this->remaining($deadline)) ?? throw $this->noClient($deadline);

            if ($left < self::MIN_TASK_TIMEOUT_MS + self::SUBMIT_MARGIN_MS) {
                throw new RerankFailed(RerankFailed::TIMED_OUT);
            }

            // When the bridge accepts the job is unknown, so the submit's own timeout comes off the job's deadline.
            $job = $client->submitRerank($query, $documents, max(self::MIN_TASK_TIMEOUT_MS, min(self::MAX_TASK_TIMEOUT_MS, $left - $submitTimeout)));
        } catch (BridgeException $e) {
            // No job id, so nothing to cancel.
            throw new RerankFailed(match (BridgeCalls::kindOf($e, submitting: true)) {
                'busy' => RerankFailed::BUSY,
                'transient' => RerankFailed::UNREACHABLE,
                default => RerankFailed::FAILED,
            });
        } catch (InvalidArgumentException|JsonException) {
            // The client refused the request itself, as for a blank text; its message is not kept.
            throw new RerankFailed(RerankFailed::FAILED);
        }

        $id = $job->id;

        try {
            [$client, $wait] = $this->calls->clientWithin(fn (): int => $this->remaining($deadline) - $reserve) ?? throw $this->noClient($deadline, $reserve);
            $job = $client->wait($id, $wait);
        } catch (Throwable $e) {
            $this->cancel($id, $deadline);

            // The job exists, so a busy answer on a poll says nothing about capacity.
            throw new RerankFailed(match (true) {
                $this->remaining($deadline) <= $reserve => RerankFailed::TIMED_OUT,
                $e instanceof RerankFailed => $e->reason,
                $e instanceof BridgeException && $e->errorCode === 'wait_timeout' => RerankFailed::TIMED_OUT,
                $e instanceof BridgeException && $e->errorCode === 'transport_error' => RerankFailed::UNREACHABLE,
                default => RerankFailed::FAILED,
            });
        }

        // From here the job is finished, failed or not, so there is nothing to cancel.
        if ($job->status !== 'succeeded') {
            throw new RerankFailed($job->status === 'timed_out' ? RerankFailed::TIMED_OUT : RerankFailed::FAILED);
        }

        return self::answer($job, $candidates);
    }

    /**
     * Each candidate's text cut to the bridge's limits: at most its characters per document, and
     * the request's bytes shared among the candidates, the shortest first, so the whole request
     * fits. White space at either end carries nothing for scoring, so it goes before the texts are
     * sized, and again after a cut. A cut keeps the start of the text up to a character boundary,
     * and a text left blank is sent as one neutral character.
     *
     * @param  list<Candidate>  $candidates
     * @return list<string>
     *
     * @throws JsonException
     */
    public static function documents(#[\SensitiveParameter] string $query, #[\SensitiveParameter] array $candidates): array
    {
        $texts = array_map(fn (Candidate $candidate): string => BridgeCalls::trimEnd(mb_substr(BridgeCalls::trimStart($candidate->text), 0, Client::MAX_TEXT_CHARACTERS, 'UTF-8')), $candidates);
        $sizes = array_map(self::size(...), $texts);
        $left = Client::MAX_TOTAL_BYTES - self::size($query);
        $order = array_keys($sizes);
        usort($order, fn (int $a, int $b): int => [$sizes[$a], $a] <=> [$sizes[$b], $b]);
        $count = count($order);

        foreach ($order as $position => $index) {
            $share = intdiv(max(0, $left), $count - $position);

            $text = $sizes[$index] > $share ? self::fit($texts[$index], $share) : $texts[$index];
            $text = BridgeCalls::trimEnd($text);
            $texts[$index] = $text === '' ? self::NEUTRAL : $text;
            $sizes[$index] = self::size($texts[$index]);

            $left -= $sizes[$index];
        }

        return $texts;
    }

    // The bytes a text adds to the request: encoded, without its quotes.
    private static function size(string $text): int
    {
        return strlen(json_encode($text, self::JSON_FLAGS)) - 2;
    }

    // The longest start of the text, in whole characters, whose size is within the bytes.
    private static function fit(string $text, int $bytes): string
    {
        $low = 0;
        $high = mb_strlen($text, 'UTF-8');

        while ($low < $high) {
            $middle = intdiv($low + $high + 1, 2);

            if (self::size(mb_substr($text, 0, $middle, 'UTF-8')) <= $bytes) {
                $low = $middle;
            } else {
                $high = $middle - 1;
            }
        }

        return mb_substr($text, 0, $low, 'UTF-8');
    }

    // Whole milliseconds left before the deadline.
    private function remaining(float $deadline): int
    {
        return (int) floor(($deadline - $this->clock->now()) * 1000);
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

    // Best effort, within what is left of the budget, and skipped when nothing is: the job's own deadline ends it then.
    private function cancel(string $id, float $deadline): void
    {
        try {
            $built = $this->calls->clientWithin(fn (): int => $this->remaining($deadline));
            if ($built !== null) {
                $built[0]->cancel($id);
            }
        } catch (Throwable) {
        }
    }

    // No client for the step: the budget is spent, or the bridge's settings are missing.
    private function noClient(float $deadline, int $reserve = 0): RerankFailed
    {
        return new RerankFailed($this->remaining($deadline) - $reserve < 1 ? RerankFailed::TIMED_OUT : RerankFailed::UNREACHABLE);
    }
}

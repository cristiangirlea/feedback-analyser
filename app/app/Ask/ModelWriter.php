<?php

namespace App\Ask;

use Citable\Retrieval\Answer\Citation;
use Citable\Retrieval\Answer\Claim;
use Citable\Retrieval\Answer\Passage;
use Citable\Retrieval\Answer\Writer;
use Citable\Retrieval\Answer\WrittenAnswer;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Config;
use JsonException;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Laravel\Ai\Prompts\AgentPrompt;
use Laravel\Ai\Providers\OpenAiCompatibleProvider;
use Laravel\Ai\Responses\StructuredAgentResponse;
use Throwable;

final class ModelWriter implements Writer
{
    // The package replaces exceptions and drops claims before the recorder sees them.
    public private(set) ?string $failure = null;

    public private(set) ?WrittenAnswer $written = null;

    /** @var list<int> */
    public private(set) array $readIds = [];

    public function __construct(private readonly Dispatcher $events) {}

    public function write(#[\SensitiveParameter] string $question, #[\SensitiveParameter] array $passages, int $budgetMilliseconds): WrittenAnswer
    {
        $this->failure = null;
        $this->written = null;
        $this->readIds = [];
        $deadline = hrtime(true) + $budgetMilliseconds * 1_000_000;
        try {
            $answer = $this->request($question, $passages, $deadline);
            if (hrtime(true) <= $deadline) {
                return $this->written = $answer;
            }
            $reason = ModelFailure::SLOW;
        } catch (ModelFailure $failure) {
            $reason = $failure->reason;
        } catch (JsonException) {
            $reason = ModelFailure::INVALID;
        } catch (ProviderConnectionException $failure) {
            $reason = str_contains((string) $failure->getPrevious()?->getMessage(), 'cURL error 28:')
                ? ModelFailure::SLOW : ModelFailure::UNREACHABLE;
        } catch (Throwable $failure) {
            $reason = match ($failure->getCode()) {
                429, 503 => ModelFailure::BUSY,
                408 => ModelFailure::SLOW,
                400, 401, 403, 404, 413, 422 => ModelFailure::REFUSED,
                0 => ModelFailure::INVALID,
                default => ModelFailure::UNREACHABLE,
            };
        }

        $this->failure = hrtime(true) > $deadline ? ModelFailure::SLOW : $reason;
        throw new ModelFailure($this->failure);
    }

    /** @param list<Passage> $passages */
    private function request(#[\SensitiveParameter] string $question, #[\SensitiveParameter] array $passages, int $deadline): WrittenAnswer
    {
        $config = Config::array('ai.providers.openai-compatible');
        if (blank($config['url'] ?? null)) {
            throw new ModelFailure(ModelFailure::NOT_CONFIGURED);
        }

        $provider = new OpenAiCompatibleProvider(['name' => 'openai-compatible'] + $config, $this->events);
        $provider->useTextGateway(new ModelGateway($this->events, $deadline));
        foreach ([CommentMessage::BYTES, CommentMessage::RETRY_BYTES] as $budget) {
            $message = CommentMessage::make($question, $passages, $budget);
            $agent = new AnswerAgent($message->ids);
            $timeout = (int) ceil(($deadline - hrtime(true)) / 1_000_000_000);
            if ($timeout < 1) {
                throw new ModelFailure(ModelFailure::SLOW);
            }
            try {
                $response = $provider->prompt(new AgentPrompt($agent, $message->text, [], $provider, $provider->defaultTextModel(), $timeout));
                $this->readIds = array_map(intval(...), $message->ids);
                break;
            } catch (RequestException $error) {
                if ($budget !== CommentMessage::BYTES || ! in_array($error->getCode(), [400, 413], true)) {
                    throw $error;
                }
            }
        }

        if (! $response instanceof StructuredAgentResponse || $response->raw?->status() !== 200) {
            throw new ModelFailure(ModelFailure::INVALID);
        }
        $choice = $response->raw->json('choices.0');
        if (! empty($choice['message']['refusal'])) {
            throw new ModelFailure(ModelFailure::REFUSED);
        }
        if (($choice['finish_reason'] ?? null) !== 'stop' || $response->structured === []) {
            throw new ModelFailure(ModelFailure::INVALID);
        }

        $name = ($response->meta->model ?: $provider->defaultTextModel()).' / '.AnswerAgent::VERSION;
        if (mb_strlen($name) > 255 || preg_match('/\p{Cc}/u', $name)) {
            throw new ModelFailure(ModelFailure::INVALID);
        }

        // Decode objects distinctly from lists, which the SDK's associative arrays cannot do.
        $data = json_decode($response->text, false, 16, JSON_THROW_ON_ERROR);
        if (! is_bool($data->answered ?? null)) {
            throw new ModelFailure(ModelFailure::INVALID);
        }

        return new WrittenAnswer($name, $data->answered ? self::claims($data, $message->ids) : []);
    }

    /**
     * @param  list<string>  $ids
     * @return list<Claim>
     */
    private static function claims(#[\SensitiveParameter] object $data, array $ids): array
    {
        if (count((array) $data) !== 2 || ! is_array($data->claims ?? null) || $data->claims === [] || count($data->claims) > AnswerAgent::CLAIMS) {
            throw new ModelFailure(ModelFailure::INVALID);
        }

        $claims = [];
        foreach ($data->claims as $claim) {
            if (count((array) $claim) !== 2 || ! self::valid($claim->text ?? null, AnswerAgent::TEXT_LENGTH)
                || ! is_array($claim->citations ?? null) || $claim->citations === [] || count($claim->citations) > AnswerAgent::CITATIONS) {
                throw new ModelFailure(ModelFailure::INVALID);
            }
            $citations = [];
            foreach ($claim->citations as $citation) {
                if (count((array) $citation) !== 2 || ! in_array($citation->id ?? null, $ids, true)
                    || ! self::valid($citation->quote ?? null, AnswerAgent::QUOTE_LENGTH) || str_contains($citation->quote, "\0")) {
                    throw new ModelFailure(ModelFailure::INVALID);
                }
                $citations[] = new Citation((int) $citation->id, $citation->quote);
            }
            $text = preg_replace('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]+/u', ' ', $claim->text);
            $claims[] = new Claim(trim((string) $text), $citations);
        }

        return $claims;
    }

    private static function valid(#[\SensitiveParameter] mixed $value, int $limit): bool
    {
        return is_string($value) && $value !== '' && mb_strlen($value) <= $limit;
    }
}

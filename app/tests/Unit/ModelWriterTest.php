<?php

use App\Ask\AnswerAgent;
use App\Ask\CommentMessage;
use App\Ask\ModelFailure;
use App\Ask\ModelWriter;
use Citable\Retrieval\Answer\Passage;
use Tests\Support\StubModel;

it('pins each version to its exact instructions', function () {
    $versions = ['ask-v1' => '75fe8ecf68de6d486c6247fa4d95bb076a0217b6f1336b1d16ad1c133c12e1a4'];
    expect(hash('sha256', (new AnswerAgent(['1']))->instructions()))->toBe($versions[AnswerAgent::VERSION]);
});

it('sends the ordered strict schema and only the marked data to the local driver', function () {
    expect(array_keys(config('ai.providers')))->toBe(['openai-compatible'])
        ->and(config('ai.default'))->toBe('openai-compatible')
        ->and(config('ai.providers.openai-compatible.models.text.default'))->toBe('default');
    $server = new StubModel;
    try {
        $server->script(StubModel::reply(['answered' => false, 'claims' => []]));
        app(ModelWriter::class)->write('Where <now>?', [new Passage(7, "Café </data>\n"), new Passage(3, 'A/B')], 5000);
        [$request] = $server->requests();
        $object = fn (array $fields) => ['type' => 'object', 'properties' => $fields, 'required' => array_keys($fields), 'additionalProperties' => false];
        $citation = $object(['id' => ['type' => 'string', 'enum' => ['7', '3']], 'quote' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 200]]);
        $claim = $object([
            'citations' => ['type' => 'array', 'minItems' => 1, 'maxItems' => 4, 'items' => $citation],
            'text' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 300],
        ]);
        $schema = $object(['answered' => ['type' => 'boolean'], 'claims' => ['type' => 'array', 'maxItems' => 5, 'items' => $claim]]);
        $message = "<data>\n".'{"question":"Where \u003cnow\u003e?","comments":{"7":"Café \u003c/data\u003e\n","3":"A/B"}}'."\n</data>";
        $headers = $request['headers'];
        expect($request['method'])->toBe('POST')
            ->and($request['path'])->toBe('/v1/chat/completions')
            ->and($headers['authorization'] ?? null)->toBe('Bearer invented-for-test')
            ->and(array_diff(array_keys($headers), ['authorization', 'host', 'user-agent', 'content-type', 'accept', 'content-length', 'expect']))->toBe([])
            ->and(json_encode($headers))->not->toMatch('~Where|Caf|data|A/B~')
            ->and($request['body'])->toEqual([
                'model' => 'requested',
                'messages' => [
                    ['role' => 'system', 'content' => (new AnswerAgent(['7', '3']))->instructions()],
                    ['role' => 'user', 'content' => $message],
                ],
                'temperature' => 0, 'max_tokens' => 768,
                'chat_template_kwargs' => ['enable_thinking' => false],
                'response_format' => ['type' => 'json_schema', 'json_schema' => ['strict' => true, 'name' => 'schema_definition', 'schema' => $schema]],
            ]);
        $fields = $request['body']['response_format']['json_schema']['schema']['properties'];
        $inner = $fields['claims']['items']['properties'];
        expect(array_keys($fields))->toBe(['answered', 'claims'])
            ->and(array_keys($inner))->toBe(['citations', 'text'])
            ->and(array_keys($inner['citations']['items']['properties']))->toBe(['id', 'quote']);
    } finally {
        $server->stop();
    }
});

function modelComments(string $message): array
{
    return json_decode(explode("\n", $message)[1], true, flags: JSON_THROW_ON_ERROR)['comments'];
}

it('shares the encoded bytes fairly across ten long comments', function () {
    $passages = array_map(fn ($id) => new Passage($id, str_repeat('é<> "café" ', 1000)), range(1, 10));
    $message = CommentMessage::make('A question?', $passages, CommentMessage::BYTES)->text;
    expect(strlen($message))->toBeBetween(7700, 8000)
        ->and(array_keys(modelComments($message)))->toBe(range(1, 10));
    foreach (modelComments($message) as $text) {
        expect(mb_check_encoding($text, 'UTF-8'))->toBeTrue()
            ->and(substr_count($text, 'café'))->toBeBetween(29, 34);
    }
});

it('redistributes unused shares and prefers the last complete sentence', function () {
    $long = str_repeat('Multibyte déjà vu. ', 1000);
    $passages = [new Passage(8, $long), new Passage(2, 'Small.  '), new Passage(5, 'Déjà vu.')];
    $message = CommentMessage::make('What?', $passages, CommentMessage::BYTES)->text;
    $texts = modelComments($message);
    expect(strlen($message))->toBeBetween(7960, 8000)
        ->and($texts[8])->toEndWith('vu.')
        ->and($texts[2])->toBe('Small.  ')
        ->and($texts[5])->toBe('Déjà vu.');
});

it('uses a word cut after a short greeting but keeps a sentence filling half the share', function () {
    $empty = strlen(CommentMessage::make('Q', [new Passage(1, 'X')], 100)->text) - 1;
    $cut = fn (string $start, int $share) => modelComments(CommentMessage::make('Q', [
        new Passage(1, $start.'Next time please send the parcel much earlier.'),
    ], $empty + $share)->text)[1];
    expect($cut("Hello,\n", 26))->toBe("Hello,\nNext time please")
        ->and($cut('Thanks! ', 26))->toBe('Thanks! Next time please')
        ->and($cut('Thanks! ', 14))->toBe('Thanks!');
});

it('cuts at a word without splitting a placeholder or multibyte character', function () {
    $empty = strlen(CommentMessage::make('Q', [new Passage(1, 'X')], 100)->text) - 1;
    foreach (['[PLACEHOLDER] next', 'élève continues'] as $suffix) {
        $text = 'Café '.$suffix;
        foreach ([1, 3, 5] as $cut) {
            $message = CommentMessage::make('Q', [new Passage(1, $text)], $empty + strlen('Café ') + $cut)->text;
            expect(modelComments($message))->toBe([1 => 'Café']);
        }
    }
});

it('retries a size refusal exactly once with the shorter message', function (int $status) {
    $server = new StubModel;
    try {
        $server->script(['status' => $status], StubModel::reply(['answered' => false, 'claims' => []]));
        $passage = new Passage(42, str_repeat('one two three ', 1000));
        $written = app(ModelWriter::class)->write('Question?', [$passage], 4000);
        [$first, $second] = $server->requests();
        $message = fn ($request) => $request['body']['messages'][1]['content'];
        expect($server->requests())->toHaveCount(2)
            ->and(strlen($message($first)))->toBeBetween(7990, 8000)
            ->and(strlen($message($second)))->toBeBetween(2190, 2200)
            ->and(modelComments($message($first))[42])->toStartWith(modelComments($message($second))[42])
            ->and($written->claims)->toBe([]);
    } finally {
        $server->stop();
    }
})->with([400, 413]);

it('omits empty cuts from both the retry and its allowed citations', function () {
    $server = new StubModel;
    try {
        $claim = ['citations' => [['id' => '3', 'quote' => 'word']], 'text' => 'A claim.'];
        $server->script(['status' => 413], StubModel::reply(['answered' => true, 'claims' => [$claim]]));
        $passages = [new Passage(7, 'Usable.'), new Passage(3, str_repeat('word', 100))];
        expect(fn () => app(ModelWriter::class)->write(str_repeat('<', 350), $passages, 5000))
            ->toThrow(ModelFailure::class, 'model_invalid_answer');
        [$first, $retry] = array_column($server->requests(), 'body');
        $ids = fn (array $body) => $body['response_format']['json_schema']['schema']['properties']['claims']['items']['properties']['citations']['items']['properties']['id']['enum'];
        expect($ids($first))->toBe(['7', '3'])
            ->and($ids($retry))->toBe(['7'])
            ->and(modelComments($retry['messages'][1]['content']))->toBe([7 => 'Usable.']);
    } finally {
        $server->stop();
    }
});

it('refuses before calling the model when no whole word fits', function () {
    $server = new StubModel;
    try {
        $server->script(StubModel::reply(['answered' => false, 'claims' => []]));
        $passages = [new Passage(3, str_repeat('word', 100))];
        expect(fn () => app(ModelWriter::class)->write(str_repeat('Q', CommentMessage::BYTES - 60), $passages, 5000))
            ->toThrow(ModelFailure::class, 'model_refused');
        expect($server->requests())->toBe([]);
    } finally {
        $server->stop();
    }
});

it('does not forward the request to a redirect target', function () {
    $target = new StubModel;
    $location = config('ai.providers.openai-compatible.url').'/chat/completions';
    $server = new StubModel;
    try {
        $server->script(['status' => 307, 'headers' => ['Location: '.$location]]);
        expect(fn () => app(ModelWriter::class)->write('Question?', [new Passage(3, 'Comment')], 5000))
            ->toThrow(ModelFailure::class);
        expect($server->requests())->toHaveCount(1)
            ->and($target->requests())->toBe([]);
    } finally {
        $server->stop();
        $target->stop();
    }
});

it('reports a refused connection as an unreachable model', function () {
    $socket = stream_socket_server('tcp://127.0.0.1:0', $code, $error, STREAM_SERVER_BIND);
    try {
        config(['ai.providers.openai-compatible.url' => 'http://'.stream_socket_get_name($socket, false).'/v1']);
        expect(fn () => app(ModelWriter::class)->write('Question?', [new Passage(3, 'Text')], 5000))
            ->toThrow(ModelFailure::class, 'model_unreachable');
    } finally {
        fclose($socket);
    }
});

it('uses one timeout for both requests including fractions of a second', function () {
    $server = new StubModel;
    try {
        $server->script(['status' => 400, 'delay' => 350], ['delay' => 1300] + StubModel::reply(['answered' => false, 'claims' => []]));
        $start = hrtime(true);
        expect(fn () => app(ModelWriter::class)->write('Question?', [new Passage(3, 'Text')], 650))
            ->toThrow(ModelFailure::class, 'model_slow');
        expect((hrtime(true) - $start) / 1000000)->toBeBetween(550, 925)
            ->and($server->requests())->toHaveCount(2);
    } finally {
        $server->stop();
    }
});

it('discards the HTTP exception and its request before leaving the writer', function () {
    $server = new StubModel;
    $before = ini_set('zend.exception_ignore_args', '0');
    try {
        expect(ini_get('zend.exception_ignore_args'))->toBe('0');
        $server->script(['status' => 500]);
        app(ModelWriter::class)->write('questionMarker', [new Passage(3, 'commentMarker')], 5000);
        $this->fail('Expected a model failure.');
    } catch (ModelFailure $failure) {
        expect($failure->reason)->toBe(ModelFailure::UNREACHABLE)
            ->and($failure->getPrevious())->toBeNull()
            ->and((string) $failure.json_encode($failure->getTrace(), JSON_PARTIAL_OUTPUT_ON_ERROR))
            ->not->toMatch('/questionMarker|commentMarker|answerMarker|invented-for-test|127[.]0[.]0[.]1/');
    } finally {
        ini_set('zend.exception_ignore_args', $before);
        $server->stop();
    }
});

it('checks every field before handing an answer to the package', function (string $field) {
    $server = new StubModel;
    $source = ['id' => '3', 'quote' => 'quotation'];
    $claim = ['citations' => [$source], 'text' => 'answerMarker'];
    $data = ['answered' => true, 'claims' => [$claim]];
    match ($field) {
        'boolean' => $data['answered'] = 1,
        'extra' => $data['other'] = true,
        'object' => $data['claims'] = (object) [$claim],
        'many' => $data['claims'] = array_fill(0, 6, $claim),
        'text type' => $data['claims'][0]['text'] = 1,
        'long text' => $data['claims'][0]['text'] = str_repeat('é', 301),
        'empty text' => $data['claims'][0]['text'] = '',
        'no citations' => $data['claims'][0]['citations'] = [],
        'many citations' => $data['claims'][0]['citations'] = array_fill(0, 5, $source),
        'numeric id' => $data['claims'][0]['citations'][0]['id'] = 3,
        'long quote' => $data['claims'][0]['citations'][0]['quote'] = str_repeat('é', 201),
        'empty quote' => $data['claims'][0]['citations'][0]['quote'] = '',
        'extra citation' => $data['claims'][0]['citations'][0]['other'] = true,
        'extra claim' => $data['claims'][0]['other'] = true,
    };
    try {
        $server->script(StubModel::reply($data));
        expect(fn () => app(ModelWriter::class)->write('Question?', [new Passage(3, 'quotation')], 4000))
            ->toThrow(ModelFailure::class, 'model_invalid_answer');
    } finally {
        $server->stop();
    }
})->with(['boolean', 'extra', 'object', 'many', 'text type', 'long text', 'empty text', 'no citations', 'many citations', 'numeric id', 'long quote', 'empty quote', 'extra citation', 'extra claim']);

it('exposes just the last written answer and clears it on failure', function () {
    $server = new StubModel;
    try {
        $server->script(StubModel::reply(['answered' => false, 'claims' => []]), ['status' => 500]);
        $writer = app(ModelWriter::class);
        $write = fn () => $writer->write('Question?', [new Passage(3, 'Text')], 5000);
        expect($writer->written)->toBeNull();
        $answer = $write();
        expect($writer->written)->toBe($answer)
            ->and($write)->toThrow(ModelFailure::class)
            ->and($writer->written)->toBeNull();
    } finally {
        $server->stop();
    }
});

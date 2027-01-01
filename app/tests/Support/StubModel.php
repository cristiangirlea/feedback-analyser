<?php

namespace Tests\Support;

use RuntimeException;

final class StubModel
{
    private string $state;

    private $server;

    public function __construct()
    {
        $this->state = tempnam(sys_get_temp_dir(), 'stub-model-');
        $this->script();
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        $this->server = proc_open([PHP_BINARY, '-S', $address, __DIR__.'/stub_model_server.php'], [
            1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w'],
        ], $pipes, base_path(), ['STUB_MODEL_STATE' => $this->state]);
        $until = microtime(true) + 10;
        while (! ($probe = @stream_socket_client('tcp://'.$address))) {
            if (microtime(true) > $until) {
                $this->stop();
                throw new RuntimeException('The model server did not start.');
            }
            usleep(10000);
        }
        fclose($probe);
        config(['ai.providers.openai-compatible' => [
            'url' => 'http://'.$address.'/v1', 'key' => 'invented-for-test', 'models' => ['text' => ['default' => 'requested']],
        ] + config('ai.providers.openai-compatible')]);
    }

    public function script(array ...$steps): void
    {
        file_put_contents($this->state, json_encode(['requests' => [], 'steps' => $steps], JSON_THROW_ON_ERROR));
    }

    public static function reply(mixed $data, string $finish = 'stop', ?string $model = 'reported'): array
    {
        return ['body' => ['model' => $model, 'choices' => [[
            'finish_reason' => $finish,
            'message' => ['role' => 'assistant', 'content' => is_string($data) ? $data : json_encode($data, JSON_THROW_ON_ERROR)],
        ]]]];
    }

    public function requests(): array
    {
        return json_decode(file_get_contents($this->state), true, flags: JSON_THROW_ON_ERROR)['requests'];
    }

    public function stop(): void
    {
        proc_terminate($this->server);
        proc_close($this->server);
        unlink($this->state);
    }
}

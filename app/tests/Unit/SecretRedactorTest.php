<?php

use App\Enums\Role;
use App\Logging\SecretRedactor;
use Monolog\Level;
use Monolog\LogRecord;

function redact(string $message, array $context = []): LogRecord
{
    return (new SecretRedactor)(new LogRecord(new DateTimeImmutable, 'test', Level::Info, $message, $context));
}

it('replaces values under sensitive keys at any depth', function () {
    $record = redact('sign-in failed', [
        'password' => 'hunter2-hunter2',
        'user_id' => 7,
        'request' => ['Authorization' => 'Bearer abc', 'api_key' => 'k', 'nested' => ['token_hash' => 'h', 'path' => '/api/v1/login']],
    ]);

    expect($record->context)->toBe([
        'password' => '[redacted]',
        'user_id' => 7,
        'request' => ['Authorization' => '[redacted]', 'api_key' => '[redacted]', 'nested' => ['token_hash' => '[redacted]', 'path' => '/api/v1/login']],
    ]);
});

it('removes the secret of a token found in text and keeps its visible prefix', function () {
    $token = 'fba_abcdefgh1234_'.str_repeat('Z', 48);

    $record = redact("refused {$token} twice", ['note' => "saw {$token}"]);

    expect($record->message)->toBe('refused fba_abcdefgh1234_[redacted] twice')
        ->and($record->context['note'])->toBe('saw fba_abcdefgh1234_[redacted]');
});

it('flattens an exception to where it happened, without argument values or its chain\'s secrets', function () {
    $token = 'fba_abcdefgh1234_'.str_repeat('Z', 48);
    $thrower = fn (string $password) => new RuntimeException("refused {$token}", 0, new LogicException('inner'));

    $flat = redact('failed', ['exception' => $thrower('hunter2-hunter2')])->context['exception'];

    expect($flat['class'])->toBe(RuntimeException::class)
        ->and($flat['message'])->toBe('refused fba_abcdefgh1234_[redacted]')
        ->and($flat['previous']['message'])->toBe('inner')
        ->and($flat['at'])->toContain('SecretRedactorTest.php')
        ->and(json_encode($flat))->not->toContain('hunter2');
});

it('leaves ordinary records alone', function () {
    $record = redact('workspace renamed', ['workspace_id' => 3, 'role' => Role::Owner->value]);

    expect($record->message)->toBe('workspace renamed')
        ->and($record->context)->toBe(['workspace_id' => 3, 'role' => 'owner']);
});

<?php

use App\Logging\RedactSecrets;
use App\Support\Secret;
use Database\Factories\UserFactory;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;

it('taps every channel that writes somewhere', function () {
    $channels = collect(config('logging.channels'));

    // The framework adds channels of its own to the ones this application configures.
    expect($channels->keys()->all())->toContain('stderr', 'single', 'daily', 'syslog');
    $channels->each(fn (array $channel) => expect($channel['tap'] ?? [])->toContain(RedactSecrets::class));
});

it('writes no password, token or sign-in body to a real log file, even when sign-in fails hard', function () {
    $path = storage_path('logs/test-'.bin2hex(random_bytes(6)).'.log');
    config(['logging.default' => 'single', 'logging.channels.single.path' => $path, 'logging.channels.single.level' => 'debug']);
    Log::forgetChannel('single');

    $actor = actor();
    $logged = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$logged) {
        $logged[] = $event->message;
    });

    // Sign-in breaks while it issues the token, with the password on the call stack.
    DB::listen(function (QueryExecuted $query): void {
        if (str_starts_with($query->sql, 'insert into "api_tokens"')) {
            throw new RuntimeException('token store is down');
        }
    });
    $credentials = ['email' => $actor->user->email, 'password' => UserFactory::PASSWORD];

    try {
        call(null, 'POST', 'api/v1/login', $credentials)->assertStatus(500)->assertExactJson(['message' => 'Server Error']);
        call(null, 'POST', 'api/v1/login', ['email' => $actor->user->email, 'password' => 'a-wrong-password-9'])->assertUnauthorized();
        $run = Secret::generate(Secret::RUN);
        Log::info('Run '.$run['plainText']);
        Log::info('A client sent '.$actor->token, ['password' => UserFactory::PASSWORD, 'request' => ['Authorization' => 'Bearer '.$actor->token]]);

        // A database error repeats the values it was given; the log keeps the statement only.
        try {
            DB::transaction(fn () => DB::table('users')->insert(['name' => 'Twin', 'email' => $actor->user->email, 'password' => 'twin-password-hash']));
        } catch (QueryException $e) {
            expect($e->getMessage())->toContain($actor->user->email);
            report($e);
        }

        $written = (string) file_get_contents($path);
    } finally {
        @unlink($path);
    }

    expect($written)->toContain('fbr_'.$run['prefix'].'_[redacted]')
        ->and(str_contains($written, substr($run['plainText'], 17)))->toBeFalse();

    expect($written)->toContain('insert into \"users\"')
        ->and($written)->not->toContain('twin-password-hash');

    expect($logged)->toContain('token store is down')
        ->and($written)->toContain('token store is down')
        ->and($written)->toContain('fba_'.$actor->prefix.'_[redacted]')
        ->and($written)->not->toContain(UserFactory::PASSWORD)
        ->and($written)->not->toContain('a-wrong-password-9')
        ->and($written)->not->toContain(substr($actor->token, 17))
        ->and($written)->not->toContain($actor->user->email);
});

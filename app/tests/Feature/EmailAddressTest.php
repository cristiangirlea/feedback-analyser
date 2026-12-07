<?php

use App\Support\EmailAddress;
use Database\Factories\UserFactory;
use Illuminate\Support\Facades\DB;
use Tests\HashSpy;

/**
 * Addresses two layers could read differently: the database driver cuts a text value at a NUL
 * byte, so "ada@example.test\0x" would be counted as one account and looked up as another.
 */
function unusableAddresses(): array
{
    return [
        'a NUL byte and more text after the address' => ['ada@example.test'.chr(0).'x'],
        'a NUL byte at the end' => ['ada@example.test'.chr(0)],
        'a NUL byte at the start' => [chr(0).'ada@example.test'],
        'a line break' => ["ada@example.test\nx"],
        'a tab inside' => ["ada\t@example.test"],
        'a delete character' => ['ada@example.test'.chr(127)],
        'a C1 control character' => ["ada@example.test\u{0085}"],
    ];
}

it('makes one value of an address, or none at all', function () {
    expect(EmailAddress::normalise('  Ada@Example.TEST '))->toBe('ada@example.test')
        ->and(EmailAddress::normalise('ÉMILE@example.test'))->toBe('émile@example.test')
        ->and(EmailAddress::normalise("ada@example.test\xFF"))->toBeNull()
        ->and(EmailAddress::normalise(['ada@example.test']))->toBeNull()
        ->and(EmailAddress::normalise(null))->toBeNull();

    foreach (unusableAddresses() as [$address]) {
        expect(EmailAddress::normalise($address))->toBeNull();
    }
});

it('cannot be used to guess past the per-email limit by adding a NUL byte and more text', function () {
    config(['limits.auth.per_email' => 2, 'limits.auth.per_email_and_address' => 100]);
    $owner = actor();
    $person = actor(userAttributes: ['email' => 'ada@example.test']);
    $secret = inviteTo($owner->workspace, 'ada@example.test')['plainText'];

    // The budget for this address is spent on wrong guesses.
    call(null, 'POST', 'api/v1/login', ['email' => 'ada@example.test', 'password' => 'wrong-password-1'])->assertUnauthorized();
    call(null, 'POST', 'api/v1/login', ['email' => 'ada@example.test', 'password' => 'wrong-password-2'])->assertUnauthorized();
    call(null, 'POST', 'api/v1/login', ['email' => 'ada@example.test', 'password' => UserFactory::PASSWORD])->assertStatus(429);

    // The same address with a NUL byte and more text is a different string to the limiter and the
    // same account to the database. With the right password it must not get in, on either route.
    $spy = HashSpy::install();

    foreach (['x', 'y', 'z'] as $suffix) {
        $disguised = 'ada@example.test'.chr(0).$suffix;

        call(null, 'POST', 'api/v1/login', ['email' => $disguised, 'password' => UserFactory::PASSWORD])
            ->assertUnprocessable()->assertJsonPath('errors.email.0', EmailAddress::REFUSAL)->assertJsonMissingPath('data');
        call(null, 'POST', 'api/v1/invitations/accept', ['email' => $disguised, 'password' => UserFactory::PASSWORD, 'secret' => $secret])
            ->assertUnprocessable()->assertJsonPath('errors.email.0', EmailAddress::REFUSAL)->assertJsonMissingPath('data');
    }

    // The account's password was never checked, and nothing was joined or issued.
    expect($spy->checks)->toBe(0)
        ->and(everywhere('memberships')->where('user_id', $person->user->id)->count())->toBe(1)
        ->and(everywhere('api_tokens')->where('user_id', $person->user->id)->count())->toBe(1);
});

it('refuses an unusable address with a field error on every route that takes one, before any password work', function (string $address) {
    config(['accounts.registration_open' => true]);
    $owner = actor(userAttributes: ['email' => 'ada@example.test']);
    $secret = inviteTo($owner->workspace, 'someone@example.test')['plainText'];
    $users = DB::table('users')->count();
    $spy = HashSpy::install();

    $answers = [
        'sign-in' => call(null, 'POST', 'api/v1/login', ['email' => $address, 'password' => UserFactory::PASSWORD]),
        'accept with a password' => call(null, 'POST', 'api/v1/invitations/accept', ['email' => $address, 'password' => UserFactory::PASSWORD, 'secret' => $secret]),
        'register' => call(null, 'POST', 'api/v1/register', ['name' => 'N', 'email' => $address, 'password' => 'a-long-enough-password', 'workspace_name' => 'W']),
        'invite' => call($owner->token, 'POST', "api/v1/workspaces/{$owner->workspace->id}/members", ['email' => $address, 'role' => 'viewer']),
    ];

    foreach ($answers as $route => $answer) {
        expect($answer->status())->toBe(422, $route);
        expect($answer->json('errors.email.0'))->toBe(EmailAddress::REFUSAL, $route);
    }

    expect($spy->checks)->toBe(0)
        ->and(DB::table('users')->count())->toBe($users)
        ->and(everywhere('invitations')->count())->toBe(1);
})->with(unusableAddresses());

it('refuses an address that is not valid UTF-8, which only a form body can carry', function () {
    $owner = actor(userAttributes: ['email' => 'ada@example.test']);
    $spy = HashSpy::install();

    $this->withoutToken()->post('/api/v1/login', ['email' => "ada@example.test\xFF", 'password' => UserFactory::PASSWORD], ['Accept' => 'application/json'])
        ->assertUnprocessable()->assertJsonPath('errors.email.0', EmailAddress::REFUSAL);

    expect($spy->checks)->toBe(0)->and($owner->user->email)->toBe('ada@example.test');
});

it('signs in and accepts with white space around the address, however much of it', function (string $padded) {
    $owner = actor();
    $person = actor(userAttributes: ['email' => 'ada@example.test']);
    $secret = inviteTo($owner->workspace, 'ada@example.test')['plainText'];

    call(null, 'POST', 'api/v1/login', ['email' => $padded, 'password' => UserFactory::PASSWORD])
        ->assertOk()->assertJsonPath('data.user.email', 'ada@example.test');
    call(null, 'POST', 'api/v1/invitations/accept', ['email' => $padded, 'password' => UserFactory::PASSWORD, 'secret' => $secret])
        ->assertOk()->assertJsonPath('data.workspace.id', $owner->workspace->id);

    expect(everywhere('memberships')->where('user_id', $person->user->id)->count())->toBe(2);
})->with([
    'a trailing non-breaking space' => ["ada@example.test\u{00A0}"],
    'a leading non-breaking space and a zero-width space' => ["\u{00A0}\u{200B}Ada@example.test"],
    'ordinary spaces past 255 characters' => [str_repeat(' ', 150).'ada@example.test'.str_repeat(' ', 150)],
    'an ideographic space and a byte order mark' => ["\u{3000}ada@example.test\u{FEFF}"],
]);

it('trims white space but never a control character at either end, and limits the length of what is left', function () {
    $owner = actor(userAttributes: ['email' => 'ada@example.test']);
    $spy = HashSpy::install();
    $signIn = fn (string $email) => call(null, 'POST', 'api/v1/login', ['email' => $email, 'password' => UserFactory::PASSWORD]);

    foreach (['ada@example.test'.chr(0), "ada@example.test \n", chr(0).' ada@example.test', "ada@example.test\u{00A0}".chr(0)] as $address) {
        $signIn($address)->assertUnprocessable()->assertJsonPath('errors.email.0', EmailAddress::REFUSAL);
    }

    // The limit is on the address itself: 255 characters pass, 256 do not, with or without padding.
    $longest = str_repeat('a', 255 - strlen('@example.test')).'@example.test';
    expect(EmailAddress::refusal('  '.$longest.'  '))->toBeNull()
        ->and(EmailAddress::refusal('a'.$longest))->toBe(EmailAddress::TOO_LONG);
    $signIn('  a'.$longest)->assertUnprocessable()->assertJsonPath('errors.email.0', EmailAddress::TOO_LONG);

    expect($spy->checks)->toBe(0)->and($owner->user->email)->toBe('ada@example.test');

    // And for the routes that store an address, the same rule and the same limit.
    call($owner->token, 'POST', "api/v1/workspaces/{$owner->workspace->id}/members", ['email' => " New@Example.test\u{00A0}", 'role' => 'viewer'])
        ->assertCreated()->assertJsonPath('data.email', 'new@example.test');
    call($owner->token, 'POST', "api/v1/workspaces/{$owner->workspace->id}/members", ['email' => 'a'.$longest, 'role' => 'viewer'])
        ->assertUnprocessable()->assertJsonPath('errors.email.0', EmailAddress::TOO_LONG);
});

it('counts every spelling of one address against one budget', function () {
    config(['limits.auth.per_email' => 3, 'limits.auth.per_email_and_address' => 100]);
    actor(userAttributes: ['email' => 'ada@example.test']);

    foreach (['ada@example.test', ' ADA@example.test', 'Ada@Example.Test  '] as $spelling) {
        call(null, 'POST', 'api/v1/login', ['email' => $spelling, 'password' => 'wrong-password'])->assertUnauthorized();
    }

    call(null, 'POST', 'api/v1/login', ['email' => 'aDa@example.test', 'password' => UserFactory::PASSWORD])->assertStatus(429);
});

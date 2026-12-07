<?php

namespace App\Services;

use App\Models\User;
use App\Support\EmailAddress;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use SensitiveParameter;

/** Checks an email and password, doing the same work whether or not the account exists. */
final class Credentials
{
    public function verify(string $email, #[SensitiveParameter] string $password): ?User
    {
        // Both outcomes read the placeholder and run exactly one hash check, so neither does less work.
        $placeholder = $this->placeholderHash();
        $address = EmailAddress::normalise($email);
        $user = $address === null ? null : User::query()->where('email', $address)->first();
        $matches = Hash::check($password, $user === null ? $placeholder : $user->password);

        if ($user === null || ! $matches) {
            return null;
        }

        // A hash made at an earlier cost is brought to the current one, now that the password is at hand.
        if (Hash::needsRehash($user->password)) {
            $user->forceFill(['password' => Hash::make($password)])->save();
        }

        return $user;
    }

    // Made once per hashing configuration and cached, never per request: making one costs a whole check.
    private function placeholderHash(): string
    {
        $key = 'auth.placeholder-hash.'.sha1((string) json_encode(Config::get('hashing')));

        return Cache::rememberForever($key, fn (): string => Hash::make(Str::random(40)));
    }
}

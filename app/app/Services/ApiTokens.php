<?php

namespace App\Services;

use App\Models\ApiToken;
use App\Models\Membership;
use App\Models\User;
use App\Support\Secret;
use App\Support\WorkspaceLocks;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use SensitiveParameter;

/** Issues and reads API tokens, which are `fba_<prefix>_<secret>`. */
final class ApiTokens
{
    private const string SIGN_IN_TOKEN_NAME = 'sign-in';

    public function __construct(private readonly WorkspaceLocks $locks) {}

    /**
     * Create a token for the user in the current workspace.
     *
     * The workspace row and then the membership are locked in the transaction that inserts the
     * token, as in every other write: a removal either sees the new token and revokes it, or
     * commits first and stops this one, and the insert never waits on a workspace someone else
     * holds while holding a membership. A caller that already holds those locks says so.
     */
    public function issue(User $user, string $name, bool $canWrite, ?DateTimeInterface $expiresAt = null, bool $membershipLocked = false): IssuedToken
    {
        // A prefix collision is retried with a new one; the savepoint keeps an outer transaction usable.
        for ($attempt = 1; ; $attempt++) {
            $secret = Secret::generate(Secret::TOKEN);

            try {
                $token = DB::transaction(function () use ($user, $name, $canWrite, $expiresAt, $secret, $membershipLocked): ApiToken {
                    if (! $membershipLocked) {
                        $this->locks->workspace();
                        $this->locks->memberships([$user->id]);
                    }

                    if (! Membership::query()->where('user_id', $user->id)->exists()) {
                        throw new AuthorizationException('This account is not a member of the workspace.');
                    }

                    return ApiToken::query()->create([
                        'user_id' => $user->id,
                        'name' => $name,
                        'can_write' => $canWrite,
                        'prefix' => $secret['prefix'],
                        'token_hash' => $secret['hash'],
                        // The column has no time zone, so the instant is stored as UTC.
                        'expires_at' => $expiresAt === null ? null : Carbon::instance($expiresAt)->utc(),
                    ]);
                });

                return new IssuedToken($token, $secret['plainText']);
            } catch (UniqueConstraintViolationException $e) {
                if ($attempt >= 3) {
                    throw $e;
                }
            }
        }
    }

    // The token a person gets from signing in, registering or joining with their password.
    public function signIn(User $user, bool $membershipLocked = false): IssuedToken
    {
        $expiresAt = now()->addMinutes(Config::integer('tokens.sign_in_ttl_minutes'));

        return $this->issue($user, self::SIGN_IN_TOKEN_NAME, canWrite: true, expiresAt: $expiresAt, membershipLocked: $membershipLocked);
    }

    /**
     * The live token a bearer string belongs to, or null. Membership is not
     * checked here; the caller does that inside the token's workspace.
     */
    public function resolve(#[SensitiveParameter] ?string $plainText): ?ApiToken
    {
        $prefix = Secret::prefixOf(Secret::TOKEN, $plainText);

        if ($plainText === null || $prefix === null) {
            return null;
        }

        $token = ApiToken::findBySecret($prefix, Secret::hash($plainText));

        if (! Secret::matches($token?->token_hash, $plainText) || $token === null) {
            return null;
        }

        return $token->isUsable() ? $token : null;
    }

    public function revoke(ApiToken $token): void
    {
        if ($token->revoked_at === null) {
            $token->forceFill(['revoked_at' => now()])->save();
        }
    }
}

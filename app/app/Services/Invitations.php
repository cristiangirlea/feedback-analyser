<?php

namespace App\Services;

use App\Enums\Role;
use App\Models\Invitation;
use App\Support\Secret;
use Illuminate\Support\Facades\Config;
use SensitiveParameter;

/** Issues and reads invitation secrets, which are `fbi_<prefix>_<secret>`. */
final class Invitations
{
    /**
     * Invite an address to the current workspace. An earlier pending invitation of the same
     * address is revoked, so only one secret per address works at a time.
     *
     * @return array{invitation: Invitation, plainText: string}
     */
    public function issue(string $email, Role $role): array
    {
        $this->revokePendingFor($email);

        $secret = Secret::generate(Secret::INVITATION);

        $invitation = Invitation::query()->create([
            'email' => $email,
            'role' => $role,
            'prefix' => $secret['prefix'],
            'secret_hash' => $secret['hash'],
            'expires_at' => now()->utc()->addMinutes(Config::integer('tokens.invitation_ttl_minutes')),
        ]);

        return ['invitation' => $invitation, 'plainText' => $secret['plainText']];
    }

    // In the current workspace: a removed member must not come back through an old invitation.
    public function revokePendingFor(string $email): void
    {
        Invitation::query()->pending()->where('email', $email)->update(['revoked_at' => now()]);
    }

    /**
     * The invitation a secret belongs to, in whatever state, or null. Nothing is locked: it
     * only tells the caller which workspace to lock before looking again.
     */
    public function find(#[SensitiveParameter] mixed $plainText): ?Invitation
    {
        $prefix = Secret::prefixOf(Secret::INVITATION, $plainText);

        if (! is_string($plainText) || $prefix === null) {
            return null;
        }

        $invitation = Invitation::findBySecret($prefix, Secret::hash($plainText));

        return Secret::matches($invitation?->secret_hash, $plainText) ? $invitation : null;
    }

    /**
     * The same invitation re-read under a row lock, in its own workspace, if it is still pending.
     * Called after the membership locks, which is the order every write keeps.
     */
    public function lockPending(Invitation $invitation): ?Invitation
    {
        $locked = Invitation::query()->lockForUpdate()->find($invitation->id);

        return $locked !== null && $locked->isPending() ? $locked : null;
    }
}

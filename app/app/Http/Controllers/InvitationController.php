<?php

namespace App\Http\Controllers;

use App\Http\Middleware\AuthenticateApiToken;
use App\Http\Present;
use App\Models\Invitation;
use App\Models\Membership;
use App\Models\User;
use App\Rules\PasswordBytes;
use App\Rules\UsableEmail;
use App\Services\ApiTokens;
use App\Services\Credentials;
use App\Services\Invitations;
use App\Support\WorkspaceLocks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class InvitationController extends Controller
{
    public function __construct(
        private readonly Invitations $invitations,
        private readonly Credentials $credentials,
        private readonly ApiTokens $tokens,
    ) {}

    // Pending ones only, and never the secret.
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('manageMembers', $this->currentWorkspace());

        return $this->page($request, Invitation::query()->pending(), 'id', Present::invitation(...));
    }

    public function destroy(Request $request, string $workspace, string $invitation): Response
    {
        DB::transaction(function () use ($request, $invitation): void {
            $this->lockForWrite($request);
            Gate::authorize('manageMembers', $this->currentWorkspace());

            $found = Invitation::query()->lockForUpdate()->find((int) $invitation);

            if ($found === null) {
                throw new NotFoundHttpException;
            }

            if ($found->isPending()) {
                $found->forceFill(['revoked_at' => now()])->save();
            }
        });

        return response()->noContent();
    }

    /**
     * A person joins the inviting workspace, and only the person with the invited address.
     * With a bearer token the answer is the workspace. With an email and password instead
     * (for an account that has no workspace left to sign in to) it is a token for it.
     * Every unusable secret (wrong person, unknown, used, revoked, expired) gets one answer.
     */
    public function accept(Request $request): JsonResponse
    {
        $signedIn = $request->attributes->has(AuthenticateApiToken::TOKEN_ATTRIBUTE);

        $data = $this->validateBody($request, ['secret' => ['required', 'string', 'max:255']] + ($signedIn ? [] : [
            'email' => ['required', 'string', new UsableEmail],
            'password' => ['required', 'string', new PasswordBytes],
        ]));

        // The same check, the same work and the same answer as sign-in.
        $user = $signedIn ? $this->user($request) : $this->credentials->verify($data['email'], $data['password']);

        if ($user === null) {
            return response()->json(['message' => AuthController::WRONG_CREDENTIALS], 401);
        }

        return DB::transaction(function () use ($request, $user, $data, $signedIn): JsonResponse {
            // Read without a lock, and only to learn which workspace to lock; nothing else of it is used.
            $workspaceId = ($this->invitations->find($data['secret']) ?? throw $this->unusable())->workspace_id;

            return $this->context()->run($workspaceId, function () use ($request, $user, $data, $signedIn): JsonResponse {
                // The locks a removal takes, in the same order, so the two cannot interleave.
                $locks = app(WorkspaceLocks::class);
                if ($locks->ifPresent() === null) {
                    throw $this->unusable();
                }
                $locks->memberships([$user->id]);
                if ($signedIn) {
                    $locks->bearer($this->token($request));
                }

                // Read again under the locks: still pending, in this workspace, for this person.
                $found = $this->invitations->find($data['secret']);
                $invitation = $found === null ? null : $this->invitations->lockPending($found);

                if ($invitation === null || ! hash_equals($invitation->email, $user->email)) {
                    throw $this->unusable();
                }

                return $this->join($user, $invitation, $signedIn);
            });
        });
    }

    private function join(User $user, Invitation $invitation, bool $signedIn): JsonResponse
    {
        if (Membership::query()->where('user_id', $user->id)->exists()) {
            throw new ConflictHttpException('You are already a member of this workspace.');
        }

        Membership::query()->create(['user_id' => $user->id, 'role' => $invitation->role]);
        $invitation->forceFill(['accepted_at' => now()])->save();
        $workspace = Present::workspace($invitation->workspace, $invitation->role);

        if ($signedIn) {
            return response()->json(['data' => $workspace]);
        }

        return response()->json(['data' => [
            'token' => $this->tokens->signIn($user, membershipLocked: true)->plainText,
            'user' => Present::user($user),
            'workspace' => $workspace,
        ]]);
    }

    private function unusable(): ValidationException
    {
        return ValidationException::withMessages(['secret' => ['This invitation cannot be used.']]);
    }
}

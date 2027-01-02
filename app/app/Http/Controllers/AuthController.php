<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Http\Present;
use App\Models\Membership;
use App\Models\User;
use App\Models\Workspace;
use App\Rules\NoSecret;
use App\Rules\PasswordBytes;
use App\Rules\UsableEmail;
use App\Services\ApiTokens;
use App\Services\Credentials;
use App\Services\Invitations;
use App\Services\IssuedToken;
use App\Support\EmailAddress;
use App\Support\RequestBody;
use App\Support\WorkspaceLocks;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final class AuthController extends Controller
{
    public const string WRONG_CREDENTIALS = 'The email or password is wrong.';

    // Any fixed number: it names the lock that makes "the first account" a single winner.
    private const int FIRST_ACCOUNT_LOCK = 730_114_001;

    private const string UNUSABLE_INVITATION = 'This invitation cannot be used.';

    public function __construct(
        private readonly ApiTokens $tokens,
        private readonly Invitations $invitations,
        private readonly Credentials $credentials,
    ) {}

    // With an invitation: an account for the invited address. Without: an account and its own workspace.
    public function register(Request $request): JsonResponse
    {
        $body = RequestBody::of($request);

        try {
            [$user, $workspace, $role, $issued] = array_key_exists('invitation', $body)
                ? $this->registerInvited($request, $body)
                : $this->registerWithWorkspace($request, $body);
        } catch (UniqueConstraintViolationException) {
            // Lost a race for the address: the same answer as the check made before the write.
            throw ValidationException::withMessages(array_key_exists('invitation', $body)
                ? ['invitation' => [self::UNUSABLE_INVITATION]]
                : ['email' => ['The email has already been taken.']]);
        }

        return response()->json(['data' => [
            'token' => $issued->plainText,
            'user' => Present::user($user),
            'workspace' => Present::workspace($workspace, $role),
        ]], 201);
    }

    public function login(Request $request): JsonResponse
    {
        $data = $this->validateBody($request, [
            'email' => ['required', 'string', new UsableEmail],
            'password' => ['required', 'string', new PasswordBytes],
            'workspace_id' => ['sometimes', 'integer', 'min:1'],
        ]);

        $user = $this->credentials->verify($data['email'], $data['password']);

        if ($user === null) {
            return response()->json(['message' => self::WRONG_CREDENTIALS], 401);
        }

        $memberships = $this->membershipsOf($user);

        $membership = array_key_exists('workspace_id', $data)
            ? Membership::acrossWorkspacesFor($user->id)->where('workspace_id', (int) $data['workspace_id'])->first()
            : ($memberships->count() === 1 ? $memberships->first() : null);

        $issued = $membership === null ? null : $this->context()->run($membership->workspace_id, fn () => DB::transaction(function () use ($user): ?IssuedToken {
            if (app(WorkspaceLocks::class)->ifPresent() === null) {
                return null;
            }
            $this->lockMemberships([$user->id]);

            return $this->tokens->signIn($user, membershipLocked: true);
        }));

        if ($membership === null || $issued === null) {
            // An erase can commit between the membership list and the token lock.
            if ($membership !== null || array_key_exists('workspace_id', $data)) {
                $memberships = $this->membershipsOf($user);
            }
            if ($memberships->isEmpty()) {
                return response()->json(['message' => 'This account belongs to no workspace.'], 403);
            }

            return response()->json([
                'message' => 'Choose one of your workspaces.',
                'errors' => ['workspace_id' => ['Choose one of your workspaces.']],
                'workspaces' => $memberships->map(fn (Membership $m): array => Present::workspace($m->workspace, $m->role))->all(),
            ], 422);
        }

        return response()->json(['data' => [
            'token' => $issued->plainText,
            'user' => Present::user($user),
            'workspace' => Present::workspace($membership->workspace, $membership->role),
        ]]);
    }

    public function logout(Request $request): Response
    {
        DB::transaction(function () use ($request): void {
            $this->lockForWrite($request);
            $this->tokens->revoke($this->token($request));
        });

        return response()->noContent();
    }

    // The person's own workspaces are listed whichever one the token is bound to: switching needs them.
    public function me(Request $request): JsonResponse
    {
        $user = $this->user($request);

        return response()->json(['data' => [
            'user' => Present::user($user),
            'current_workspace_id' => $this->context()->id(),
            'workspaces' => $this->membershipsOf($user)->map(fn (Membership $m): array => Present::workspace($m->workspace, $m->role))->all(),
        ]]);
    }

    /**
     * @param  array<array-key, mixed>  $body
     * @return array{User, Workspace, Role, IssuedToken}
     */
    private function registerWithWorkspace(Request $request, array $body): array
    {
        return DB::transaction(function () use ($request, $body): array {
            if (! Config::boolean('accounts.registration_open')) {
                DB::select('select pg_advisory_xact_lock(?)', [self::FIRST_ACCOUNT_LOCK]);

                // Refused before the body is looked at, so the answer says nothing about any address.
                if (User::query()->exists()) {
                    throw new AccessDeniedHttpException('Registration is by invitation.');
                }
            }

            $body['email'] = EmailAddress::normalise($body['email'] ?? null) ?? ($body['email'] ?? null);

            $data = $this->validateBody($request, [
                'name' => ['required', 'string', 'max:255', new NoSecret],
                'email' => ['required', 'string', new UsableEmail, 'email', new NoSecret, 'unique:users,email'],
                'password' => $this->newPasswordRules(),
                'workspace_name' => ['required', 'string', 'max:120', new NoSecret],
            ], $body);

            $user = $this->createUser($data['name'], $data['email'], $data['password']);
            $workspace = Workspace::query()->create(['name' => $data['workspace_name']]);

            $issued = $this->context()->run($workspace->id, function () use ($user): IssuedToken {
                Membership::query()->create(['user_id' => $user->id, 'role' => Role::Owner]);

                return $this->tokens->signIn($user, membershipLocked: true);
            });

            return [$user, $workspace, Role::Owner, $issued];
        });
    }

    /**
     * The account takes the invitation's address, never one from the request.
     *
     * @param  array<array-key, mixed>  $body
     * @return array{User, Workspace, Role, IssuedToken}
     */
    private function registerInvited(Request $request, array $body): array
    {
        $data = $this->validateBody($request, [
            'name' => ['required', 'string', 'max:255', new NoSecret],
            'password' => $this->newPasswordRules(),
            'invitation' => ['required', 'string', 'max:255'],
        ], $body);

        return DB::transaction(function () use ($data): array {
            $found = $this->invitations->find($data['invitation']);

            if ($found === null) {
                throw ValidationException::withMessages(['invitation' => [self::UNUSABLE_INVITATION]]);
            }

            return $this->context()->run($found->workspace_id, function () use ($data, $found): array {
                // The same order as every write: the workspace, its memberships, then the invitation.
                if (app(WorkspaceLocks::class)->ifPresent() === null) {
                    throw ValidationException::withMessages(['invitation' => [self::UNUSABLE_INVITATION]]);
                }
                $this->lockMemberships([]);
                $invitation = $this->invitations->lockPending($found);

                // One answer for a secret that no longer works and for an address that already has an account.
                if ($invitation === null || User::query()->where('email', $invitation->email)->exists()) {
                    throw ValidationException::withMessages(['invitation' => [self::UNUSABLE_INVITATION]]);
                }

                $user = $this->createUser($data['name'], $invitation->email, $data['password']);
                Membership::query()->create(['user_id' => $user->id, 'role' => $invitation->role]);
                $invitation->forceFill(['accepted_at' => now()])->save();

                return [$user, $invitation->workspace, $invitation->role, $this->tokens->signIn($user, membershipLocked: true)];
            });
        });
    }

    // Hashed here with the hasher, whatever the text looks like: a hash-shaped password is still a password.
    private function createUser(string $name, string $email, string $password): User
    {
        return User::query()->create(['name' => $name, 'email' => $email, 'password' => Hash::make($password)]);
    }

    /**
     * @return list<mixed>
     */
    private function newPasswordRules(): array
    {
        return ['required', 'string', Password::min(12), new PasswordBytes];
    }

    /**
     * At most one page of them; the paged list is GET /workspaces.
     *
     * @return Collection<int, Membership>
     */
    private function membershipsOf(User $user): Collection
    {
        return Membership::acrossWorkspacesFor($user->id)
            ->orderBy('workspace_id')
            ->limit(Config::integer('lists.max_page_size'))
            ->get();
    }
}

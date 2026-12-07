<?php

namespace App\Http\Controllers;

use App\Enums\Role;
use App\Http\Present;
use App\Models\ApiToken;
use App\Models\Membership;
use App\Models\User;
use App\Rules\NoSecret;
use App\Rules\UsableEmail;
use App\Services\Invitations;
use App\Support\EmailAddress;
use App\Support\RequestBody;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class MemberController extends Controller
{
    public function __construct(private readonly Invitations $invitations) {}

    public function index(Request $request): JsonResponse
    {
        Gate::authorize('view', $this->currentWorkspace());

        return $this->page($request, Membership::query()->with('user'), 'id', Present::member(...));
    }

    /**
     * Invites an address. The answer is the same whether or not an account has it, and names no
     * account. No mail is sent: the secret is shown here once, for the owner to hand over.
     */
    public function store(Request $request): JsonResponse
    {
        $body = RequestBody::of($request);

        $body['email'] = EmailAddress::normalise($body['email'] ?? null) ?? ($body['email'] ?? null);

        $data = $this->validateBody($request, [
            'email' => ['required', 'string', new UsableEmail, 'email', 'max:255', new NoSecret],
            'role' => ['required', Rule::enum(Role::class)],
        ], $body);

        $issued = DB::transaction(function () use ($request, $data): array {
            // Whether the address has an account, and whether that account is a member, are both
            // read once the workspace is locked: a registration or an acceptance in flight has ended.
            $invited = null;
            $this->lockForWrite($request, function () use ($data, &$invited): array {
                $invited = User::query()->where('email', $data['email'])->value('id');

                return is_int($invited) ? [$invited] : [];
            });
            Gate::authorize('manageMembers', $this->currentWorkspace());

            // An owner sees the members anyway, so this says nothing new; a pending invitation
            // of a member's own address would let them back in after being removed.
            if (is_int($invited) && Membership::query()->where('user_id', $invited)->exists()) {
                throw ValidationException::withMessages(['email' => ['This person is already a member.']]);
            }

            return $this->invitations->issue($data['email'], Role::from($data['role']));
        });

        return response()->json([
            'data' => Present::invitation($issued['invitation']) + ['secret' => $issued['plainText']],
        ], 201);
    }

    public function update(Request $request, string $workspace, string $user): JsonResponse
    {
        $data = $this->validateBody($request, ['role' => ['required', Rule::enum(Role::class)]]);
        $role = Role::from($data['role']);

        $membership = DB::transaction(function () use ($request, $user, $role): Membership {
            $this->lockForWrite($request, [(int) $user]);
            Gate::authorize('manageMembers', $this->currentWorkspace());

            $membership = $this->membershipOf((int) $user);

            if ($membership->role === Role::Owner && $role !== Role::Owner) {
                $this->refuseIfLastOwner();
            }

            $membership->update(['role' => $role]);

            return $membership;
        });

        return response()->json(['data' => Present::member($membership)]);
    }

    public function destroy(Request $request, string $workspace, string $user): Response
    {
        DB::transaction(function () use ($request, $user): void {
            $this->lockForWrite($request, [(int) $user]);
            Gate::authorize('manageMembers', $this->currentWorkspace());

            $membership = $this->membershipOf((int) $user);

            if ($membership->role === Role::Owner) {
                $this->refuseIfLastOwner();
            }

            $email = $membership->user->email;
            $membership->delete();

            // Without these, an old token or a pending invitation would bring the person back.
            ApiToken::query()
                ->where('user_id', $membership->user_id)
                ->whereNull('revoked_at')
                ->update(['revoked_at' => now()]);
            $this->invitations->revokePendingFor($email);
        });

        return response()->noContent();
    }

    // Already locked by lockForWrite, together with the owner rows.
    private function membershipOf(int $userId): Membership
    {
        $membership = Membership::query()->where('user_id', $userId)->first();

        if ($membership === null) {
            throw new NotFoundHttpException;
        }

        return $membership;
    }

    // Counted under the lock on every owner row, so two requests cannot each remove "the other" last owner.
    private function refuseIfLastOwner(): void
    {
        if (Membership::query()->where('role', Role::Owner)->count() <= 1) {
            throw new ConflictHttpException('A workspace keeps at least one owner.');
        }
    }
}

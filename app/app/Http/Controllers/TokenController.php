<?php

namespace App\Http\Controllers;

use App\Http\Present;
use App\Models\ApiToken;
use App\Rules\NoSecret;
use App\Services\ApiTokens;
use App\Services\IssuedToken;
use App\Support\RequestBody;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class TokenController extends Controller
{
    public function __construct(private readonly ApiTokens $tokens) {}

    // An owner sees every token of the workspace, since an owner may revoke any; others see their own.
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('view', $this->currentWorkspace());

        $tokens = ApiToken::query();

        if (! Gate::allows('viewAll', ApiToken::class)) {
            $tokens->where('user_id', $this->user($request)->id);
        }

        return $this->page($request, $tokens, 'id', Present::token(...));
    }

    // Owners only. The only response that carries the token itself.
    public function store(Request $request): JsonResponse
    {
        // Preserve spaces and distinguish a JSON object with numeric keys from a list.
        $body = $request->isJson() ? (array) json_decode($request->getContent()) : RequestBody::of($request);
        $abilities = array_key_exists('abilities', $body) ? $body['abilities'] : ['read'];
        if (! in_array($abilities, [['read'], ['read', 'write'], ['write', 'read']], true)) {
            throw ValidationException::withMessages(['abilities' => 'Choose read alone or read and write.']);
        }
        $canWrite = in_array('write', $abilities, true);

        $data = $this->validateBody($request, [
            'name' => ['required', 'string', 'max:100', new NoSecret],
            'expires_at' => ['sometimes', 'nullable', 'date', 'after:now'],
        ]);

        $issued = DB::transaction(function () use ($request, $data, $canWrite): IssuedToken {
            $this->lockForWrite($request);
            Gate::authorize('create', ApiToken::class);

            // Parsed with its offset; the service stores the instant as UTC.
            $expiresAt = isset($data['expires_at']) ? Carbon::parse($data['expires_at']) : null;

            return $this->tokens->issue($this->user($request), $data['name'], $canWrite, $expiresAt, membershipLocked: true);
        });

        return response()->json([
            'data' => Present::token($issued->token) + ['token' => $issued->plainText],
        ], 201);
    }

    public function destroy(Request $request, string $workspace, string $token): Response
    {
        DB::transaction(function () use ($request, $token): void {
            $this->lockForWrite($request);
            $found = ApiToken::query()->lockForUpdate()->find((int) $token);

            if ($found === null) {
                throw new NotFoundHttpException;
            }

            Gate::authorize('revoke', $found);
            $this->tokens->revoke($found);
        });

        return response()->noContent();
    }
}

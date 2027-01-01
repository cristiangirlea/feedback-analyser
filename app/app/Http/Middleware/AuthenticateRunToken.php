<?php

namespace App\Http\Middleware;

use App\Enums\AgentRunStatus;
use App\Models\AgentRun;
use App\Models\AgentRunToken;
use App\Models\AuditEntry;
use App\Models\Membership;
use App\Models\Workspace;
use App\Services\RunTokens;
use App\Support\Audit;
use App\Support\WorkspaceContext;
use App\Tools\Tool;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

final readonly class AuthenticateRunToken
{
    public function __construct(
        private RunTokens $tokens,
        private WorkspaceContext $context,
        private FailedAuthentication $failures,
    ) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $this->context->clear();
        try {
            // The development server also listens on the analyst network.
            $peers = Config::get('trustedproxy.tool_peers');
            if ($peers !== null && ! in_array($request->server('REMOTE_ADDR'), $peers, true)) {
                abort(404);
            }
            $token = $this->tokens->resolve($request->bearerToken());
            if ($token === null) {
                $this->failures->refuse($request);
            }
            $this->context->set($token->workspace_id);
            $action = $request->route()->getName();
            $admitted = DB::transaction(fn () => $this->admit($token, $action));
            if ($admitted === null) {
                $this->failures->refuse($request);
            }
            if (! $admitted) {
                return response()->json(['message' => 'The run has reached its tool call limit.', 'code' => 'call_limit'], 429);
            }

            $request->attributes->set('agent_run_id', $token->agent_run_id);

            return $next($request);
        } finally {
            $this->context->clear();
        }
    }

    // Lock the run through the audit insert so simultaneous calls share one budget and one refusal.
    private function admit(AgentRunToken $token, string $action): ?bool
    {
        Tool::limitStatements();
        if (Workspace::query()->sharedLock()->find($token->workspace_id) === null) {
            return null;
        }
        $run = AgentRun::query()->lockForUpdate()->find($token->agent_run_id);
        if ($run === null || $run->status !== AgentRunStatus::Running
            || Membership::query()->where('user_id', $run->started_by)->sharedLock()->first() === null
            || ! AgentRunToken::query()->where('agent_run_id', $run->id)->sharedLock()->find($token->id)?->isUsable()) {
            return null;
        }

        if ($run->tool_calls >= Config::integer('agent.tool_calls_per_run')) {
            if (! AuditEntry::query()->where('action', Audit::TOOL_REFUSED)->where('subject_type', Audit::SUBJECT_AGENT_RUN)->where('subject_id', $run->id)->exists()) {
                Audit::record(Audit::TOOL_REFUSED, Audit::SUBJECT_AGENT_RUN, $run->id);
            }

            return false;
        }

        $run->increment('tool_calls');
        Audit::record($action, Audit::SUBJECT_AGENT_RUN, $run->id);

        return true;
    }
}

<?php

namespace App\Http\Middleware;

use App\Models\ApiToken;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final class EnsureTokenAccess
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->attributes->get(AuthenticateApiToken::TOKEN_ATTRIBUTE);
        if (! $token instanceof ApiToken) {
            return $next($request);
        }

        // A mismatched id always looks missing, even on a write with a read-only token.
        $workspace = $request->route('workspace');
        if ($workspace !== null && $workspace !== (string) $token->workspace_id) {
            throw new NotFoundHttpException;
        }

        // MCP uses POST for discovery and reads. The server checks each tool before dispatch.
        // Individual sentiment scores and unassigned segment ids are absent from the paged reads.
        if ($request->routeIs('workspaces.export') || (! in_array($request->method(), ['GET', 'HEAD'], true) && ! $request->routeIs('mcp'))) {
            $token->requireWrite();
        }

        return $next($request);
    }
}

<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;

final class KeepToolPost
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        // The router would answer OPTIONS itself with an empty success.
        if ($request->is('api/v1/mcp') && $request->getRealMethod() === 'OPTIONS') {
            throw new MethodNotAllowedHttpException(['POST']);
        }

        // Leave _method in the raw JSON for validation after admission, never for routing.
        if ($request->getRealMethod() === 'POST' && $request->is('internal/v1/tools/*', 'api/v1/mcp')) {
            $request->headers->remove('X-HTTP-Method-Override');
            $request->request->remove('_method');
            $request->query->remove('_method');
            $request->setMethod('POST');
        }

        return $next($request);
    }
}

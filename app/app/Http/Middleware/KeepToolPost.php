<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class KeepToolPost
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        // Leave _method in the raw JSON for validation after admission, never for routing.
        if ($request->getRealMethod() === 'POST' && $request->is('internal/v1/tools/*')) {
            $request->headers->remove('X-HTTP-Method-Override');
            $request->request->remove('_method');
            $request->query->remove('_method');
            $request->setMethod('POST');
        }

        return $next($request);
    }
}

<?php

namespace App\Http\Middleware;

use App\Support\WorkspaceContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * A token acts in one workspace. Any other workspace id in the address is
 * answered as missing, so it does not show which ids exist.
 */
final class EnsureWorkspaceMatchesToken
{
    public function __construct(private readonly WorkspaceContext $context) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $current = $this->context->id();

        if ($current === null || $request->route('workspace') !== (string) $current) {
            throw new NotFoundHttpException;
        }

        return $next($request);
    }
}

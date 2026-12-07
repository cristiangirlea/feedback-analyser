<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * The fields of a request's body, never its query string: a password or a
 * secret in the address would end up in a proxy's access log.
 */
final class RequestBody
{
    /**
     * @return array<array-key, mixed>
     */
    public static function of(Request $request): array
    {
        return $request->isJson() ? $request->json()->all() : $request->request->all();
    }
}

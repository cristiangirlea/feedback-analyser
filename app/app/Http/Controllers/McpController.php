<?php

namespace App\Http\Controllers;

use App\Mcp\FeedbackServer;
use Illuminate\Http\Request;
use Laravel\Mcp\Enums\ErrorCode;
use Laravel\Mcp\Server\Middleware\ValidateMcpHeaders;
use Laravel\Mcp\Server\Transport\HttpTransport;
use stdClass;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class McpController
{
    private const int MAX_BODY_BYTES = 65536;

    public function __invoke(Request $request, ValidateMcpHeaders $headers): Response
    {
        // The body is decoded more than once, so a large one would multiply in memory.
        if (strlen($request->getContent()) > self::MAX_BODY_BYTES) {
            throw new HttpException(413, 'The request is too large.');
        }

        // Associative decoding in the transport cannot distinguish an empty array from an object.
        $body = $request->isJson() ? json_decode($request->getContent()) : null;
        if (! $request->isJson() || json_last_error() !== JSON_ERROR_NONE) {
            return self::error(ErrorCode::PARSE_ERROR);
        }
        if (! $body instanceof stdClass) {
            return self::error(ErrorCode::INVALID_REQUEST);
        }
        $id = $body->id ?? null;
        if (! is_int($id) && ! is_string($id)
            && (property_exists($body, 'id') || ! is_string($body->method ?? null) || ! str_starts_with($body->method, 'notifications/'))) {
            return self::error(ErrorCode::INVALID_REQUEST);
        }
        $params = $body->params ?? null;
        if ((property_exists($body, 'params') && ! $params instanceof stdClass)
            || ($params && property_exists($params, 'arguments') && ! $params->arguments instanceof stdClass)
            || (isset($params->per_page) && ! is_int($params->per_page))) {
            return self::error(ErrorCode::INVALID_PARAMS, $id);
        }

        $response = $headers->handle($request, function (Request $request): Response {
            $transport = new HttpTransport($request);
            (new FeedbackServer($transport))->start();

            return $transport->run();
        });
        // Never hand a deferred read to the kernel after authentication clears the workspace.
        if ($response instanceof StreamedResponse) {
            return self::error(ErrorCode::METHOD_NOT_FOUND, $id);
        }
        if ($response->isSuccessful()) {
            return $response;
        }

        // Protocol errors can quote a header, method, tool name or other caller input.
        $error = json_decode((string) $response->getContent(), true)['error'];

        $code = ErrorCode::from($error['code']);

        // A client picks the version for its next try from this list.
        return self::error($code, $id, $code === ErrorCode::UNSUPPORTED_PROTOCOL_VERSION ? $error['data'] : null);
    }

    /** @param array<string, mixed>|null $data */
    private static function error(ErrorCode $code, int|string|null $id = null, ?array $data = null): Response
    {
        $message = match ($code) {
            ErrorCode::PARSE_ERROR => 'Parse error.',
            ErrorCode::INVALID_REQUEST => 'Invalid request.',
            ErrorCode::METHOD_NOT_FOUND => 'Method not found.',
            ErrorCode::HEADER_MISMATCH => 'Header mismatch.',
            ErrorCode::UNSUPPORTED_PROTOCOL_VERSION => 'Unsupported protocol version.',
            ErrorCode::INTERNAL_ERROR => 'Server error.',
            default => 'Invalid params.',
        };
        $status = match ($code) {
            ErrorCode::METHOD_NOT_FOUND => 404,
            ErrorCode::INTERNAL_ERROR => 500,
            default => 400,
        };
        $error = ['code' => $code->value, 'message' => $message] + ($data === null ? [] : ['data' => $data]);

        return response()->json(['jsonrpc' => '2.0', 'id' => $id, 'error' => $error], $status);
    }
}

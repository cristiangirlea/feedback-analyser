<?php

namespace App\Http\Controllers;

use App\Tools\Tool;
use App\Tools\ToolReads;
use Citable\Retrieval\Exceptions\InvalidConfiguration;
use Citable\Retrieval\Exceptions\InvalidQuery;
use Citable\Retrieval\Exceptions\SearchFailed;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use stdClass;

final class ToolController
{
    public function __invoke(Request $request): JsonResponse
    {
        $body = $request->isJson() ? json_decode($request->getContent()) : null;
        if (! $body instanceof stdClass) {
            return self::invalid('body');
        }

        $tool = Tool::from(substr($request->route()->getName(), strlen('tool.')));
        try {
            $reads = new ToolReads;
            $data = $tool->call((array) $body, $reads);
            $reads->record($request->attributes->getInt('agent_run_id'));

            return response()->json(['data' => $data]);
        } catch (ValidationException $e) {
            $field = (string) array_key_first($e->errors());

            return self::invalid($field);
        } catch (InvalidQuery) {
            return self::invalid('words');
        } catch (SearchFailed) {
            return self::unavailable();
        } catch (InvalidConfiguration $e) {
            // Only this one is for a maintainer to mend.
            report($e);

            return self::unavailable();
        }
    }

    private static function unavailable(): JsonResponse
    {
        return response()->json(['message' => 'Search is unavailable.'], 503);
    }

    private static function invalid(string $field): JsonResponse
    {
        return response()->json(['message' => 'Invalid tool arguments.', 'errors' => (object) [$field => ['Invalid field.']]], 422);
    }
}

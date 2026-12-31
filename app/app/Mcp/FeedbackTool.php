<?php

namespace App\Mcp;

use App\Http\Middleware\AuthenticateApiToken;
use App\Models\ApiToken;
use App\Support\Audit;
use App\Tools\Tool;
use Citable\Retrieval\Exceptions\InvalidConfiguration;
use Citable\Retrieval\Exceptions\InvalidQuery;
use Citable\Retrieval\Exceptions\SearchFailed;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool as McpTool;
use PDOException;
use Throwable;

abstract class FeedbackTool extends McpTool
{
    protected Tool $tool;

    public function annotations(): array
    {
        return ['readOnlyHint' => true, 'openWorldHint' => false, 'destructiveHint' => false];
    }

    public function toArray(): array
    {
        $definition = parent::toArray();
        $definition['inputSchema']['additionalProperties'] = false;

        return $definition;
    }

    final public function handle(): Response|ResponseFactory
    {
        try {
            $token = request()->attributes->get(AuthenticateApiToken::TOKEN_ATTRIBUTE);
            assert($token instanceof ApiToken);
            DB::transaction(function () use ($token): void {
                Tool::limitStatements();
                Audit::record('mcp.'.$this->name(), 'api_token', $token->id, $token->user_id);
            });

            // The server binds the JSON arguments for this call without trimming or casting them.
            $request = app('mcp.request');
            assert($request instanceof Request);

            return Response::structured($this->tool->call($request->get('fields')));
        } catch (ValidationException $e) {
            return Response::error('Invalid field: '.array_key_first($e->errors()).'.');
        } catch (InvalidQuery) {
            return Response::error('Invalid field: words.');
        } catch (ModelNotFoundException) {
            return Response::error('Not found.');
        } catch (SearchFailed) {
            return Response::error('Search is unavailable.');
        } catch (InvalidConfiguration $e) {
            // Only this one is for a maintainer to mend.
            Log::error('A tool call failed.', ['exception' => $e::class]);

            return Response::error('Search is unavailable.');
        } catch (Throwable $e) {
            if ($this->tool === Tool::SearchComments && $e instanceof PDOException && (string) $e->getCode() === '57014') {
                return Response::error('Search is unavailable.');
            }

            // The package would expose the message in debug mode.
            Log::error('A tool call failed.', ['exception' => $e::class]);

            return Response::error('Server error.');
        }
    }
}

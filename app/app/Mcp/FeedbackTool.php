<?php

namespace App\Mcp;

use App\Http\Middleware\AuthenticateApiToken;
use App\Models\ApiToken;
use App\Models\Workspace;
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
        return parent::annotations() + ['openWorldHint' => false, 'destructiveHint' => false];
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
                // The audit row refers to a workspace that an erase may be deleting.
                Workspace::query()->lock('for key share')->findOrFail($token->workspace_id);
                Audit::record('mcp.'.$this->name(), 'api_token', $token->id, $token->user_id);
            });

            // The server binds the JSON arguments for this call without trimming or casting them.
            $request = app('mcp.request');
            assert($request instanceof Request);

            $fields = $request->get('fields');
            if ($this->tool === Tool::SearchComments && isset($fields['words'], $fields['theme_id'])) {
                return Response::error('Invalid field: words.');
            }

            return Response::structured($this->tool->call($fields));
        } catch (ValidationException $e) {
            $field = (string) array_key_first($e->errors());

            // An unknown name is the caller's own words, so it is not repeated.
            return Response::error(isset($this->toArray()['inputSchema']['properties'][$field]) ? "Invalid field: {$field}." : 'Unknown field.');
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
            $slow = $e instanceof PDOException && (string) $e->getCode() === '57014';
            if ($slow && $this->tool === Tool::SearchComments) {
                return Response::error('Search is unavailable.');
            }

            // The package would expose the message in debug mode.
            Log::error('A tool call failed.', ['exception' => $e::class]);

            return Response::error($slow ? 'The tool took too long.' : 'Server error.');
        }
    }
}
